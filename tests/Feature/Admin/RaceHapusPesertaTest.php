<?php

use App\Models\ESertif;
use App\Models\Peserta;
use App\Models\Program;
use App\Models\Schema;
use App\Models\SertifikatKompetensi;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * Race: PesertaController::destroy dulu memeriksa "punya sertifikat terbit" lalu menghapus tanpa
 * transaksi, sehingga sertifikat yang di-publish tepat setelah pemeriksaan ikut terhapus oleh FK cascade.
 * Sekarang pemeriksaan diulang di dalam DB::transaction setelah baris peserta (dan baris sertifikatnya)
 * dikunci. SQLite mengabaikan lockForUpdate, jadi urutan dibuktikan dengan menyisipkan publish
 * tepat saat peserta dimuat ulang di dalam transaksi.
 */
function rhBuatPeserta(string $kode): Peserta
{
    return Peserta::unguarded(fn () => Peserta::create([
        'nama' => 'Peserta '.$kode, 'email' => $kode.'@example.test', 'alamat' => 'Jl. Uji 4',
    ]));
}

function rhBuatDraft(string $model, Peserta $peserta): object
{
    $program = Program::unguarded(fn () => Program::firstOrCreate(['link' => 'program-rh'], [
        'title' => 'Program RH', 'harga' => 1000000, 'content' => 'isi', 'status' => 'active',
    ]));
    $schema = Schema::unguarded(fn () => Schema::firstOrCreate(['nomor' => 'SKM-RH'], ['jenis' => 'KKNI', 'judul' => 'Skema RH']));

    return $model::unguarded(fn () => $model::create([
        'peserta_id' => $peserta->id, 'program_id' => $program->id, 'schema_id' => $schema->id, 'status' => 'draft',
    ]));
}

function rhPublish(string $model, int $id): void
{
    DB::table((new $model)->getTable())->where('id', $id)->update([
        'status' => 'published', 'uuid' => (string) Str::uuid(), 'no_sertifikat' => 'RH/'.Str::random(6),
        'tanggal_terbit' => '2026-01-01', 'predikat' => 'KOMPETEN', 'predikat_en' => 'COMPETENT',
    ]);
}

beforeEach(function () {
    foreach (['super-admin', 'admin', 'alumni', 'guest'] as $role) {
        Role::findOrCreate($role);
    }
    $this->superAdmin = User::factory()->create();
    $this->superAdmin->assignRole('super-admin');
    $this->adminBiasa = User::factory()->create();
    $this->adminBiasa->assignRole('admin');

    $this->saklar = new stdClass;
    $this->saklar->aktif = false;
});

afterEach(function () {
    $this->saklar->aktif = false;
});

dataset('jenis sertifikat race', [
    'e-sertifikat' => [ESertif::class],
    'sertifikat kompetensi' => [SertifikatKompetensi::class],
]);

test('publish yang terjadi saat peserta dimuat di dalam transaksi tetap membatalkan penghapusan oleh admin biasa', function (string $model) {
    $peserta = rhBuatPeserta('race');
    $draft = rhBuatDraft($model, $peserta);

    // Hook hanya aktif di dalam transaksi destroy (level lebih dalam dari transaksi RefreshDatabase milik test).
    $tingkatDasar = DB::transactionLevel();
    $saklar = $this->saklar;
    Peserta::retrieved(function () use ($saklar, $tingkatDasar, $model, $draft) {
        if ($saklar->aktif && DB::transactionLevel() > $tingkatDasar) {
            $saklar->aktif = false;
            rhPublish($model, $draft->id);
        }
    });
    $saklar->aktif = true;

    $this->actingAs($this->adminBiasa)
        ->delete(route('admin.peserta.destroy', $peserta->id))
        ->assertForbidden();

    expect(Peserta::find($peserta->id))->not->toBeNull()
        ->and($model::find($draft->id))->not->toBeNull()
        ->and($model::find($draft->id)->status)->toBe('published');
})->with('jenis sertifikat race');

test('super-admin tetap boleh menghapus peserta walau publish terjadi di dalam transaksi', function (string $model) {
    $peserta = rhBuatPeserta('race-super');
    $draft = rhBuatDraft($model, $peserta);

    $tingkatDasar = DB::transactionLevel();
    $saklar = $this->saklar;
    Peserta::retrieved(function () use ($saklar, $tingkatDasar, $model, $draft) {
        if ($saklar->aktif && DB::transactionLevel() > $tingkatDasar) {
            $saklar->aktif = false;
            rhPublish($model, $draft->id);
        }
    });
    $saklar->aktif = true;

    $this->actingAs($this->superAdmin)
        ->delete(route('admin.peserta.destroy', $peserta->id))
        ->assertRedirect(route('admin.peserta.index'));

    expect(Peserta::find($peserta->id))->toBeNull();
})->with('jenis sertifikat race');

test('admin biasa tetap bisa menghapus peserta tanpa sertifikat terbit (draft saja)', function (string $model) {
    $peserta = rhBuatPeserta('draft-saja');
    rhBuatDraft($model, $peserta);

    $this->actingAs($this->adminBiasa)
        ->delete(route('admin.peserta.destroy', $peserta->id))
        ->assertRedirect(route('admin.peserta.index'));

    expect(Peserta::find($peserta->id))->toBeNull();
})->with('jenis sertifikat race');

test('peserta yang sudah terhapus (permintaan ganda) dijawab 404, bukan error 500', function () {
    $peserta = rhBuatPeserta('ganda');
    $id = $peserta->id;

    $this->actingAs($this->adminBiasa)->delete(route('admin.peserta.destroy', $id))->assertRedirect();
    $this->actingAs($this->adminBiasa)->delete(route('admin.peserta.destroy', $id))->assertNotFound();
});
