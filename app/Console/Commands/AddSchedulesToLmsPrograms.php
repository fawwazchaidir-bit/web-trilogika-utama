<?php

namespace App\Console\Commands;

use App\Models\Program;
use App\Models\ProgramSchedule;
use Illuminate\Console\Command;

class AddSchedulesToLmsPrograms extends Command
{
    protected $signature = 'programs:add-lms-schedules';
    protected $description = 'Add default Self-Paced schedules to LMS programs that are missing them';

    public function handle()
    {
        $programs = Program::whereNotNull('lms_course_id')
            ->whereDoesntHave('schedules')
            ->get();

        if ($programs->isEmpty()) {
            $this->info('All LMS programs already have schedules!');
            return 0;
        }

        $this->info("Found {$programs->count()} LMS programs without schedules...");

        foreach ($programs as $program) {
            // Also ensure 'link' is set for registration
            if (empty($program->link)) {
                $program->update(['link' => $program->slug]);
            }

            ProgramSchedule::create([
                'program_id' => $program->id,
                'start_time' => now(),
                'end_time' => now()->addYears(10),
                'quota' => 99999,
                'status' => 'open',
                'notes' => 'Online Self-Paced Learning - Belajar Mandiri',
            ]);

            $this->line("✓ {$program->title}");
        }

        $this->info('Done! All LMS programs now have schedules.');
        return 0;
    }
}
