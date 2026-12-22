<?php

namespace App\Console\Commands;

use App\Services\Fms\FmsPemangkas;
use Illuminate\Console\Command;

/**
 * Retensi data integrasi FMS: riwayat percobaan lebih tua dari 90 hari dihapus dan payload beku (data pribadi peserta)
 * dikosongkan 90 hari sejak dibuat pada baris berstatus akhir (SENT, DISMISSED, IGNORED); baris yang belum selesai tidak pernah
 * dipangkas (lihat FmsPemangkas). Dijadwalkan harian. Berjalan juga saat fitur FMS mati.
 */
class FmsPrune extends Command
{
    protected $signature = 'fms:prune
                            {--dry-run : Hanya hitung, jangan hapus atau kosongkan}';

    protected $description = 'Pangkas riwayat percobaan FMS dan kosongkan payload lama';

    public function handle(FmsPemangkas $pemangkas): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $this->info($pemangkas->jalankan($dryRun)->teks('FMS prune'.($dryRun ? ' (dry-run)' : '')));

        return self::SUCCESS;
    }
}
