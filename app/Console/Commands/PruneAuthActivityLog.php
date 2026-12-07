<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Spatie\Activitylog\Models\Activity;

/**
 * Retensi log otentikasi lebih pendek (180 hari) daripada log lain (365 hari, ditangani
 * activitylog:clean). Log login membengkak paling cepat dan paling sedikit nilai jangka panjangnya.
 */
class PruneAuthActivityLog extends Command
{
    protected $signature = 'audit:prune-auth {--days=180 : Hapus log otentikasi yang lebih tua dari ini}';

    protected $description = 'Hapus log otentikasi (login, logout, login gagal) yang sudah melewati masa simpan';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));

        $deleted = Activity::query()
            ->where('log_name', 'auth')
            ->where('created_at', '<', now()->subDays($days))
            ->delete();

        $this->info("{$deleted} log otentikasi lebih tua dari {$days} hari dihapus.");

        return self::SUCCESS;
    }
}
