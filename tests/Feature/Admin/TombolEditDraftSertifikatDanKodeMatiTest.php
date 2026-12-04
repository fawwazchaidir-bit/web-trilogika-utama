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
 * BL-7: tombol Edit pada daftar e-sertifikat dan sertifikat kompetensi aktif untuk DRAFT
 * (admin dan super-admin, sesuai server); sertifikat terbit tetap khusus super-admin.
 * Kode mati yang tidak punya route/pemanggil sudah dihapus.
 */
function bl7Bahan(): array
{
    $program = Program::unguarded(fn () => Program::firstOrCreate(['link' => 'program-bl7'], [
        'title' => 'Program BL7', 'harga' => 1000000, 'content' => 'isi', 'status' => 'active',
    ]));
    $schema = Schema::unguarded(fn () => Schema::firstOrCreate(['nomor' => 'SKM-BL7'], ['jenis' => 'KKNI', 'judul' => 'Skema BL7']));
    $peserta = Peserta::unguarded(fn () => Peserta::firstOrCreate(['email' => 'bl7@example.test'], ['nama' => 'Peserta BL7', 'alamat' => 'Jl. Uji 7']));

    return [$peserta, $program, $schema];
}

function bl7Sertifikat(string $kelas, string $status): ESertif|SertifikatKompetensi
{
    [$peserta, $program, $schema] = bl7Bahan();
    $attr = [
        'peserta_id' => $peserta->id, 'program_id' => $program->id, 'schema_id' => $schema->id, 'status' => $status,
    ];
    if ($kelas === ESertif::class) {
        $attr += ['predikat' => 'KOMPETEN', 'predikat_en' => 'COMPETENT'];
    }
    if ($status === 'published') {
        $attr += ['uuid' => (string) Str::uuid(), 'no_sertifikat' => 'BL7/'.Str::random(6), 'tanggal_terbit' => '2026-01-01'];
    }

    return $kelas::unguarded(fn () => $kelas::create($attr));
}

function bl7Aksi(string $kelas, ESertif|SertifikatKompetensi $sertifikat, string $peran): string
{
    $user = User::factory()->create();
    $user->assignRole($peran);
    test()->actingAs($user);

    $view = $kelas === ESertif::class ? 'esertif.partials.actions' : 'sertifikat-kompetensi.partials.actions';

    return view($view, ['sertifikat' => $sertifikat])->render();
}

function bl7UrlEdit(string $kelas, int $id): string
{
    return route($kelas === ESertif::class ? 'admin.esertif.edit' : 'admin.sertifikat-kompetensi.edit', $id);
}

beforeEach(function () {
    foreach (['super-admin', 'admin', 'alumni', 'guest'] as $role) {
        Role::findOrCreate($role);
    }
});

dataset('jenis sertifikat', [
    'e-sertifikat' => [ESertif::class],
    'sertifikat kompetensi' => [SertifikatKompetensi::class],
]);

it('menampilkan tombol edit aktif untuk draft bagi admin', function (string $kelas) {
    $draft = bl7Sertifikat($kelas, 'draft');

    $html = bl7Aksi($kelas, $draft, 'admin');

    expect($html)->toContain(bl7UrlEdit($kelas, $draft->id))
        ->not->toContain('masih draft, tidak bisa diedit');
})->with('jenis sertifikat');

it('menampilkan tombol edit aktif untuk draft bagi super-admin', function (string $kelas) {
    $draft = bl7Sertifikat($kelas, 'draft');

    expect(bl7Aksi($kelas, $draft, 'super-admin'))->toContain(bl7UrlEdit($kelas, $draft->id));
})->with('jenis sertifikat');

it('menonaktifkan edit sertifikat terbit untuk admin biasa', function (string $kelas) {
    $terbit = bl7Sertifikat($kelas, 'published');

    $html = bl7Aksi($kelas, $terbit, 'admin');

    expect($html)->not->toContain(bl7UrlEdit($kelas, $terbit->id))
        ->toContain('hanya dapat diubah');
})->with('jenis sertifikat');

it('mengaktifkan edit sertifikat terbit untuk super-admin', function (string $kelas) {
    $terbit = bl7Sertifikat($kelas, 'published');

    expect(bl7Aksi($kelas, $terbit, 'super-admin'))->toContain(bl7UrlEdit($kelas, $terbit->id));
})->with('jenis sertifikat');

it('mengizinkan admin membuka halaman edit draft dan menolak yang terbit', function (string $kelas) {
    $draft = bl7Sertifikat($kelas, 'draft');
    $terbit = bl7Sertifikat($kelas, 'published');
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $this->actingAs($admin)->get(bl7UrlEdit($kelas, $draft->id))->assertOk();
    $this->actingAs($admin)->get(bl7UrlEdit($kelas, $terbit->id))->assertForbidden();
})->with('jenis sertifikat');

