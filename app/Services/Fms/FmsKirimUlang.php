<?php

namespace App\Services\Fms;

use App\Models\FmsOutbox;
use App\Models\FmsOutboxPercobaan;
use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * "Kirim ulang" sebuah baris outbox yang berhenti (NEEDS_ADMIN, IGNORED) atau sedang menunggu jadwal retry
 * (FAILED_RETRYABLE). Dipakai tombol admin di tahap berikutnya; layanan ini tidak mengirim apa pun sendiri: ia
 * menyiapkan baris (kunci baru, status PENDING, jatuh tempo sekarang) lalu command fms:kirim-outbox yang mengirimnya pada
 * putaran berikutnya (maksimal satu menit; keputusan D9, tanpa pengiriman segera).
 *
 * KUNCI BARU: setiap kirim ulang menaikkan resend_seq dan memakai Idempotency-Key wp:<externalId>:r<n>. Hasil penolakan
 * bisnis (4xx) disimpan FMS 7 hari per kunci dan diputar ulang untuk kunci yang sama, jadi setelah penyebabnya diperbaiki
 * kunci HARUS baru. Kunci yang sama hanya dipakai untuk retry OTOMATIS atas kegagalan sementara.
 *
 * BADAN: bawaannya payload beku yang sama persis. Opsi $bangunUlang (atau payload yang memang kosong) membangun payload
 * dari data pesanan dan buku saat ini (FmsPayloadBuilder), untuk EMAIL_TIDAK_VALID, VALIDATION, PRICE_MISMATCH,
 * PROGRAM_PERIOD_*, dan sejenisnya setelah datanya diperbaiki. Bila data masih tidak sah, baris tetap NEEDS_ADMIN dengan
 * alasan terbaru dan FmsKirimUlangDitolak dilempar (tidak ada kunci yang terbuang). Bangun ulang boleh mengambil dari
 * Midtrans id transaksi yang tidak tersimpan di buku lama, dan fraud_status untuk pembayaran kartu capture (kontrak v1.2,
 * keputusan #113): dengan begitu FRAUD_BELUM_ACCEPT (challenge atau deny, ditahan sejak K6 Opsi 2), FRAUD_STATUS_TIDAK_DIKETAHUI,
 * dan FRAUD_NOT_ACCEPTED dapat dipulihkan setelah Midtrans memutuskan, tanpa web menebak fraud status. Bila Midtrans masih
 * menjawab challenge atau deny, baris tetap NEEDS_ADMIN dengan alasan terbaru dan kunci tidak dinaikkan. Bila Midtrans TIDAK
 * menjawab (jaringan, batas waktu, 5xx), aksi ditolak dengan PESAN_MIDTRANS_TERTUNDA dan baris tidak diubah sama sekali:
 * gangguan sesaat bukan alasan menurunkan FAILED_RETRYABLE ke NEEDS_ADMIN atau menimpa alasan lama.
 *
 * Bila Finance sudah menekan "Proses ulang" di FMS, kirim ulang dengan kunci baru mendapat 200 (data yang sudah
 * tercatat): pengirim memperlakukannya sebagai SENT lalu lanjut ke PDF dan email.
 *
 * Aksi ini idempoten terhadap klik ganda: baris dikunci (FOR UPDATE) dan statusnya diperiksa di dalam transaksi, jadi klik
 * kedua pada baris yang sudah PENDING ditolak dan tidak menaikkan kunci lagi.
 *
 * Otorisasi (admin = kirim ulang; super-admin = bangun ulang) dan Activity Log dikerjakan controller tahap UI; layanan
 * ini hanya mencatat siapa yang menekan di riwayat percobaan (tipe ULANG) dan kolom dibuat_ulang_oleh.
 */
final class FmsKirimUlang
{
    /** Status yang boleh dikirim ulang. SENT (sudah tercatat), DISMISSED (final), PENDING dan SENDING (sedang berjalan) tidak. */
    public const STATUS_BOLEH = [FmsOutbox::NEEDS_ADMIN, FmsOutbox::IGNORED, FmsOutbox::FAILED_RETRYABLE];

    /** Akhiran pesan penolakan bangun ulang bila data pesanan masih tidak sah: admin dapat memperbaikinya. */
    public const AKHIRAN_PERBAIKI_DATA = ' Perbaiki datanya lalu coba lagi.';

    /**
     * Akhiran bila penyebabnya diputuskan Midtrans (FmsAlasan::ditentukanMidtrans: FRAUD_BELUM_ACCEPT dan
     * FRAUD_STATUS_TIDAK_DIKETAHUI): tidak ada data web yang dapat diperbaiki, jadi admin tidak disuruh memperbaiki data.
     */
    public const AKHIRAN_KEPUTUSAN_MIDTRANS = ' Keputusan ada di Midtrans, bukan pada data web: periksa transaksinya di dasbor Midtrans, lalu coba lagi setelah statusnya berubah.';

    /** Pesan penolakan bila Midtrans tidak menjawab saat bangun ulang: baris tidak diubah, tidak ada yang perlu diperbaiki di data web. */
    public const PESAN_MIDTRANS_TERTUNDA = 'Midtrans tidak menjawab saat mengambil status transaksi, jadi pembayaran ini belum dapat dibangun ulang. Baris tidak diubah; coba lagi beberapa saat lagi.';

    public function __construct(private FmsOutboxService $outbox, private FmsOutboxPenulis $penulis) {}

    /**
     * @throws FmsKirimUlangDitolak
     */
    public function kirimUlang(FmsOutbox $baris, ?User $oleh = null, bool $bangunUlang = false): FmsOutbox
    {
        $galat = null;

        $hasil = DB::transaction(function () use ($baris, $oleh, $bangunUlang, &$galat) {
            $kunci = FmsOutbox::query()->whereKey($baris->getKey())->lockForUpdate()->first();

            if ($kunci === null) {
                $galat = 'Baris sinkron FMS tidak ditemukan.';

                return null;
            }

            if (! in_array($kunci->status_sinkron, self::STATUS_BOLEH, true)) {
                $galat = 'Baris ini tidak dapat dikirim ulang pada statusnya sekarang ('.$kunci->status_sinkron.').';

                return null;
            }

            $payload = $kunci->payload;
            $hash = $kunci->payload_sha256;
            $dibangun = false;

            if ($bangunUlang || $payload === null) {
                try {
                    $hasilBangun = $this->bangun($kunci);
                } catch (FmsTransaksiMidtransTertunda) {
                    // Midtrans tidak menjawab: web belum tahu apa-apa tentang transaksinya. Baris DIBIARKAN persis seperti
                    // semula (FAILED_RETRYABLE tidak turun ke NEEDS_ADMIN, alasan dan kunci tidak berubah); admin cukup mencoba
                    // lagi nanti.
                    $galat = self::PESAN_MIDTRANS_TERTUNDA;

                    return null;
                }

                if ($hasilBangun === null) {
                    $galat = 'Pesanan atau buku pembayaran sumber tidak ditemukan; tidak dapat dibangun ulang.';

                    return null;
                }

                if (! $hasilBangun->siapKirim()) {
                    // Simpan alasan terbaru supaya admin melihat apa yang masih salah; kunci tidak dinaikkan. Batasan (perilaku
                    // lama, sama untuk semua alasan lokal): payload, payload_sha256, dan last_http_status yang sudah ada pada baris
                    // tidak dikosongkan di sini, jadi baris yang semula berpayload tetap menyimpannya walau kini ditahan.
                    $this->penulis->ubahBila($kunci->getKey(), ['status_sinkron' => $kunci->status_sinkron], [
                        'status_sinkron' => FmsOutbox::NEEDS_ADMIN,
                        'alasan' => $hasilBangun->alasan,
                        'pesan_terakhir' => $hasilBangun->pesan !== null ? mb_substr($hasilBangun->pesan, 0, 500) : null,
                        'next_attempt_at' => null,
                        'locked_until' => null,
                    ]);
                    $galat = ($hasilBangun->pesan ?? 'Data pesanan masih belum memenuhi aturan FMS.')
                        .(FmsAlasan::ditentukanMidtrans($hasilBangun->alasan) ? self::AKHIRAN_KEPUTUSAN_MIDTRANS : self::AKHIRAN_PERBAIKI_DATA);

                    return null;
                }

                $payload = $hasilBangun->json;
                $hash = $hasilBangun->sha256();
                $dibangun = true;
            }

            $urutan = $kunci->resend_seq + 1;
            $kunciBaru = mb_substr(FmsOutbox::kunciIdempotensi($kunci->event_id, $urutan), 0, 128);

            $this->penulis->ubahBila($kunci->getKey(), ['status_sinkron' => $kunci->status_sinkron], [
                'status_sinkron' => FmsOutbox::PENDING,
                'resend_seq' => $urutan,
                'idempotency_key' => $kunciBaru,
                'payload' => $payload,
                'payload_sha256' => $hash,
                // Kunci baru = urutan backoff baru.
                'percobaan' => 0,
                'alasan' => null,
                'pesan_terakhir' => null,
                'locked_until' => null,
                'next_attempt_at' => now(),
                'last_http_status' => null,
                'dibuat_ulang_oleh' => $oleh?->getKey(),
            ]);

            $catatan = new FmsOutboxPercobaan;
            $catatan->forceFill([
                'fms_outbox_id' => $kunci->getKey(),
                'tipe' => FmsOutboxPercobaan::TIPE_ULANG,
                'idempotency_key' => $kunciBaru,
                'http_status' => null,
                'kode' => null,
                'reason' => null,
                'fms_request_id' => null,
                'durasi_ms' => null,
                'ringkasan' => $dibangun ? 'Kirim ulang dengan kunci baru; data dibangun ulang dari data terkini' : 'Kirim ulang dengan kunci baru; data beku yang sama',
                'oleh' => $oleh?->getKey(),
            ])->save();

            return $kunci->getKey();
        });

        if ($hasil === null) {
            throw new FmsKirimUlangDitolak((string) $galat);
        }

        return FmsOutbox::query()->findOrFail($hasil);
    }

    /** Pesanan dan buku sumber dimuat dengan query eksplisit (lazy loading dilarang di non-produksi). */
    private function bangun(FmsOutbox $baris): ?FmsPayloadHasil
    {
        $pesanan = PesanProgram::withTrashed()->find($baris->pesan_program_id);
        $buku = PembayaranPesanan::query()->find($baris->pembayaran_pesanan_id);

        if ($pesanan === null || $buku === null) {
            return null;
        }

        return $this->outbox->bangunHasil($pesanan, $buku, null, true);
    }
}
