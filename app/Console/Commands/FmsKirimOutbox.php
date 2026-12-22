<?php

namespace App\Console\Commands;

use App\Services\Fms\FmsPengirimOutbox;
use Illuminate\Console\Command;

/**
 * Mengirim baris outbox FMS yang jatuh tempo ke POST /participant-payments (lihat FmsPengirimOutbox untuk klaim, kunci
 * idempotensi, backoff, dan sakelar sirkuit). Dijadwalkan tiap menit (Console\Kernel) dengan withoutOverlapping.
 *
 * Fitur mati secara bawaan: tanpa FMS_ENABLED dan konfigurasi lengkap, command berakhir seketika tanpa HTTP dan tanpa query.
 */
class FmsKirimOutbox extends Command
{
    protected $signature = 'fms:kirim-outbox
                            {--limit= : Maksimal baris per putaran (bawaan config fms.batch, 25)}
                            {--detik= : Anggaran waktu satu putaran dalam detik (bawaan config fms.anggaran_detik, 40)}';

    protected $description = 'Kirim pembayaran peserta yang menunggu di outbox ke FMS (invoice otomatis)';

    public function handle(FmsPengirimOutbox $pengirim): int
    {
        $limit = (int) ($this->option('limit') ?: config('fms.batch', 25));
        $detik = (int) ($this->option('detik') ?: config('fms.anggaran_detik', 40));

        $ringkasan = $pengirim->jalankan($limit, $detik);

        $this->info($ringkasan->teks('FMS kirim-outbox'));

        return self::SUCCESS;
    }
}
