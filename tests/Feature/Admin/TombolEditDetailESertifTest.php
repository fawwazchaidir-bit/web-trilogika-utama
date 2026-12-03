<?php

use App\Models\ESertif;
use App\Models\Peserta;
use App\Models\Program;
use App\Models\Schema;
use App\Models\User;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * Halaman detail e-sertifikat: tombol Edit hanya tampil bila edit memang diizinkan
 * (draft, atau super-admin). Admin biasa pada sertifikat terbit akan 403 bila mengkliknya.
 */
function teBuatESertif(string $status): ESertif
{
    $program = Program::unguarded(fn () => Program::firstOrCreate(['link' => 'program-te'], [
        'title' => 'Program TE', 'harga' => 1000000, 'content' => 'isi', 'status' => 'active',
    ]));
    $schema = Schema::unguarded(fn () => Schema::firstOrCreate(['nomor' => 'SKM-TE'], ['jenis' => 'KKNI', 'judul' => 'Skema TE']));
    $peserta = Peserta::unguarded(fn () => Peserta::firstOrCreate(['email' => 'te@example.test'], ['nama' => 'Peserta TE', 'alamat' => 'Jl. Uji 4']));

    $attr = [
        'peserta_id' => $peserta->id, 'program_id' => $program->id, 'schema_id' => $schema->id,
        'status' => $status, 'predikat' => 'KOMPETEN', 'predikat_en' => 'COMPETENT',
    ];
    if ($status === 'published') {
        $attr += ['uuid' => (string) Str::uuid(), 'no_sertifikat' => 'TE/'.Str::random(6), 'tanggal_terbit' => '2026-01-01'];
    }

    return ESertif::unguarded(fn () => ESertif::create($attr));
}

beforeEach(function () {
    foreach (['super-admin', 'admin', 'alumni', 'guest'] as $role) {
        Role::findOrCreate($role);
    }
    $this->superAdmin = User::factory()->create();
    $this->superAdmin->assignRole('super-admin');
    $this->adminBiasa = User::factory()->create();
    $this->adminBiasa->assignRole('admin');
});

test('tombol Edit di detail e-sertifikat terbit disembunyikan untuk admin biasa', function () {
    $terbit = teBuatESertif('published');

    $this->actingAs($this->adminBiasa)
        ->get(route('admin.esertif.show', $terbit->id))
        ->assertOk()
        ->assertDontSee(route('admin.esertif.edit', $terbit->id), false);
});

test('tombol Edit di detail e-sertifikat terbit tetap tampil untuk super-admin', function () {
    $terbit = teBuatESertif('published');

    $this->actingAs($this->superAdmin)
        ->get(route('admin.esertif.show', $terbit->id))
        ->assertOk()
        ->assertSee(route('admin.esertif.edit', $terbit->id), false);
});

test('tombol Edit di detail e-sertifikat draft tetap tampil untuk admin biasa', function () {
    $draft = teBuatESertif('draft');

    $this->actingAs($this->adminBiasa)
        ->get(route('admin.esertif.show', $draft->id))
        ->assertOk()
        ->assertSee(route('admin.esertif.edit', $draft->id), false);
});
