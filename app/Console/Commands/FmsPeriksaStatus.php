<?php

namespace App\Console\Commands;

use App\Services\Fms\FmsPemeriksaStatus;
use Illuminate\Console\Command;

/**
 * Menanyakan ke FMS apakah baris NEEDS_ADMIN sudah tercatat di sana (Finance menekan "Proses ulang"), lalu menandainya
 * SENT. Tidak pernah mengubah buku pembayaran web (lihat FmsPemeriksaStatus). Dijadwalkan tiap 30 menit.
 */
class FmsPeriksaStatus extends Command
{
    protected $signature = 'fms:periksa-status
                            {--limit=50 : Maksimal baris yang diperiksa per putaran}';

    protected $description = 'Periksa status invoice di FMS untuk baris yang menunggu tindakan admin';

    public function handle(FmsPemeriksaStatus $pemeriksa): int
    {
        $ringkasan = $pemeriksa->jalankan(max(1, (int) $this->option('limit')));

        $this->info($ringkasan->teks('FMS periksa-status'));

        return self::SUCCESS;
    }
}
