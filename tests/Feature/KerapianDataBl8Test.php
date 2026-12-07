<?php

use App\Models\FbMessage;
use App\Models\Program;
use App\Models\ProgramSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

/**
 * BL-8: kerapian data. fb_messages.instansi boleh kosong (jalur insert selain formulir lead publik
 * tidak error), dan tanggal mulai program mengabaikan jadwal tanpa start_time.
 */
it('menyimpan pesan Facebook tanpa instansi', function () {
    $pesan = FbMessage::create(['fbads_id' => 1, 'name' => 'Budi', 'no_tlp' => '081234567890']);

    expect($pesan->fresh()->instansi)->toBeNull();
});

it('tetap menyimpan instansi bila diisi', function () {
    $pesan = FbMessage::create(['fbads_id' => 1, 'name' => 'Budi', 'no_tlp' => '081234567890', 'instansi' => 'PT Maju']);

    expect($pesan->fresh()->instansi)->toBe('PT Maju');
});

function bl8Program(array $jadwal): Program
{
    $program = Program::forceCreate([
        'title' => 'Program BL8', 'slug' => 'program-bl8', 'link' => 'program-bl8',
        'harga' => 1000, 'harga_dp' => 0, 'content' => 'c', 'status' => 'active', 'image' => 'x.jpg',
    ]);
    foreach ($jadwal as [$mulai, $selesai]) {
        ProgramSchedule::create([
            'program_id' => $program->id, 'start_time' => $mulai, 'end_time' => $selesai,
            'quota' => 10, 'status' => 'open',
        ]);
    }

    return Program::with('schedules')->findOrFail($program->id);
}

it('mengabaikan jadwal tanpa start_time saat menentukan tanggal mulai dan selesai', function () {
    $program = bl8Program([
        [null, '2030-01-01 10:00:00'],
        ['2026-12-10 08:00:00', '2026-12-12 16:00:00'],
        ['2026-12-20 08:00:00', '2026-12-21 16:00:00'],
    ]);

    expect(Carbon::parse($program->start_date)->format('Y-m-d H:i:s'))->toBe('2026-12-10 08:00:00')
        ->and(Carbon::parse($program->end_date)->format('Y-m-d H:i:s'))->toBe('2026-12-12 16:00:00');
});

it('mengembalikan null bila semua jadwal tanpa start_time', function () {
    $program = bl8Program([[null, '2030-01-01 10:00:00']]);

    expect($program->start_date)->toBeNull()->and($program->end_date)->toBeNull();
});

it('tanggal mulai tetap null tanpa jadwal', function () {
    $program = bl8Program([]);

    expect($program->start_date)->toBeNull();
});
