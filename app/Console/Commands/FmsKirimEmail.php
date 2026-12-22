<?php

namespace App\Console\Commands;

use App\Services\Fms\FmsPengirimEmail;
use Illuminate\Console\Command;

/**
 * Mengirim email invoice/kwitansi ke peserta untuk baris yang sudah tercatat di FMS (lihat FmsPengirimEmail untuk klaim
 * atomik, pencegah email ganda, backoff, dan sifat at-least-once). Dijadwalkan tiap menit (Console\Kernel) dengan
 * withoutOverlapping, dan hanya bila FMS_ENABLED dan FMS_EMAIL_ENABLED menyala.
 *
 * Fitur mati secara bawaan: tanpa kedua sakelar dan konfigurasi lengkap, command berakhir seketika tanpa HTTP, tanpa email,
 * dan tanpa query.
 */
class FmsKirimEmail extends Command
{
    protected $signature = 'fms:kirim-email
                            {--limit= : Maksimal email per putaran (bawaan config fms.email_batch, 10)}
                            {--detik= : Anggaran waktu satu putaran dalam detik (bawaan config fms.anggaran_detik, 40)}';

    protected $description = 'Kirim email invoice/kwitansi ke peserta untuk pembayaran yang sudah tercatat di FMS';

    public function handle(FmsPengirimEmail $pengirim): int
    {
        $limit = (int) ($this->option('limit') ?: config('fms.email_batch', 10));
        $detik = (int) ($this->option('detik') ?: config('fms.anggaran_detik', 40));

        $ringkasan = $pengirim->jalankan($limit, $detik);

        $this->info($ringkasan->teks('FMS kirim-email'));

        return self::SUCCESS;
    }
}
