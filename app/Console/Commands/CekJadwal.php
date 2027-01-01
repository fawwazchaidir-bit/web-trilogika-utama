<?php

namespace App\Console\Commands;

use App\Support\JadwalCron;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Cek apakah cron Laravel benar-benar jalan: proc_open tersedia atau tidak, mode jadwal yang dipakai (process atau
 * in-process, lihat App\Console\Kernel::jadwalkan), dan kapan tiap command terjadwal terakhir BERHASIL.
 *
 * Tidak menjalankan command terjadwal, tidak menulis waktu terakhir berhasil, dan tidak menampilkan nilai konfigurasi; aman
 * dijalankan di produksi. Satu catatan jujur: kolom "Lolos filter" untuk entri withoutOverlapping memanggil pemeriksaan kunci milik
 * Laravel (CacheEventMutex::exists), yang pada cache berkunci (file, database, redis) MENGAMBIL lalu segera MELEPAS kunci itu. Satu
 * kali panggilan manual membuka jendela mikrodetik tempat schedule:run yang berpapasan melewati putaran command itu; jangan
 * dijalankan dalam loop rapat. Dasar checklist deploy: payments:sync-pending harus tercatat berjalan dalam 10 menit terakhir.
 */
class CekJadwal extends Command
{
    /** payments:sync-pending dijadwalkan tiap 10 menit; lebih dari ini berarti satu putaran terlewat atau cron mati. */
    public const BATAS_BASI_MENIT = 15;

    private const PERINTAH_PEMBAYARAN = 'payments:sync-pending';

    protected $signature = 'app:cek-jadwal
                            {--periksa : Keluar dengan kode 1 bila payments:sync-pending belum pernah berjalan atau sudah lebih dari 15 menit}';

    protected $description = 'Cek jadwal cron: proc_open, mode jadwal, dan waktu terakhir tiap command terjadwal berhasil';

    public function handle(Schedule $schedule): int
    {
        $events = collect($schedule->events());

        $this->line('proc_open tersedia: '.($this->procOpenTersedia() ? 'ya' : 'tidak'));
        $this->line('mode jadwal: '.$this->modeJadwal($events));
        $this->newLine();

        $this->table(
            ['Perintah', 'Cron', 'Lolos filter', 'Terakhir berhasil (WIB)'],
            $events->map(fn (Event $event): array => $this->baris($event))->all(),
        );
        $this->line('Lolos filter: tidak bila ditahan when() (mis. FMS dimatikan) atau sedang berjalan (kunci withoutOverlapping).');
        $this->newLine();

        if (config('cache.default') === 'array') {
            $this->warn('PERINGATAN: driver cache "array" tidak menyimpan data antar proses; waktu terakhir berhasil akan selalu "belum pernah". Pakai file/database/redis.');
        }

        $basi = $this->ringkasanPembayaran();

        return $basi && $this->option('periksa') ? self::FAILURE : self::SUCCESS;
    }

    /** Dipisah supaya tes bisa memalsukannya; di produksi selalu mengikuti php.ini (disable_functions). */
    protected function procOpenTersedia(): bool
    {
        return JadwalCron::procOpenTersedia();
    }

    /** "process" (Symfony Process), "in-process" (Artisan::call di proses schedule:run), atau rincian bila campuran. */
    /** @param  Collection<int, Event>  $events */
    private function modeJadwal(Collection $events): string
    {
        $dalamProses = $events->filter(fn (Event $event): bool => $event instanceof CallbackEvent)->count();

        return match (true) {
            $events->isEmpty() => 'tidak ada entri jadwal',
            $dalamProses === 0 => 'process',
            $dalamProses === $events->count() => 'in-process',
            default => "campuran ({$dalamProses} dari {$events->count()} entri in-process)",
        };
    }

    /** @return array{0: string, 1: string, 2: string, 3: string} */
    private function baris(Event $event): array
    {
        $nama = $this->nama($event);

        return [$nama, $event->expression, $event->filtersPass($this->laravel) ? 'ya' : 'tidak', $this->waktuWib(JadwalCron::terakhirBerhasil($nama))];
    }

    /** Nama jadwal = teks command lengkap (diisi Kernel::jadwalkan di kedua mode); cadangan bagi entri yang tidak lewat helper. */
    private function nama(Event $event): string
    {
        return is_string($event->description) && $event->description !== '' ? $event->description : $event->getSummaryForDisplay();
    }

    private function waktuWib(?Carbon $waktu): string
    {
        return $waktu === null ? 'belum pernah' : $waktu->copy()->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s').' WIB';
    }

    /** Cetak ringkasan payments:sync-pending; true bila basi (belum pernah atau lebih dari BATAS_BASI_MENIT menit). */
    private function ringkasanPembayaran(): bool
    {
        $terakhir = JadwalCron::terakhirBerhasil(self::PERINTAH_PEMBAYARAN);

        if ($terakhir === null) {
            $this->warn('PERINGATAN: '.self::PERINTAH_PEMBAYARAN.' belum pernah tercatat berjalan.');
            $this->petunjukCron();

            return true;
        }

        $menit = max(0, (int) $terakhir->diffInMinutes(Carbon::now(), false));

        if ($menit > self::BATAS_BASI_MENIT) {
            $this->warn('PERINGATAN: '.self::PERINTAH_PEMBAYARAN." terakhir berjalan {$menit} menit lalu (batas ".self::BATAS_BASI_MENIT.' menit).');
            $this->petunjukCron();

            return true;
        }

        $this->info(self::PERINTAH_PEMBAYARAN." berjalan {$menit} menit lalu.");

        return false;
    }

    private function petunjukCron(): void
    {
        $this->line('Pastikan crontab server berisi: * * * * * cd ~/public_html && php artisan schedule:run >> /dev/null 2>&1');
    }
}
