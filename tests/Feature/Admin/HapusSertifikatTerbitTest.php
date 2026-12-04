<?php

use App\Models\ESertif;
use App\Models\Peserta;
use App\Models\Program;
use App\Models\Schema;
use App\Models\SertifikatKompetensi;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * Sertifikat yang sudah terbit (published) hanya boleh dihapus super-admin, baik e-sertifikat
 * maupun sertifikat kompetensi. Draft tetap boleh dihapus admin biasa.
 */
function hsBuatSertifikat(string $model, string $status): object
{
    $program = Program::unguarded(fn () => Program::firstOrCreate(['link' => 'program-hapus'], [
        'title' => 'Program Hapus', 'harga' => 1000000, 'content' => 'isi', 'status' => 'active',
    ]));
    $schema = Schema::unguarded(fn () => Schema::firstOrCreate(['nomor' => 'SKM-H'], ['jenis' => 'KKNI', 'judul' => 'Skema Hapus']));
    $peserta = Peserta::unguarded(fn () => Peserta::firstOrCreate(['email' => 'hapus@example.test'], ['nama' => 'Peserta Hapus', 'alamat' => 'Jl. Uji 1']));

    $attr = ['peserta_id' => $peserta->id, 'program_id' => $program->id, 'schema_id' => $schema->id, 'status' => $status];
    if ($status === 'published') {
        $attr += [
            'uuid' => (string) Str::uuid(), 'no_sertifikat' => 'HS/'.Str::random(6), 'tanggal_terbit' => '2026-01-01',
            'predikat' => 'KOMPETEN', 'predikat_en' => 'COMPETENT',
        ];
    }

    return $model::unguarded(fn () => $model::create($attr));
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

dataset('jenis sertifikat', [
    'e-sertifikat' => [ESertif::class, 'admin.esertif.destroy', 'admin.esertif.index'],
    'sertifikat kompetensi' => [SertifikatKompetensi::class, 'admin.sertifikat-kompetensi.destroy', 'admin.sertifikat-kompetensi.index'],
]);

test('admin biasa menghapus sertifikat terbit ditolak 403 dan data tetap ada', function (string $model, string $routeHapus) {
    $sertifikat = hsBuatSertifikat($model, 'published');

    $this->actingAs($this->adminBiasa)
        ->delete(route($routeHapus, $sertifikat->id))
        ->assertForbidden();

    expect($model::find($sertifikat->id))->not->toBeNull();
})->with('jenis sertifikat');

test('super-admin boleh menghapus sertifikat terbit', function (string $model, string $routeHapus, string $routeIndex) {
    $sertifikat = hsBuatSertifikat($model, 'published');

    $this->actingAs($this->superAdmin)
        ->delete(route($routeHapus, $sertifikat->id))
        ->assertRedirect(route($routeIndex));

    expect($model::find($sertifikat->id))->toBeNull();
})->with('jenis sertifikat');

test('admin biasa tetap boleh menghapus sertifikat draft', function (string $model, string $routeHapus, string $routeIndex) {
    $sertifikat = hsBuatSertifikat($model, 'draft');

    $this->actingAs($this->adminBiasa)
        ->delete(route($routeHapus, $sertifikat->id))
        ->assertRedirect(route($routeIndex));

    expect($model::find($sertifikat->id))->toBeNull();
})->with('jenis sertifikat');

test('tombol hapus sertifikat terbit disembunyikan untuk admin biasa, tampil untuk super-admin dan untuk draft', function (string $model) {
    $terbit = hsBuatSertifikat($model, 'published');
    $draft = hsBuatSertifikat($model, 'draft');
    $partial = $model === ESertif::class ? 'esertif.partials.actions' : 'sertifikat-kompetensi.partials.actions';

    // URL hapus sama dengan URL detail (DELETE vs GET), jadi tombol dikenali dari ikon tong sampah.
    $render = fn ($sertifikat) => view($partial, ['sertifikat' => $sertifikat])->render();

    $this->actingAs($this->adminBiasa);
    expect($render($terbit))->not->toContain('bi-trash')
        ->and($render($draft))->toContain('bi-trash');

    $this->actingAs($this->superAdmin);
    expect($render($terbit))->toContain('bi-trash');
})->with('jenis sertifikat');

test('kegagalan saat menghapus tidak membocorkan pesan internal', function (string $model, string $routeHapus) {
    $sertifikat = hsBuatSertifikat($model, 'draft');
    $model::deleting(function () {
        throw new RuntimeException('SQLSTATE[HY000]: rahasia-internal');
    });

    $this->actingAs($this->adminBiasa)
        ->delete(route($routeHapus, $sertifikat->id))
        ->assertSessionMissing('success')
        ->assertSessionHas('error', fn ($pesan) => ! str_contains($pesan, 'rahasia-internal'));
})->with('jenis sertifikat');

test('form edit sertifikat kompetensi tidak lagi punya kolom Tanggal Terbit yang tidak disimpan', function () {
    $sertifikat = hsBuatSertifikat(SertifikatKompetensi::class, 'draft');

    $this->actingAs($this->adminBiasa)
        ->get(route('admin.sertifikat-kompetensi.edit', $sertifikat->id))
        ->assertOk()
        ->assertDontSee('name="tanggal_terbit"', false)
        ->assertDontSee('Tanggal Terbit');
});

test('route data-sertifikasi.data yang tidak dipakai sudah dihapus', function () {
    expect(Route::has('admin.data-sertifikasi.data'))->toBeFalse();
});
