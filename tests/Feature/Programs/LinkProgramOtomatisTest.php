<?php

use App\Models\Program;
use App\Models\ProgramSchedule;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

/**
 * T2: kolom programs.link boleh kosong, padahal halaman publik /program/{slug} memanggil
 * route('mendaftar.program', $program->link). Program tanpa link + jadwal terbuka membuat halaman
 * jualan utama error 500. Link kini diisi otomatis dari slug di semua jalur simpan, data lama
 * diisi lewat migrasi, dan view punya guard.
 */
const T2_MIGRASI = 'database/migrations/2026_12_08_120000_isi_link_program_dari_slug.php';

beforeEach(function () {
    Schema::disableForeignKeyConstraints();

    $this->publicDir = sys_get_temp_dir().'/link-program-test-'.bin2hex(random_bytes(6));
    File::makeDirectory($this->publicDir, 0755, true);
    $this->app->usePublicPath($this->publicDir);
    Storage::fake('public');
    config(['services.lms.url' => null, 'services.lms.api_key' => null]);

    foreach (['super-admin', 'admin'] as $nama) {
        Role::findOrCreate($nama);
    }
    $this->admin = User::factory()->create();
    $this->admin->assignRole('admin');
});

afterEach(function () {
    File::deleteDirectory($this->publicDir);
});

function t2Jadwal(Program $program): ProgramSchedule
{
    return ProgramSchedule::create([
        'program_id' => $program->id,
        'start_time' => now()->addDays(3),
        'end_time' => now()->addDays(4),
        'quota' => 10,
        'status' => 'open',
    ]);
}

function t2PayloadForm(array $override = []): array
{
    return array_merge([
        'title' => 'Pelatihan Tanpa Link',
        'harga' => 1500000,
        'harga_dp' => 500000,
        'content' => '<p>Deskripsi</p>',
        'status' => 'active',
        'image' => UploadedFile::fake()->image('sampul.jpg'),
    ], $override);
}

/** Program lama (data produksi): link NULL/kosong langsung di tabel, tanpa melewati event model. */
function t2ProgramLama(array $atribut = []): int
{
    return DB::table('programs')->insertGetId(array_merge([
        'title' => 'Program Lama',
        'slug' => 'program-lama',
        'link' => null,
        'content' => 'isi',
        'status' => 'active',
        'harga' => 1000000,
        'created_at' => now(),
        'updated_at' => now(),
    ], $atribut));
}

test('T2: simpan program lewat form admin tanpa link mengisi link dari slug, halaman publik 200 dan tombol daftar terisi', function () {
    $this->actingAs($this->admin)->post(route('admin.program.store'), t2PayloadForm())
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('admin.program.index'));

    $program = Program::where('title', 'Pelatihan Tanpa Link')->firstOrFail();
    expect($program->slug)->toBe('pelatihan-tanpa-link')
        ->and($program->link)->toBe('pelatihan-tanpa-link');

    $jadwal = t2Jadwal($program);

    $html = $this->get(route('program.slug', $program->slug))->assertOk()->getContent();

    expect($html)
        ->toContain(route('mendaftar.program', 'pelatihan-tanpa-link').'?schedule_id='.$jadwal->id)
        ->and(substr_count($html, '/daftar/pelatihan-tanpa-link?schedule_id='.$jadwal->id))->toBeGreaterThanOrEqual(2);

    // Tautan itu benar-benar membuka form pendaftaran.
    $this->get(route('mendaftar.program', $program->link))->assertOk();
});

test('T2: ubah program dengan link dikosongkan mengisi ulang link dari slug', function () {
    $program = Program::create([
        'title' => 'Program Ubah', 'harga' => 1000000, 'harga_dp' => 250000,
        'content' => '<p>x</p>', 'status' => 'active', 'link' => 'tautan-lama',
    ]);

    $this->actingAs($this->admin)->put(route('admin.program.update', $program->id), [
        'title' => 'Program Ubah', 'harga' => 1000000, 'harga_dp' => 250000,
        'content' => '<p>x</p>', 'status' => 'active', 'link' => '',
    ])->assertSessionHasNoErrors();

    expect($program->fresh()->link)->toBe('program-ubah');
});

test('T2: link yang diisi admin tidak ditimpa slug', function () {
    $program = Program::create([
        'title' => 'Program Link Manual', 'harga' => 1, 'content' => 'x', 'status' => 'active', 'link' => 'tautan-manual',
    ]);

    expect($program->fresh()->link)->toBe('tautan-manual')
        ->and($program->slug)->toBe('program-link-manual');
});