// ---- kode mati ------------------------------------------------------------------------------------

it('tidak lagi menyimpan kode mati sertifikat dan peserta', function () {
    expect(file_exists(app_path('Http/Controllers/CertificateController.php')))->toBeFalse()
        ->and(method_exists(\App\Http\Controllers\DataSertifikasiController::class, 'getDataSertifikasis'))->toBeFalse()
        ->and(file_exists(resource_path('views/peserta/_action.blade.php')))->toBeFalse()
        ->and(file_exists(resource_path('views/certificates/sertif-dummy.blade.php')))->toBeFalse();
});

// ---- form edit draft harus bisa disimpan (temuan review BL-7) -----------------------------------------

it('form edit draft memuat semua field yang diwajibkan server dan tidak memaksa tanggal terbit', function (string $kelas) {
    $draft = bl7Sertifikat($kelas, 'draft');
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $html = $this->actingAs($admin)->get(bl7UrlEdit($kelas, $draft->id))->assertOk()->getContent();

    foreach (['peserta_id', 'program_id', 'schema_id', 'predikat', 'predikat_en'] as $field) {
        expect($html)->toContain('name="'.$field.'"');
    }
    expect($html)->not->toContain('name="tanggal_terbit"');
})->with('jenis sertifikat');

it('admin menyimpan edit draft dengan field persis seperti form', function (string $kelas) {
    $draft = bl7Sertifikat($kelas, 'draft');
    $admin = User::factory()->create();
    $admin->assignRole('admin');
    $rute = $kelas === ESertif::class ? 'admin.esertif.update' : 'admin.sertifikat-kompetensi.update';

    $this->actingAs($admin)->put(route($rute, $draft->id), [
        'peserta_id' => $draft->peserta_id, 'program_id' => $draft->program_id, 'schema_id' => $draft->schema_id,
        'predikat' => 'KOMPETEN', 'predikat_en' => 'COMPETENT',
    ])->assertSessionHasNoErrors();

    expect($draft->fresh()->predikat)->toBe('KOMPETEN');
})->with('jenis sertifikat');

// ---- predikat di luar daftar pilihan (mis. "LULUS / PASSED" dari LMS) -------------------------------------

it('menampilkan predikat sertifikat LMS di luar daftar sebagai pilihan yang sudah terpilih', function (string $kelas) {
    $terbit = bl7Sertifikat($kelas, 'published');
    $terbit->forceFill(['predikat' => 'LULUS', 'predikat_en' => 'PASSED'])->save();
    $super = User::factory()->create();
    $super->assignRole('super-admin');

    $html = $this->actingAs($super)->get(bl7UrlEdit($kelas, $terbit->id))->assertOk()->getContent();

    expect($html)->toMatch('/<option value="LULUS"[^>]*data-en="PASSED"[^>]*selected[^>]*>\s*LULUS\s*<\/option>/')
        ->and(substr_count($html, 'value="LULUS"'))->toBe(1)
        ->and($html)->toContain('value="PASSED"');
})->with('jenis sertifikat');

it('super-admin menyimpan edit ejaan sertifikat LMS tanpa mengganti predikat', function (string $kelas) {
    $terbit = bl7Sertifikat($kelas, 'published');
    $terbit->forceFill(['predikat' => 'LULUS', 'predikat_en' => 'PASSED'])->save();
    $super = User::factory()->create();
    $super->assignRole('super-admin');
    $rute = $kelas === ESertif::class ? 'admin.esertif.update' : 'admin.sertifikat-kompetensi.update';

    $this->actingAs($super)->put(route($rute, $terbit->id), [
        'peserta_id' => $terbit->peserta_id, 'program_id' => $terbit->program_id, 'schema_id' => $terbit->schema_id,
        'predikat' => 'LULUS', 'predikat_en' => 'PASSED',
    ])->assertSessionHasNoErrors();

    expect($terbit->fresh()->predikat)->toBe('LULUS');
})->with('jenis sertifikat');

it('tidak menambah pilihan ganda bila predikat sudah ada di daftar', function (string $kelas) {
    $draft = bl7Sertifikat($kelas, 'draft');
    $draft->forceFill(['predikat' => 'KOMPETEN', 'predikat_en' => 'COMPETENT'])->save();
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $html = $this->actingAs($admin)->get(bl7UrlEdit($kelas, $draft->id))->assertOk()->getContent();

    expect(substr_count($html, '<option value="KOMPETEN"'))->toBe(1);
})->with('jenis sertifikat');
