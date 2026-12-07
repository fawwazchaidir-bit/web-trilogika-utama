<?php

use App\Models\ESertif;
use App\Models\Peserta;
use App\Models\Program;
use App\Models\Schema;
use App\Models\SertifikatKompetensi;
use App\Models\User;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * Celah cascade: sertifikat terbit hanya boleh dihapus super-admin, tetapi FK peserta_id memakai
 * onDelete('cascade'), jadi admin biasa bisa menghapus peserta dan ikut melenyapkan sertifikat terbit.
 * Peserta yang punya sertifikat terbit (e-sertifikat atau kompetensi) hanya boleh dihapus super-admin.
 */
function hpBuatPeserta(string $kode): Peserta
{
    return Peserta::unguarded(fn () => Peserta::create([
        'nama' => 'Peserta '.$kode, 'email' => $kode.'@example.test', 'alamat' => 'Jl. Uji 3',
    ]));
}

function hpBuatSertifikat(string $model, Peserta $peserta, string $status): object
{
    $program = Program::unguarded(fn () => Program::firstOrCreate(['link' => 'program-hp'], [
        'title' => 'Program HP', 'harga' => 1000000, 'content' => 'isi', 'status' => 'active',
    ]));
    $schema = Schema::unguarded(fn () => Schema::firstOrCreate(['nomor' => 'SKM-HP'], ['jenis' => 'KKNI', 'judul' => 'Skema HP']));

    $attr = ['peserta_id' => $peserta->id, 'program_id' => $program->id, 'schema_id' => $schema->id, 'status' => $status];
    if ($status === 'published') {
        $attr += [
            'uuid' => (string) Str::uuid(), 'no_sertifikat' => 'HP/'.Str::random(6), 'tanggal_terbit' => '2026-01-01',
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

dataset('jenis sertifikat peserta', [
    'e-sertifikat' => [ESertif::class],
    'sertifikat kompetensi' => [SertifikatKompetensi::class],
]);

test('admin biasa menghapus peserta bersertifikat terbit ditolak 403 dan semua data tetap ada', function (string $model) {
    $peserta = hpBuatPeserta('terbit');
    $terbit = hpBuatSertifikat($model, $peserta, 'published');
    // Sertifikat draft milik peserta yang sama pun tidak boleh ikut hilang (tidak ada penghapusan parsial).
    $draft = hpBuatSertifikat($model, $peserta, 'draft');

    $this->actingAs($this->adminBiasa)
        ->delete(route('admin.peserta.destroy', $peserta->id))
        ->assertForbidden();

    expect(Peserta::find($peserta->id))->not->toBeNull()
        ->and($model::find($terbit->id))->not->toBeNull()
        ->and($model::find($draft->id))->not->toBeNull();
})->with('jenis sertifikat peserta');

test('penolakan lewat ajax juga 403 dengan pesan umum berbahasa Indonesia', function () {
    $peserta = hpBuatPeserta('ajax');
    hpBuatSertifikat(ESertif::class, $peserta, 'published');

    $this->actingAs($this->adminBiasa)
        ->deleteJson(route('admin.peserta.destroy', $peserta->id))
        ->assertForbidden()
        ->assertJsonPath('message', fn ($pesan) => str_contains($pesan, 'super-admin') && ! str_contains($pesan, 'SQLSTATE'));

    expect(Peserta::find($peserta->id))->not->toBeNull();
});

test('peserta dengan e-sertifikat terbit dan sertifikat kompetensi terbit sama-sama dilindungi dari admin biasa', function () {
    $peserta = hpBuatPeserta('dua');
    $esertif = hpBuatSertifikat(ESertif::class, $peserta, 'published');
    $kompetensi = hpBuatSertifikat(SertifikatKompetensi::class, $peserta, 'published');

    $this->actingAs($this->adminBiasa)
        ->delete(route('admin.peserta.destroy', $peserta->id))
        ->assertForbidden();

    expect(ESertif::find($esertif->id))->not->toBeNull()
        ->and(SertifikatKompetensi::find($kompetensi->id))->not->toBeNull();
});

test('super-admin boleh menghapus peserta bersertifikat terbit', function (string $model) {
    $peserta = hpBuatPeserta('super');
    $terbit = hpBuatSertifikat($model, $peserta, 'published');

    $this->actingAs($this->superAdmin)
        ->delete(route('admin.peserta.destroy', $peserta->id))
        ->assertRedirect(route('admin.peserta.index'));

    expect(Peserta::find($peserta->id))->toBeNull()
        ->and($model::find($terbit->id))->toBeNull();
})->with('jenis sertifikat peserta');

test('admin biasa tetap boleh menghapus peserta tanpa sertifikat', function () {
    $peserta = hpBuatPeserta('kosong');

    $this->actingAs($this->adminBiasa)
        ->delete(route('admin.peserta.destroy', $peserta->id))
        ->assertRedirect(route('admin.peserta.index'));

    expect(Peserta::find($peserta->id))->toBeNull();
});

test('admin biasa tetap boleh menghapus peserta yang hanya punya sertifikat draft', function (string $model) {
    $peserta = hpBuatPeserta('draft');
    $draft = hpBuatSertifikat($model, $peserta, 'draft');

    $this->actingAs($this->adminBiasa)
        ->delete(route('admin.peserta.destroy', $peserta->id))
        ->assertRedirect(route('admin.peserta.index'));

    expect(Peserta::find($peserta->id))->toBeNull()
        ->and($model::find($draft->id))->toBeNull();
})->with('jenis sertifikat peserta');

test('sertifikat terbit milik peserta lain tidak menghalangi admin menghapus peserta tanpa sertifikat', function () {
    $lain = hpBuatPeserta('lain');
    hpBuatSertifikat(ESertif::class, $lain, 'published');
    $peserta = hpBuatPeserta('bersih');

    $this->actingAs($this->adminBiasa)
        ->delete(route('admin.peserta.destroy', $peserta->id))
        ->assertRedirect(route('admin.peserta.index'));

    expect(Peserta::find($peserta->id))->toBeNull()
        ->and(Peserta::find($lain->id))->not->toBeNull();
});

test('tombol hapus peserta bersertifikat terbit disembunyikan untuk admin biasa, tampil untuk super-admin dan peserta lain', function () {
    $dilindungi = hpBuatPeserta('btn-terbit');
    hpBuatSertifikat(SertifikatKompetensi::class, $dilindungi, 'published');
    $draftSaja = hpBuatPeserta('btn-draft');
    hpBuatSertifikat(ESertif::class, $draftSaja, 'draft');

    $ambilAksi = function (User $user) {
        $json = $this->actingAs($user)
            ->getJson(route('admin.peserta.index'), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->json('data');

        return collect($json)->mapWithKeys(fn ($baris) => [$baris['id'] => $baris['action']]);
    };

    $admin = $ambilAksi($this->adminBiasa);
    expect($admin[$dilindungi->id])->not->toContain('deletePeserta(')
        ->and($admin[$draftSaja->id])->toContain('deletePeserta('.$draftSaja->id.')');

    $super = $ambilAksi($this->superAdmin);
    expect($super[$dilindungi->id])->toContain('deletePeserta('.$dilindungi->id.')');
});

test('nama peserta bermuatan atribut HTML di-escape pada tombol aksi DataTable (bukan stored XSS)', function () {
    $payload = 'a" onmouseover="alert(1)';
    $peserta = Peserta::unguarded(fn () => Peserta::create([
        'nama' => $payload, 'email' => 'xss-nama@example.test', 'alamat' => 'Jl. Uji 4',
    ]));

    $aksi = $this->actingAs($this->adminBiasa)
        ->getJson(route('admin.peserta.index'), ['X-Requested-With' => 'XMLHttpRequest'])
        ->assertOk()
        ->json('data');
    $html = collect($aksi)->firstWhere('id', $peserta->id)['action'];

    expect($html)->not->toContain('onmouseover="alert(1)"')
        ->and($html)->toContain('data-nama="'.e($payload).'"');
    // Tanda kutip tidak boleh lolos menutup atribut (tidak ada atribut onmouseover hasil injeksi).
    expect($html)->not->toContain('data-nama="a"')
        ->and(substr_count($html, 'data-nama="'.e($payload).'"'))->toBe(2);
});

/**
 * Penelusuran celah serupa pada Program dan Schema: keduanya SoftDeletes dan tidak ada forceDelete
 * di kode aplikasi, jadi UPDATE deleted_at tidak memicu FK cascade. Test ini membuktikan sertifikat
 * terbit tidak ikut terhapus (bukan perbaikan, hanya bukti keadaan saat ini).
 */
test('menghapus program atau skema (soft delete) tidak ikut menghapus sertifikat terbit', function () {
    $peserta = hpBuatPeserta('soft');
    $esertif = hpBuatSertifikat(ESertif::class, $peserta, 'published');
    $kompetensi = hpBuatSertifikat(SertifikatKompetensi::class, $peserta, 'published');

    $esertif->program()->first()->delete();
    $esertif->schema()->first()->delete();

    expect(ESertif::find($esertif->id))->not->toBeNull()
        ->and(SertifikatKompetensi::find($kompetensi->id))->not->toBeNull();
});