test('T2: link kosong atau berspasi lewat model (seeder, command) tetap diisi dari slug', function () {
    $kosong = Program::create(['title' => 'Program String Kosong', 'harga' => 1, 'content' => 'x', 'status' => 'active', 'link' => '']);
    $spasi = Program::create(['title' => 'Program Spasi', 'harga' => 1, 'content' => 'x', 'status' => 'active', 'link' => '   ']);
    $tanpaKunci = Program::create(['title' => 'Program Tanpa Kunci', 'harga' => 1, 'content' => 'x', 'status' => 'active']);

    expect($kosong->fresh()->link)->toBe('program-string-kosong')
        ->and($spasi->fresh()->link)->toBe('program-spasi')
        ->and($tanpaKunci->fresh()->link)->toBe('program-tanpa-kunci');
});

test('T2: impor seeder (updateOrCreate dengan link kosong) mengisi link dari slug dan tidak bentrok antar program', function () {
    // ProgramSeeder memakai updateOrCreate dengan 'link' => '' bila data impor tidak punya link; dua program
    // berlink '' sebelumnya melanggar unique atau menghasilkan link kosong.
    foreach (['impor-satu', 'impor-dua'] as $slug) {
        Program::updateOrCreate(
            ['slug' => $slug],
            ['title' => ucfirst($slug), 'content' => 'x', 'status' => 'active', 'harga' => 1, 'link' => ''],
        );
    }

    expect(Program::orderBy('id')->pluck('link')->all())->toBe(['impor-satu', 'impor-dua']);
});

test('T2: link dari slug yang sudah dipakai program lain (termasuk yang dihapus) diberi akhiran', function () {
    $buat = fn (string $judul, string $slug, ?string $link = null) => Program::create(array_filter([
        'title' => $judul, 'slug' => $slug, 'link' => $link, 'harga' => 1, 'content' => 'x', 'status' => 'active',
    ], fn ($nilai) => $nilai !== null));

    $buat('Kelas Admin', 'kelas-admin', 'kelas-bentrok');
    $buat('Kelas Dua', 'kelas-dua', 'kelas-bentrok-2');
    $buat('Kelas Lama', 'kelas-lama', 'kelas-terhapus')->delete();

    $a = $buat('Kelas Bentrok', 'kelas-bentrok');
    $b = $buat('Kelas Terhapus', 'kelas-terhapus');

    expect($a->fresh()->link)->toBe('kelas-bentrok-3') // dasar dan -2 sudah dipakai program lain
        ->and($b->fresh()->link)->toBe('kelas-terhapus-2'); // baris yang di-soft-delete tetap menahan nilai unik
});

test('T2: menyimpan ulang program yang sudah punya link tidak mengubah link dan tidak bentrok dengan dirinya sendiri', function () {
    $program = Program::create(['title' => 'Program Stabil', 'harga' => 1, 'content' => 'x', 'status' => 'active']);
    expect($program->link)->toBe('program-stabil');

    $program->update(['harga' => 2]);

    // Dikosongkan lalu disimpan: calon link = slug sendiri, tidak dianggap bentrok dengan baris dirinya.
    $program->update(['link' => null]);

    expect($program->fresh()->link)->toBe('program-stabil');
});

test('T2: program terhapus yang dipulihkan dari data lama tanpa link mendapat link', function () {
    $id = t2ProgramLama(['slug' => 'program-pulih', 'deleted_at' => now()]);

    $program = Program::withTrashed()->findOrFail($id);
    expect($program->link)->toBeNull();

    $program->restore();

    expect($program->fresh()->link)->toBe('program-pulih');
});

test('T2: data lama tanpa link dengan jadwal terbuka tidak lagi membuat halaman program error 500', function () {
    $id = t2ProgramLama(['slug' => 'program-lama', 'link' => null]);
    $program = Program::findOrFail($id);
    t2Jadwal($program);

    expect($program->link)->toBeNull();

    $html = $this->get(route('program.slug', 'program-lama'))->assertOk()->getContent();

    // Tanpa link tidak ada tautan pendaftaran yang bisa dibuat; tombol dikunci, bukan error.
    expect($html)->not->toContain('/daftar/')
        ->and($html)->not->toContain('Daftar Sekarang')
        ->and($html)->not->toContain('Pilih Jadwal Ini')
        ->and($html)->toContain('Jadwal Belum Tersedia')
        ->and($html)->toContain('Pendaftaran Ditutup');
});

