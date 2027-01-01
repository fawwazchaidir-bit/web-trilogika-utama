<?php

namespace App\Services\Fms;

use App\Models\FmsOutbox;
use App\Models\FmsOutboxPercobaan;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Penulisan bersyarat ke tabel fms_outbox yang dipakai bersama oleh pengirim, pemeriksa status, dan layanan kirim ulang.
 * Hanya menyentuh fms_outbox (bukan pesanan atau buku pembayaran).
 *
 * Semua perubahan berstatus dibuat sebagai UPDATE ... WHERE bersyarat (compare-and-swap) dan mengembalikan true hanya
 * bila TEPAT satu baris berubah: dua proses yang berebut baris yang sama tidak pernah saling menimpa, dan proses yang
 * lease-nya sudah diambil alih proses lain mendapat false lalu membuang hasilnya. Portabel di MySQL/MariaDB maupun
 * SQLite (tanpa SKIP LOCKED dan tanpa FOR UPDATE).
 */
final class FmsOutboxPenulis
{
    public function __construct(private FmsKonfigurasi $konfigurasi) {}

    /**
     * UPDATE fms_outbox SET $kolom WHERE id = $id AND $syarat. true bila tepat satu baris berubah.
     *
     * @param  array<string, mixed>  $syarat  kolom => nilai yang harus sama saat ini
     * @param  array<string, mixed>  $kolom  kolom => nilai baru
     */
    public function ubahBila(int $id, array $syarat, array $kolom): bool
    {
        return FmsOutbox::query()->whereKey($id)->where($syarat)->update($kolom) === 1;
    }

    /**
     * Tandai SENT dari sebuah balasan sukses (atau dari pemeriksaan status yang menemukan pembayarannya di FMS). Menyimpan
     * nomor, jenis dokumen, dan status pembayaran dari data invoice FMS. Email: PENDING hanya bila sakelar email menyala
     * DAN baris belum punya status email (baris susulan berstatus DILEWATI tetap tidak diemail otomatis). Sakelar email
     * mati (bawaan) = status_email tetap kosong, sehingga menyalakannya kelak tidak membanjiri peserta dengan email lama.
     *
     * @param  array<string, mixed>  $syarat  syarat compare-and-swap (status, token percobaan)
     * @param  array<string, mixed>|null  $invoice  data.invoice dari FMS
     */
    public function tandaiTerkirim(FmsOutbox $baris, array $syarat, ?array $invoice, ?string $requestId, ?int $httpStatus): bool
    {
        $statusEmail = $baris->status_email;
        $emailJatuhTempo = null;

        if ($statusEmail === null && $this->konfigurasi->emailDiaktifkan()) {
            $statusEmail = FmsOutbox::PENDING;
            $emailJatuhTempo = now();
        }

        return $this->ubahBila($baris->getKey(), $syarat, [
            'status_sinkron' => FmsOutbox::SENT,
            'sent_at' => now(),
            'locked_until' => null,
            'next_attempt_at' => null,
            'alasan' => null,
            'pesan_terakhir' => null,
            'last_http_status' => $httpStatus,
            'fms_request_id' => $requestId,
            'fms_invoice_number' => self::teks($invoice['number'] ?? null, 60),
            'fms_document_type' => self::teks($invoice['documentType'] ?? null, 20),
            'fms_payment_status' => self::teks($invoice['paymentStatus'] ?? null, 20),
            'status_email' => $statusEmail,
            'email_next_attempt_at' => $emailJatuhTempo,
        ]);
    }

    /**
     * Klaim atomik satu baris untuk pengiriman EMAIL (compare-and-swap, sama dengan klaim sinkron di FmsPengirimOutbox):
     * status_email menjadi SENDING dengan lease, email_percobaan + 1. true hanya bila pemanggil menang. Syarat jatuh tempo
     * (FmsOutbox::scopeEmailJatuhTempo) ikut di dalam UPDATE, jadi dua command yang berpapasan tidak pernah mengirim email
     * yang sama dan baris yang emailnya sudah terkirim (email_sent_at terisi) tidak pernah diklaim lagi.
     */
    public function klaimEmail(int $id, CarbonInterface $sekarang, int $leaseMenit): bool
    {
        return FmsOutbox::query()
            ->whereKey($id)
            ->emailJatuhTempo($sekarang)
            ->update([
                'status_email' => FmsOutbox::SENDING,
                'email_locked_until' => $sekarang->copy()->addMinutes($leaseMenit),
                'email_percobaan' => DB::raw('email_percobaan + 1'),
            ]) === 1;
    }

    /**
     * Tambah satu baris riwayat (tabel fms_outbox_percobaan) untuk tahap email atau pengambilan PDF. Hanya metadata: tipe,
     * status HTTP, kode dan alasan FMS yang sudah dibersihkan, X-Request-Id, durasi, ringkasan pendek. Tidak pernah badan,
     * header, alamat email, atau data pribadi. $oleh = id pengguna yang menekan tombol (null = command terjadwal).
     */
    public function catatRiwayat(FmsOutbox $baris, string $tipe, ?FmsResponse $respons, string $ringkasan, ?int $oleh = null): void
    {
        $catatan = new FmsOutboxPercobaan;
        $catatan->forceFill([
            'fms_outbox_id' => $baris->getKey(),
            'tipe' => $tipe,
            'idempotency_key' => null,
            'http_status' => $respons?->status,
            'kode' => FmsAlasan::bersihkanKode($respons?->code),
            'reason' => FmsAlasan::bersihkanKode($respons?->reason),
            'fms_request_id' => $respons?->requestId,
            'durasi_ms' => $respons?->durasiMs,
            'ringkasan' => mb_substr($ringkasan, 0, 300),
            'oleh' => $oleh,
        ])->save();
    }

    /** Teks pendek yang aman disimpan: string/angka saja, karakter kontrol dibuang, dipotong. */
    public static function teks(mixed $nilai, int $maks): ?string
    {
        if (! is_string($nilai) && ! is_int($nilai)) {
            return null;
        }

        $bersih = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $nilai));

        return $bersih === '' ? null : mb_substr($bersih, 0, $maks);
    }
}
