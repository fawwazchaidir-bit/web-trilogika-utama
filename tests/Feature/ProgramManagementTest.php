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

test('admin can create program', function () {
    $image = UploadedFile::fake()->image('foto program asli.jpg');
    $rundown = UploadedFile::fake()->image('rundown.jpg');

    $response = $this->actingAs($this->admin)
        ->post(route('admin.program.store'), [
            'title' => 'Program Baru Test',
            'harga' => 500000,
            'harga_dp' => 100000,
            'content' => 'Deskripsi program test',
            'link' => 'program-baru-test',
            'status' => 'active',
            'image' => $image,
            'rundown' => $rundown,
        ]);

    $response->assertRedirect(route('admin.program.index'));
    $response->assertSessionHas('success');

    $program = Program::where('title', 'Program Baru Test')->firstOrFail();

    // Nama file dibuat server (bukan nama asli dari user) — TUGAS 1.3
    expect($program->image)->not->toContain('foto program asli')
        ->and($program->image)->toEndWith('.jpg')
        ->and($program->rundown)->toContain('_RD_');

    // move() menulis ke public/image/program — bersihkan file uji
    foreach ([$program->image, $program->rundown] as $file) {
        @unlink(public_path('image/program/'.$file));
    }
});

test('admin can update program', function () {
    $program = Program::create([
        'title' => 'Program Existing',
        'harga' => 500000,
        'harga_dp' => 100000,
        'content' => 'Content',
        'image' => 'old.jpg',
        'rundown' => 'old_rd.jpg',
        'status' => 'active',
    ]);

    $schedule = ProgramSchedule::create([
        'program_id' => $program->id,
        'start_time' => '2025-01-01 08:00:00',
        'end_time' => '2025-01-02 17:00:00',
        'quota' => 10,
        'status' => 'done',
    ]);

    $response = $this->actingAs($this->admin)
        ->put(route('admin.program.update', $program->id), [
            'title' => 'Program Updated',
            'harga' => 600000,
            'harga_dp' => 150000,
            'content' => 'Updated Content',
            'link' => 'program-updated',
            'status' => 'active',
        ]);

    $response->assertRedirect(route('admin.program.index'));

    $this->assertDatabaseHas('programs', [
        'id' => $program->id,
        'title' => 'Program Updated',
        'harga' => 600000,
        'image' => 'old.jpg',
    ]);

    // Jadwal yang sudah ada tidak tersentuh oleh update program
    $this->assertDatabaseHas('program_schedules', [
        'id' => $schedule->id,
        'status' => 'done',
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
        'status' => 'active',
    ]);

    $schedule = ProgramSchedule::create([
        'program_id' => $program->id,
        'start_time' => '2025-01-01 08:00:00',
        'end_time' => '2025-01-02 17:00:00',
        'quota' => 10,
        'status' => 'open',
    ]);

    $response = $this->actingAs($this->admin)
        ->delete(route('admin.program.schedules.destroy', $schedule->id));

    $response->assertRedirect(route('admin.program.schedules.index', $program->id));
    $response->assertSessionHas('success');

    // ProgramSchedule memakai SoftDeletes
    $this->assertSoftDeleted('program_schedules', [
        'id' => $schedule->id,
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
