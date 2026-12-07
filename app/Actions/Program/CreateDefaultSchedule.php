<?php

namespace App\Actions\Program;

use App\Models\Program;
use App\Models\ProgramSchedule;

/**
 * Jadwal "Self-Paced" untuk program yang terhubung ke kursus LMS: dibuka sekarang,
 * berlaku 10 tahun, kuota praktis tanpa batas. Hanya dibuat bila program belum
 * punya jadwal sama sekali (jadwal yang sudah di-soft-delete tidak dihitung),
 * sehingga aman dipanggil berulang setiap program disimpan.
 */
class CreateDefaultSchedule
{
    public function handle(Program $program): void
    {
        if ($program->schedules()->exists()) {
            return;
        }

        ProgramSchedule::create([
            'program_id' => $program->id,
            'start_time' => now(),
            'end_time' => now()->addYears(10),
            'quota' => 99999,
            'status' => 'open',
            'notes' => 'Online Self-Paced Learning - Belajar Mandiri',
        ]);
    }
}
