<?php

namespace App\Console;

use App\Services\Fms\FmsKonfigurasi;
use App\Support\JadwalCron;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     *
     * Semua entri didaftarkan lewat jadwalkan(), bukan $schedule->command() langsung: di server yang mematikan proc_open
     * bagi PHP CLI (cPanel), command terjadwal harus dijalankan di dalam proses schedule:run itu sendiri.
     */
    protected function schedule(Schedule $schedule): void
    {
        // Rekonsiliasi status pembayaran Midtrans (jaring pengaman webhook).
        // Server wajib menjalankan cron: * * * * * php artisan schedule:run
        $this->jadwalkan($schedule, 'payments:sync-pending')
            ->everyTenMinutes()
            ->withoutOverlapping(30);

        // Retensi log aktivitas: log otentikasi 180 hari, log lain 365 hari.
        $this->jadwalkan($schedule, 'audit:prune-auth --days=180')->dailyAt('02:10');
        $this->jadwalkan($schedule, 'activitylog:clean --days=365 --force')->dailyAt('02:20');

        // Token undangan admin (24 jam) yang kedaluwarsa tidak dipakai lagi tetapi barisnya menumpuk di tabelnya.
        // Broker `invites` bukan broker bawaan, jadi namanya harus disebut agar yang dibersihkan tabel yang benar.
        $this->jadwalkan($schedule, 'auth:clear-resets invites')->dailyAt('02:30');

        // Integrasi FMS (invoice otomatis dari pembayaran Midtrans). Mati secara bawaan: semua tugas pengirim (outbox, email, periksa status,
        // pencocokan) baru berjalan bila FMS_ENABLED=true (tidak ada proses PHP yang dijalankan tiap menit untuk fitur yang mati); setiap command juga
        // memeriksa konfigurasi lengkap sendiri. withoutOverlapping: satu putaran tidak boleh menumpuk dengan putaran
        // sebelumnya (kedaluwarsa kunci dalam menit, aman bila proses mati di tengah).
        $fmsMenyala = fn (): bool => (new FmsKonfigurasi)->diaktifkan();

        $this->jadwalkan($schedule, 'fms:kirim-outbox')->everyMinute()->withoutOverlapping(10)->when($fmsMenyala);
        // Email invoice/kwitansi ke peserta: hanya bila sakelar email (FMS_EMAIL_ENABLED, bawaan mati) juga menyala.
        $this->jadwalkan($schedule, 'fms:kirim-email')->everyMinute()->withoutOverlapping(10)
            ->when(fn (): bool => $fmsMenyala() && (new FmsKonfigurasi)->emailDiaktifkan());
        $this->jadwalkan($schedule, 'fms:periksa-status')->everyThirtyMinutes()->withoutOverlapping(30)->when($fmsMenyala);
        $this->jadwalkan($schedule, 'fms:cocokkan-outbox')->hourly()->withoutOverlapping(30)->when($fmsMenyala);
        // Retensi data pribadi berjalan juga saat fitur mati (data lama tetap harus dipangkas).
        $this->jadwalkan($schedule, 'fms:prune')->dailyAt('02:40');
    }

    /**
     * Daftarkan satu command terjadwal. Nama jadwal = teks command lengkap (termasuk argumen), unik dan sama dengan
     * yang diketik di terminal; juga kunci cache waktu terakhir berhasil (jadwal:terakhir:{nama}, lihat app:cek-jadwal).
     *
     * - proc_open tersedia: $schedule->command() seperti biasa (Symfony Process, satu proses PHP per command). Waktu
     *   terakhir berhasil dicatat lewat onSuccess dan exit code bukan 0 dicatat lewat onFailure.
     * - proc_open tidak tersedia: $schedule->call() yang memanggil Artisan::call di dalam proses ini. name() WAJIB
     *   dipasang sebelum pemanggil menambahkan withoutOverlapping(), kalau tidak Laravel melempar LogicException.
     *   Galat satu command ditangkap di callback sehingga command berikutnya di putaran yang sama tetap jalan.
     */
    private function jadwalkan(Schedule $schedule, string $perintah): Event
    {
        if (! $this->procOpenTersedia()) {
            return $schedule
                ->call(fn (): bool => JadwalCron::jalankanDalamProses($perintah))
                ->name($perintah);
        }

        $event = $schedule->command($perintah)->name($perintah);

        return $event
            ->onSuccess(fn () => JadwalCron::catatBerhasil($perintah))
            ->onFailure(fn () => JadwalCron::catatKodeKeluar($perintah, (int) $event->exitCode));
    }

    /**
     * Apakah Symfony Process (proc_open) bisa dipakai di PHP CLI ini. Method terpisah supaya tes bisa memalsukannya
     * lewat subclass Kernel; di produksi selalu mengikuti php.ini (disable_functions).
     */
    protected function procOpenTersedia(): bool
    {
        return JadwalCron::procOpenTersedia();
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
