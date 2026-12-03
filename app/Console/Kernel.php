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
