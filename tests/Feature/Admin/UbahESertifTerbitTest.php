<?php

use App\Models\ESertif;
use App\Models\Peserta;
use App\Models\Program;
use App\Models\Schema;
use App\Models\User;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * E-sertifikat yang sudah terbit (published) hanya boleh diubah super-admin, sama seperti
 * sertifikat kompetensi. Draft tetap boleh diubah admin biasa.
 */
function ueBuatESertif(string $status): ESertif
{
    $program = Program::unguarded(fn () => Program::firstOrCreate(['link' => 'program-ubah'], [
        'title' => 'Program Ubah', 'harga' => 1000000, 'content' => 'isi', 'status' => 'active',
    ]));
    $schema = Schema::unguarded(fn () => Schema::firstOrCreate(['nomor' => 'SKM-U'], ['jenis' => 'KKNI', 'judul' => 'Skema Ubah']));
    $peserta = Peserta::unguarded(fn () => Peserta::firstOrCreate(['email' => 'ubah@example.test'], ['nama' => 'Peserta Ubah', 'alamat' => 'Jl. Uji 2']));

    $attr = [
        'peserta_id' => $peserta->id, 'program_id' => $program->id, 'schema_id' => $schema->id,
        'status' => $status, 'predikat' => 'KOMPETEN', 'predikat_en' => 'COMPETENT',
    ];
    if ($status === 'published') {
        $attr += ['uuid' => (string) Str::uuid(), 'no_sertifikat' => 'UE/'.Str::random(6), 'tanggal_terbit' => '2026-01-01'];
    }

    return ESertif::unguarded(fn () => ESertif::create($attr));
}

function ueDataUbah(ESertif $esertif): array
{
    return [
        'peserta_id' => $esertif->peserta_id, 'program_id' => $esertif->program_id, 'schema_id' => $esertif->schema_id,
        'predikat' => 'BARU', 'predikat_en' => 'NEW',
    ];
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

test('admin biasa membuka form edit e-sertifikat terbit ditolak 403', function () {
    $esertif = ueBuatESertif('published');

    $this->actingAs($this->adminBiasa)
        ->get(route('admin.esertif.edit', $esertif->id))
        ->assertForbidden();
});

test('admin biasa mengubah e-sertifikat terbit ditolak 403 dan data tidak berubah', function () {
    $esertif = ueBuatESertif('published');

    $this->actingAs($this->adminBiasa)
        ->put(route('admin.esertif.update', $esertif->id), ueDataUbah($esertif))
        ->assertForbidden();

    expect($esertif->fresh()->predikat)->toBe('KOMPETEN');
});

test('super-admin boleh membuka dan mengubah e-sertifikat terbit', function () {
    $esertif = ueBuatESertif('published');

    $this->actingAs($this->superAdmin)
        ->get(route('admin.esertif.edit', $esertif->id))
        ->assertOk();

    $this->actingAs($this->superAdmin)
        ->put(route('admin.esertif.update', $esertif->id), ueDataUbah($esertif))
        ->assertRedirect(route('admin.esertif.show', $esertif->id));

    expect($esertif->fresh()->predikat)->toBe('BARU');
});

test('admin biasa tetap boleh mengubah e-sertifikat draft', function () {
    $esertif = ueBuatESertif('draft');

    $this->actingAs($this->adminBiasa)
        ->get(route('admin.esertif.edit', $esertif->id))
        ->assertOk();

    $this->actingAs($this->adminBiasa)
        ->put(route('admin.esertif.update', $esertif->id), ueDataUbah($esertif))
        ->assertRedirect(route('admin.esertif.show', $esertif->id));

    expect($esertif->fresh()->predikat)->toBe('BARU');
});

test('tombol edit e-sertifikat terbit hanya aktif untuk super-admin', function () {
    $terbit = ueBuatESertif('published');
    $render = fn () => view('esertif.partials.actions', ['sertifikat' => $terbit])->render();
    $linkEdit = route('admin.esertif.edit', $terbit->id);

    $this->actingAs($this->adminBiasa);
    expect($render())->not->toContain($linkEdit);

    $this->actingAs($this->superAdmin);
    expect($render())->toContain($linkEdit);
});
