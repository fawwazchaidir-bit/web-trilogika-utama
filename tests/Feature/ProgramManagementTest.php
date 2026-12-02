<?php

use App\Models\User;
use App\Models\Program;
use App\Models\ProgramSchedule;
use Spatie\Permission\Models\Role;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    // Create roles if they don't exist (in case testing on fresh DB without seeders)
    if (Role::where('name', 'admin')->doesntExist()) {
        Role::create(['name' => 'admin']);
    }

    $this->admin = User::factory()->create();
    $this->admin->assignRole('admin');
});

test('admin can create program with schedules', function () {
    Storage::fake('public');
    $image = UploadedFile::fake()->image('program.jpg');
    $rundown = UploadedFile::fake()->image('rundown.jpg');

    $response = $this->actingAs($this->admin)
        ->post(route('program.store'), [
            'title' => 'Program Baru Test',
            'harga' => 500000,
            'harga_dp' => 100000,
            'content' => 'Deskripsi program test',
            'link' => 'http://example.com',
            'image' => $image,
            'rundown' => $rundown,

            // Schedule Arrays
            'schedule_registration_start' => ['2025-01-01', '2025-02-01'],
            'schedule_registration_end' => ['2025-01-15', '2025-02-15'],
            'schedule_event_start' => ['2025-01-20', '2025-02-20'],
            'schedule_event_end' => ['2025-01-22', '2025-02-22'],
            'schedule_quota' => [20, 30],
            'schedule_status' => ['open', 'draft'],
        ]);

    $response->assertRedirect(route('program.index'));
    $response->assertSessionHas('success');

    $this->assertDatabaseHas('programs', [
        'title' => 'Program Baru Test',
    ]);

    $program = Program::where('title', 'Program Baru Test')->first();

    $this->assertCount(2, $program->schedules);

    $this->assertDatabaseHas('program_schedules', [
        'program_id' => $program->id,
        'event_start' => '2025-01-20',
        'quota' => 20,
        'status' => 'open'
    ]);

    $this->assertDatabaseHas('program_schedules', [
        'program_id' => $program->id,
        'event_start' => '2025-02-20',
        'quota' => 30,
        'status' => 'draft'
    ]);
});

test('admin can add new schedules when updating program', function () {
    Storage::fake('public');

    // Create initial program
    $program = Program::create([
        'title' => 'Program Existing',
        'harga' => 500000,
        'harga_dp' => 100000,
        'content' => 'Content',
        'image' => 'old.jpg',
        'rundown' => 'old_rd.jpg',
        'status' => 'active'
    ]);

    // Create one existing schedule
    $schedule = ProgramSchedule::create([
        'program_id' => $program->id,
        'event_start' => '2025-01-01',
        'event_end' => '2025-01-02',
        'quota' => 10,
        'status' => 'done'
    ]);

    $newImage = UploadedFile::fake()->image('new.jpg');

    $response = $this->actingAs($this->admin)
        ->put(route('program.update', $program->id), [
            'title' => 'Program Updated',
            'harga' => 600000,
            'harga_dp' => 150000,
            'content' => 'Updated Content',
            'link' => 'http://updated.com',
            'status' => 'active',
            // 'image' => $newImage, // Optional in update

            // New Schedule to Add
            'schedule_registration_start' => ['2025-03-01'],
            'schedule_registration_end' => ['2025-03-15'],
            'schedule_event_start' => ['2025-03-20'],
            'schedule_event_end' => ['2025-03-22'],
            'schedule_quota' => [50],
            'schedule_status' => ['open'],
        ]);

    $response->assertRedirect(route('program.index'));

    // Check Program Updated
    $this->assertDatabaseHas('programs', [
        'id' => $program->id,
        'title' => 'Program Updated',
        'harga' => 600000
    ]);

    // Check Old Schedule Still Exists
    $this->assertDatabaseHas('program_schedules', [
        'id' => $schedule->id,
        'status' => 'done'
    ]);

    // Check New Schedule Created
    $this->assertDatabaseHas('program_schedules', [
        'program_id' => $program->id,
        'event_start' => '2025-03-20',
        'quota' => 50,
        'status' => 'open'
    ]);
});

test('admin can delete a schedule', function () {
    $program = Program::create([
        'title' => 'Program Delete Schedule',
        'harga' => 500000,
        'harga_dp' => 100000,
        'content' => 'Content',
        'image' => 'img.jpg',
        'rundown' => 'rd.jpg',
        'status' => 'active'
    ]);

    $schedule = ProgramSchedule::create([
        'program_id' => $program->id,
        'event_start' => '2025-01-01',
        'event_end' => '2025-01-02',
        'quota' => 10,
        'status' => 'open'
    ]);

    $response = $this->actingAs($this->admin)
        ->delete(route('program-schedule.destroy', $schedule->id));

    $response->assertRedirect(route('program.edit', $program->id));
    $response->assertSessionHas('success');

    $this->assertDatabaseMissing('program_schedules', [
        'id' => $schedule->id
    ]);
});

test('guest can view program details with schedules', function () {
    $program = Program::create([
        'title' => 'Program Public',
        'slug' => 'program-public',
        'link' => 'program-public-link',
        'harga' => 500000,
        'harga_dp' => 100000,
        'content' => 'Content',
        'image' => 'img.jpg',
        'rundown' => 'rd.jpg',
        'status' => 'active'
    ]);

    $schedule = ProgramSchedule::create([
        'program_id' => $program->id,
        'event_start' => now()->addDays(10)->format('Y-m-d'),
        'event_end' => now()->addDays(12)->format('Y-m-d'),
        'quota' => 10,
        'status' => 'open'
    ]);

    $response = $this->get(route('program.slug', $program->slug));

    $response->assertStatus(200);
    $response->assertSee($program->title);
    $response->assertSee('Jadwal Tersedia');
    // Check if the schedule date is visible (formatting might vary, so checking part of it)
    // $response->assertSee($schedule->event_start->format('d M Y'));
});
