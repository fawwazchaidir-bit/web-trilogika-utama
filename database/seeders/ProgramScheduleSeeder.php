<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Program;

class ProgramScheduleSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $programs = Program::all();

        foreach ($programs as $program) {
            // create 2 schedules per program as example
            $program->schedules()->create([
                'start_time' => now()->toDateTimeString(),
                'end_time' => now()->addDays(10)->toDateTimeString(),
                'quota' => rand(10, 30),
                'status' => 'open',
            ]);

            $program->schedules()->create([
                'start_time' => now()->addWeeks(1)->toDateTimeString(),
                'end_time' => now()->addWeeks(1)->addDays(7)->toDateTimeString(),
                'quota' => rand(10, 30),
                'status' => 'open',
            ]);
        }
    }
}
