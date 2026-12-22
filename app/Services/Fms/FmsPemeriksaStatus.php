<?php

namespace App\Services\Fms;

use App\Models\FmsOutbox;
use App\Models\FmsOutboxPercobaan;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pemeriksa status (command fms:periksa-status, tiap 30 menit): FMS tidak memanggil balik web. Setelah Finance menekan
 * "Proses ulang" di Pengecualian integrasi FMS dan berhasil, baris di web masih NEEDS_ADMIN. Pemeriksa ini menanyakan
 * GET /participant-payments/{orderId} untuk baris NEEDS_ADMIN yang pernah dikirim; bila payments[] memuat externalId baris
 * itu (dan belum dibalikkan/reversed), pembayaran sudah tercatat di FMS dan baris otomatis menjadi SENT (status email
 * mengikuti aturan FmsOutboxPenulis::tandaiTerkirim), sehingga PDF dan email dapat jalan.
 *
 * TIDAK PERNAH mengubah buku pembayaran atau pesanan di web (invarian: web adalah sumber kebenaran uang peserta). Yang
 * ditulis hanya baris outbox dan riwayat percobaan (tipe STATUS).
 *
 * Penentuan "selesai": invoice dianggap selesai di FMS bila settledByCreditNote = true, atau (status ISSUED dan payable
 * <= 0). Sisa tagihan TIDAK dibaca dari balance atau paymentStatus (kontrak v1.1 §9 butir 11: nota kredit tidak mengubah
 * keduanya). Invoice yang selesai tanpa memuat pembayaran ini tidak menjadi SENT (uangnya belum tercatat di FMS); hanya
 * dicatat di riwayat supaya admin tahu bahwa yang tersisa adalah keputusan manual (refund atau nota kredit).
 *
 * Jadwal pemeriksaan per baris disimpan di next_attempt_at (untuk baris NEEDS_ADMIN kolom ini tidak dipakai pengirim;
 * kosong = segera): 25 menit untuk baris yang baru (2 hari pertama), 3 jam sampai 14 hari, lalu 12 jam, supaya baris yang
 * dibiarkan admin tidak ditanyakan ke FMS sepanjang hari tanpa batas.
 *
 * Gangguan sistem (401/403/429/503, tiga gagal koneksi beruntun) membuka sakelar sirkuit yang SAMA dengan pengirim;
 * selama terbuka pemeriksa tidak memanggil FMS. 404 INVOICE_NOT_FOUND adalah keadaan normal (belum diproses Finance).
 *
 * GALAT PROGRAM TAK TERDUGA pada SATU baris (keputusan pemilik R-8, F-2): sebelumnya pengecualian dari satu baris keluar dari
 * seluruh putaran, dan karena jadwalnya tidak maju baris itu selalu di depan antrean sehingga baris di belakangnya tidak
 * pernah diperiksa. Sekarang galat per baris ditangkap: baris itu dijadwalkan ulang seperti pemeriksaan yang belum
 * menemukan apa-apa (lihat jadwalBerikut) dan putaran LANJUT; setelah FmsAlasan::MAKS_GALAT_PER_PUTARAN galat program
 * dalam satu putaran, putaran BERHENTI. Tidak ada eskalasi per baris: baris yang diperiksa SUDAH NEEDS_ADMIN (tampil di
 * "perlu tindakan"), jadi tidak ada keadaan yang lebih tinggi untuk dituju dan tidak ada hitungan beruntun yang perlu
 * disimpan. Galat INFRASTRUKTUR (database putus, deadlock; FmsGalatInfrastruktur) menghentikan putaran. Log hanya memuat
 * uuid pesanan dan nama kelas pengecualian (pesannya dapat memuat nilai bind atau data peserta).
 */
final class FmsPemeriksaStatus
{
    public function __construct(
        private FmsKonfigurasi $konfigurasi,
        private FmsSirkuit $sirkuit,
        private FmsOutboxPenulis $penulis,
    ) {}

