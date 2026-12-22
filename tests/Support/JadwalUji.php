<?php

namespace Tests\Support;

use App\Console\Kernel;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * Membangun Schedule baru lewat subclass App\Console\Kernel dengan hasil deteksi proc_open yang dikunci. Kernel::schedule() sudah
 * dipanggil saat aplikasi tes dibuat (dengan proc_open mesin ini), jadi tes memakai Schedule baru ini dan mengikatnya ke container
 * sebelum menjalankan schedule:run atau app:cek-jadwal.
 */
final class JadwalUji
{
    public static function bangun(bool $procOpenTersedia): Schedule
    {
        $kernel = new class(app(), app(Dispatcher::class)) extends Kernel
        {
            public bool $procOpen = true;

            protected function procOpenTersedia(): bool
            {
                return $this->procOpen;
            }

            public function bangun(): Schedule
            {
                $schedule = new Schedule(config('app.timezone'));
                $this->schedule($schedule);

                return $schedule;
            }
        };
        $kernel->procOpen = $procOpenTersedia;

        $schedule = $kernel->bangun();
        app()->instance(Schedule::class, $schedule);

        return $schedule;
    }
}
