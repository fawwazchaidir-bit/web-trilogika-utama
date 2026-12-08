<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // Rekonsiliasi status pembayaran Midtrans (jaring pengaman webhook).
        // Server wajib menjalankan cron: * * * * * php artisan schedule:run
        $schedule->command('payments:sync-pending')
            ->everyTenMinutes()
            ->withoutOverlapping(30);

        // Retensi log aktivitas: log otentikasi 180 hari, log lain 365 hari.
        $schedule->command('audit:prune-auth --days=180')->dailyAt('02:10');
        $schedule->command('activitylog:clean --days=365 --force')->dailyAt('02:20');

        // Token undangan admin (24 jam) yang kedaluwarsa tidak dipakai lagi tetapi barisnya menumpuk di tabelnya.
        // Broker `invites` bukan broker bawaan, jadi namanya harus disebut agar yang dibersihkan tabel yang benar.
        $schedule->command('auth:clear-resets invites')->dailyAt('02:30');
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