    public function jalankan(int $limit, ?FmsClient $klien = null): FmsRingkasan
    {
        $ringkasan = new FmsRingkasan;

        if (! $this->konfigurasi->aktif()) {
            $ringkasan->berhenti = FmsRingkasan::BERHENTI_NONAKTIF;

            return $ringkasan;
        }

        if ($this->sirkuit->terbuka()) {
            $ringkasan->berhenti = FmsRingkasan::BERHENTI_SIRKUIT;
            $ringkasan->sirkuitSampai = $this->sirkuit->sampai()?->toIso8601String();

            return $ringkasan;
        }

        $klien ??= FmsClient::dariKonfigurasi($this->konfigurasi);
        $sekarang = Carbon::now();

        $daftar = FmsOutbox::query()
            ->where('status_sinkron', FmsOutbox::NEEDS_ADMIN)
            ->whereNotNull('payload')
            ->whereNotNull('last_http_status')
            ->where(fn (Builder $q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', $sekarang))
            ->orderBy('next_attempt_at')
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get();

        $galatProgram = 0;

        foreach ($daftar as $baris) {
            if ($this->sirkuit->terbuka()) {
                $ringkasan->berhenti = FmsRingkasan::BERHENTI_SIRKUIT;
                $ringkasan->sirkuitSampai = $this->sirkuit->sampai()?->toIso8601String();
                break;
            }

            try {
                $this->periksa($baris, $klien, $ringkasan);
            } catch (Throwable $e) {
                $ringkasan->tambah('galat');

                if (! $this->tanganiGalat($baris, $e)) {
                    $ringkasan->berhenti = FmsRingkasan::BERHENTI_GALAT;
                    break;
                }

                if (++$galatProgram >= FmsAlasan::MAKS_GALAT_PER_PUTARAN) {
                    $ringkasan->berhenti = FmsRingkasan::BERHENTI_GALAT;
                    $this->laporkanBatasPutaran($galatProgram);
                    break;
                }
            }
        }

        return $ringkasan;
    }

    /**
     * Galat tak terduga saat memeriksa satu baris. Mengembalikan true bila putaran boleh lanjut ke baris berikutnya (galat
     * program: pemeriksaan baris ini sudah dijadwalkan ulang), false bila harus berhenti (galat infrastruktur, atau
     * penjadwalan ulang itu sendiri gagal sehingga database patut dicurigai). Tidak pernah melempar dan tidak pernah
     * mencatat pesan pengecualian. Tidak ada klaim atau lease di jalur ini, jadi tidak ada yang perlu dilepas.
     */
    private function tanganiGalat(FmsOutbox $baris, Throwable $e): bool
    {
        $infrastruktur = FmsGalatInfrastruktur::menghentikanPutaran($e);
        $lanjut = ! $infrastruktur;

        if ($lanjut) {
            try {
                // Seperti "belum tercatat": baris yang bermasalah tidak lagi selalu di depan antrean.
                $this->penulis->ubahBila($baris->getKey(), ['status_sinkron' => FmsOutbox::NEEDS_ADMIN], [
                    'next_attempt_at' => $this->jadwalBerikut($baris->created_at),
                ]);
            } catch (Throwable) {
                $lanjut = false;
            }
        }

        $pesan = match (true) {
            $infrastruktur => 'FMS: galat infrastruktur saat memeriksa status satu baris; putaran dihentikan.',
            ! $lanjut => 'FMS: galat program saat memeriksa status satu baris, dan penjadwalan ulangnya gagal; putaran dihentikan.',
            default => 'FMS: galat program saat memeriksa status satu baris; pemeriksaan baris itu dijadwalkan ulang dan putaran dilanjutkan.',
        };

        try {
            Log::error($pesan, [
                'order_uuid' => (string) $baris->order_uuid,
                'exception' => $e::class,
            ]);
        } catch (Throwable) {
            // Tidak ada lagi tempat melapor.
        }

        return $lanjut;
    }

    /** Satu peringatan saat putaran dihentikan oleh batas galat program per putaran (tanpa data baris). */
    private function laporkanBatasPutaran(int $jumlah): void
    {
        try {
            Log::warning('FMS: putaran periksa-status dihentikan karena galat program berulang dalam satu putaran; baris sisanya menunggu putaran berikutnya.', [
                'galat_program' => $jumlah,
            ]);
        } catch (Throwable) {
            // Tidak ada lagi tempat melapor.
        }
    }

    private function periksa(FmsOutbox $baris, FmsClient $klien, FmsRingkasan $ringkasan): void
    {
        $respons = $klien->status((string) $baris->order_uuid);
        $ringkasan->tambah('diperiksa');

        $bukaSirkuit = FmsSirkuit::sebabDariRespons($respons);

        if ($this->sirkuit->catatKoneksi($respons->jaringanGagal) && $bukaSirkuit === null) {
            $bukaSirkuit = 'KONEKSI_GAGAL_BERUNTUN';
        }

        if ($bukaSirkuit !== null) {
            $sampai = $this->sirkuit->buka($bukaSirkuit, $respons->retryAfter);
            Log::warning('FMS: sakelar sirkuit dibuka saat memeriksa status; pemeriksaan dihentikan sementara.', [
                'sebab' => $bukaSirkuit,
                'http' => $respons->status,
                'request_id' => $respons->requestId,
                'ditutup_pada' => $sampai->toIso8601String(),
            ]);
            $ringkasan->tambah('gangguan');
            $ringkasan->berhenti = FmsRingkasan::BERHENTI_SIRKUIT;
            $ringkasan->sirkuitSampai = $sampai->toIso8601String();

            return;
        }

        $data = $respons->berhasil() ? $respons->data() : null;
        $invoice = is_array($data['invoice'] ?? null) ? $data['invoice'] : null;
        $ditemukan = $data !== null && $this->pembayaranDitemukan($data, (string) $baris->event_id);

        $this->catatRiwayat($baris, $respons, $invoice, $data, $ditemukan);

        if ($ditemukan) {
            $this->penulis->tandaiTerkirim(
                $baris,
                ['status_sinkron' => FmsOutbox::NEEDS_ADMIN],
                $invoice,
                $respons->requestId,
                $respons->status,
            );
            $ringkasan->tambah('terkirim');

            return;
        }

        // Belum ada (404 normal), belum diproses Finance, atau gangguan sesaat: periksa lagi nanti.
        $this->penulis->ubahBila($baris->getKey(), ['status_sinkron' => FmsOutbox::NEEDS_ADMIN], [
            'next_attempt_at' => $this->jadwalBerikut($baris->created_at),
        ]);
        $ringkasan->tambah($respons->berhasil() || $respons->status === 404 ? 'belum_tercatat' : 'gangguan');
    }

    /**
     * Apakah payments[] memuat pembayaran dengan externalId ini yang belum dibalikkan? Pembayaran yang dicatat manual oleh
     * Finance di FMS punya externalId null dan tidak pernah cocok.
     *
     * @param  array<string, mixed>  $data
     */
    private function pembayaranDitemukan(array $data, string $eventId): bool
    {
        $pembayaran = $data['payments'] ?? null;

        if (! is_array($pembayaran) || $eventId === '') {
            return false;
        }

        foreach ($pembayaran as $baris) {
            if (is_array($baris) && ($baris['externalId'] ?? null) === $eventId && ($baris['reversed'] ?? false) !== true) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>|null  $invoice
     * @param  array<string, mixed>|null  $data
     */
    private function catatRiwayat(FmsOutbox $baris, FmsResponse $respons, ?array $invoice, ?array $data, bool $ditemukan): void
    {
        $bagian = ['HTTP '.$respons->status];

        if ($respons->jaringanGagal) {
            $bagian = ['Tidak ada jawaban (jaringan)'];
        } elseif ($invoice !== null) {
            $bagian[] = $ditemukan ? 'pembayaran ditemukan di FMS' : 'pembayaran belum ada di FMS';
            $bagian[] = 'selesai='.($this->invoiceSelesai($invoice) ? 'ya' : 'tidak');

            if (is_int($invoice['payable'] ?? null)) {
                $bagian[] = 'payable='.$invoice['payable'];
            }

            $bagian[] = 'nota_kredit_melunasi='.(($invoice['settledByCreditNote'] ?? false) === true ? 'ya' : 'tidak');
            $bagian[] = 'jumlah_pembayaran='.(is_array($data['payments'] ?? null) ? count($data['payments']) : 0);
        }

        $catatan = new FmsOutboxPercobaan;
        $catatan->forceFill([
            'fms_outbox_id' => $baris->getKey(),
            'tipe' => FmsOutboxPercobaan::TIPE_STATUS,
            'idempotency_key' => null,
            'http_status' => $respons->status,
            'kode' => FmsAlasan::bersihkanKode($respons->code),
            'reason' => FmsAlasan::bersihkanKode($respons->reason),
            'fms_request_id' => $respons->requestId,
            'durasi_ms' => $respons->durasiMs,
            'ringkasan' => mb_substr(implode(', ', $bagian), 0, 300),
            'oleh' => null,
        ])->save();
    }

    /**
     * Invoice dianggap selesai di FMS: nota kredit melunasi sisa, atau berstatus ISSUED tanpa sisa yang dapat dibayar.
     * Memakai payable dan settledByCreditNote (kontrak v1.1), bukan balance atau paymentStatus.
     *
     * @param  array<string, mixed>  $invoice
     */
    public function invoiceSelesai(array $invoice): bool
    {
        if (($invoice['settledByCreditNote'] ?? false) === true) {
            return true;
        }

        return ($invoice['status'] ?? null) === 'ISSUED' && is_int($invoice['payable'] ?? null) && $invoice['payable'] <= 0;
    }

    private function jadwalBerikut(?CarbonInterface $dibuat): CarbonInterface
    {
        $umurHari = $dibuat !== null ? $dibuat->diffInDays(Carbon::now()) : 0;

        $menit = match (true) {
            $umurHari < 2 => 25,
            $umurHari < 14 => 180,
            default => 720,
        };

        return Carbon::now()->addMinutes($menit);
    }
}
