<?php

namespace App\Console;

use App\Services\Fms\FmsKonfigurasi;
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

        // Integrasi FMS (invoice otomatis dari pembayaran Midtrans). Mati secara bawaan: semua tugas pengirim (outbox, email, periksa status,
        // pencocokan) baru berjalan bila FMS_ENABLED=true (tidak ada proses PHP yang dijalankan tiap menit untuk fitur yang mati); setiap command juga
        // memeriksa konfigurasi lengkap sendiri. withoutOverlapping: satu putaran tidak boleh menumpuk dengan putaran
        // sebelumnya (kedaluwarsa kunci dalam menit, aman bila proses mati di tengah).
        $fmsMenyala = fn (): bool => (new FmsKonfigurasi)->diaktifkan();

        $schedule->command('fms:kirim-outbox')->everyMinute()->withoutOverlapping(10)->when($fmsMenyala);
        // Email invoice/kwitansi ke peserta: hanya bila sakelar email (FMS_EMAIL_ENABLED, bawaan mati) juga menyala.
        $schedule->command('fms:kirim-email')->everyMinute()->withoutOverlapping(10)
            ->when(fn (): bool => $fmsMenyala() && (new FmsKonfigurasi)->emailDiaktifkan());
        $schedule->command('fms:periksa-status')->everyThirtyMinutes()->withoutOverlapping(30)->when($fmsMenyala);
        $schedule->command('fms:cocokkan-outbox')->hourly()->withoutOverlapping(30)->when($fmsMenyala);
        // Retensi data pribadi berjalan juga saat fitur mati (data lama tetap harus dipangkas).
        $schedule->command('fms:prune')->dailyAt('02:40');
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