test('T2: link berupa string kosong di data lama juga tidak membuat halaman error 500', function () {
    $id = t2ProgramLama(['slug' => 'program-kosong', 'link' => '']);
    t2Jadwal(Program::findOrFail($id));

    // route() dengan parameter '' menghasilkan "/daftar" (404 di form), bukan error; tombolnya tetap harus dikunci.
    $this->get(route('program.slug', 'program-kosong'))->assertOk()
        ->assertDontSee('Daftar Sekarang')
        ->assertDontSee('Pilih Jadwal Ini')
        ->assertSee('Jadwal Belum Tersedia');
});

// ---- migrasi data ---------------------------------------------------------------------------------

function t2JalankanMigrasi(): void
{
    expect(file_exists(base_path(T2_MIGRASI)))->toBeTrue();
    (require base_path(T2_MIGRASI))->up();
}

test('T2: migrasi mengisi link kosong dari slug, melewati yang sudah terisi, dan idempoten', function () {
    $nul = t2ProgramLama(['slug' => 'program-nul', 'link' => null]);
    $kosong = t2ProgramLama(['slug' => 'program-kosong-m', 'link' => '']);
    $spasi = t2ProgramLama(['slug' => 'program-spasi-m', 'link' => '  ']);
    $terisi = t2ProgramLama(['slug' => 'program-terisi', 'link' => 'link-asli']);

    t2JalankanMigrasi();

    $link = fn (int $id) => DB::table('programs')->where('id', $id)->value('link');
    expect($link($nul))->toBe('program-nul')
        ->and($link($kosong))->toBe('program-kosong-m')
        ->and($link($spasi))->toBe('program-spasi-m')
        ->and($link($terisi))->toBe('link-asli');

    t2JalankanMigrasi(); // dijalankan ulang: tidak ada yang berubah dan tidak error

    expect($link($nul))->toBe('program-nul')
        ->and($link($terisi))->toBe('link-asli');
});

test('T2: migrasi tidak melanggar unique saat slug sudah dipakai sebagai link program lain', function () {
    // Program A sudah memakai link "kelas-x"; program B berslug "kelas-x" tetapi link-nya kosong.
    t2ProgramLama(['title' => 'Kelas A', 'slug' => 'kelas-a', 'link' => 'kelas-x']);
    $b = t2ProgramLama(['title' => 'Kelas B', 'slug' => 'kelas-x', 'link' => null]);
    // Dua program berslug mirip yang sama-sama kosong: nilai unik dibagikan berurutan.
    $c = t2ProgramLama(['title' => 'Kelas C', 'slug' => 'kelas-x-3', 'link' => null]);
    // Program terhapus yang menahan link "kelas-y": tetap menahan nilai unik.
    t2ProgramLama(['title' => 'Kelas Y Lama', 'slug' => 'kelas-y-lama', 'link' => 'kelas-y', 'deleted_at' => now()]);
    $d = t2ProgramLama(['title' => 'Kelas D', 'slug' => 'kelas-y', 'link' => null]);

    t2JalankanMigrasi();

    $link = fn (int $id) => DB::table('programs')->where('id', $id)->value('link');
    expect($link($b))->toBe('kelas-x-2')
        ->and($link($c))->toBe('kelas-x-3')
        ->and($link($d))->toBe('kelas-y-2');

    expect(DB::table('programs')->whereNotNull('link')->count())->toBe(DB::table('programs')->distinct()->count('link'));
});

test('T2: migrasi memberi program aktif link tanpa akhiran lebih dulu daripada program terhapus', function () {
    // Program terhapus dibuat lebih dulu (id lebih kecil) dan calon link-nya sama ("kelas-z" dari judul).
    $dihapus = t2ProgramLama(['title' => 'Kelas Z', 'slug' => null, 'link' => null, 'deleted_at' => now()]);
    $aktif = t2ProgramLama(['title' => 'Kelas Z Aktif', 'slug' => 'kelas-z', 'link' => '']);

    t2JalankanMigrasi();

    $link = fn (int $id) => DB::table('programs')->where('id', $id)->value('link');
    expect($link($aktif))->toBe('kelas-z')
        ->and($link($dihapus))->toBe('kelas-z-2');
});

test('T2: migrasi memakai judul bila slug kosong dan id bila judul pun tidak bisa dijadikan slug', function () {
    $tanpaSlug = t2ProgramLama(['title' => 'Judul Tanpa Slug', 'slug' => null, 'link' => null]);
    $tanpaApaPun = t2ProgramLama(['title' => '!!!', 'slug' => '', 'link' => null]);

    t2JalankanMigrasi();

    $link = fn (int $id) => DB::table('programs')->where('id', $id)->value('link');
    expect($link($tanpaSlug))->toBe('judul-tanpa-slug')
        ->and($link($tanpaApaPun))->toBe('program-'.$tanpaApaPun);
});
