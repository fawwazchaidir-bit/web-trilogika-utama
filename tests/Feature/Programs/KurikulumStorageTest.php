<?php

use App\Models\Program;
use App\Models\User;
use Database\Seeders\JsonDataSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * Kolom programs.kurikulum (cast 'array') tersimpan ter-encode dua kali bila
 * diisi string JSON (form admin mengirim string). Nilai mentah di DB harus
 * berupa JSON array sekali-encode, dan pembacaan harus tahan terhadap data
 * produksi lama yang masih ter-encode ganda.
 */
beforeEach(function () {
    Schema::disableForeignKeyConstraints();

    if (Role::where('name', 'admin')->doesntExist()) {
        Role::create(['name' => 'admin']);
    }
    $this->admin = User::factory()->create();
    $this->admin->assignRole('admin');
});

function kurikulumContoh(): array
{
    return [
        ['title' => 'Modul 1 – Pengantar "Dasar"', 'materi' => [['name' => 'Materi A / B', 'jp' => '2']]],
        ['title' => 'Modul 2', 'materi' => []],
    ];
}

function kurikulumMentah(Program|int $program): mixed
{
    $id = $program instanceof Program ? $program->id : $program;

    return DB::table('programs')->where('id', $id)->value('kurikulum');
}

function programKurikulum(mixed $mentah, array $atribut = []): Program
{
    $judul = 'Program '.Str::random(6);
    $program = Program::create(array_merge([
        'title' => $judul,
        'content' => 'Konten',
        'image' => 'x.jpg',
        'slug' => Str::slug($judul),
        'link' => Str::slug($judul),
        'status' => 'active',
        'harga' => 750000,
    ], $atribut));
    DB::table('programs')->where('id', $program->id)->update(['kurikulum' => $mentah]);

    return Program::find($program->id);
}

function bagianKurikulum(string $html): string
{
    preg_match('#<section id="kurikulum">.*?</section>#s', $html, $m);

    return $m[0] ?? '';
}

function dataFormProgram(array $tambahan = []): array
{
    return array_merge([
        'title' => 'Program Kurikulum',
        'harga' => 500000,
        'harga_dp' => 100000,
        'content' => 'Deskripsi',
        'link' => 'program-kurikulum',
        'status' => 'active',
    ], $tambahan);
}

// ---- jalur tulis ----------------------------------------------------------

test('store admin menyimpan kurikulum sebagai JSON array sekali-encode', function () {
    $json = json_encode(kurikulumContoh());

    $this->actingAs($this->admin)
        ->post(route('admin.program.store'), dataFormProgram([
            'image' => UploadedFile::fake()->image('p.jpg'),
            'curriculum' => $json,
        ]))
        ->assertRedirect(route('admin.program.index'));

    $program = Program::where('title', 'Program Kurikulum')->firstOrFail();
    @unlink(public_path('image/program/'.$program->image));

    expect(json_decode(kurikulumMentah($program), true))->toBe(kurikulumContoh())
        ->and($program->kurikulum)->toBe(kurikulumContoh())
        ->and($program->kurikulum_sections)->toBe(kurikulumContoh());
});

test('update admin menyimpan kurikulum sebagai JSON array sekali-encode', function () {
    $program = programKurikulum(null);

    $this->actingAs($this->admin)
        ->put(route('admin.program.update', $program->id), dataFormProgram([
            'curriculum' => json_encode(kurikulumContoh()),
        ]))
        ->assertRedirect(route('admin.program.index'));

    expect(json_decode(kurikulumMentah($program), true))->toBe(kurikulumContoh())
        ->and($program->fresh()->kurikulum)->toBe(kurikulumContoh());
});

test('mass assignment string JSON dan array menghasilkan nilai mentah yang sama', function () {
    $dariString = Program::create([
        'title' => 'A', 'content' => 'x', 'slug' => 'a-kur', 'link' => 'a-kur', 'status' => 'active',
        'kurikulum' => json_encode(kurikulumContoh()),
    ]);
    $dariArray = Program::create([
        'title' => 'B', 'content' => 'x', 'slug' => 'b-kur', 'link' => 'b-kur', 'status' => 'active',
        'kurikulum' => kurikulumContoh(),
    ]);

    expect(kurikulumMentah($dariString))->toBe(kurikulumMentah($dariArray))
        ->and(json_decode(kurikulumMentah($dariString), true))->toBe(kurikulumContoh());
});

test('menyimpan string yang sudah ter-encode ganda tetap menghasilkan satu lapis', function () {
    $program = Program::create([
        'title' => 'C', 'content' => 'x', 'slug' => 'c-kur', 'link' => 'c-kur', 'status' => 'active',
        'kurikulum' => json_encode(json_encode(kurikulumContoh())),
    ]);

    expect(json_decode(kurikulumMentah($program), true))->toBe(kurikulumContoh());
});

test('nilai non-array tetap disimpan seperti sebelumnya (tidak dibuang)', function () {
    $program = Program::create([
        'title' => 'D', 'content' => 'x', 'slug' => 'd-kur', 'link' => 'd-kur', 'status' => 'active',
        'kurikulum' => 'teks bebas',
    ]);

    expect(kurikulumMentah($program))->toBe(json_encode('teks bebas'))
        ->and($program->fresh()->kurikulum)->toBe('teks bebas')
        ->and($program->fresh()->kurikulum_sections)->toBe([]);
});

test('array kosong, null, dan unicode tetap bulat', function () {
    $program = Program::create([
        'title' => 'E', 'content' => 'x', 'slug' => 'e-kur', 'link' => 'e-kur', 'status' => 'active',
        'kurikulum' => [],
    ]);
    expect($program->fresh()->kurikulum)->toBe([]);

    $program->update(['kurikulum' => [['title' => 'Pelatihan Café – “Dasar”']]]);
    expect($program->fresh()->kurikulum)->toBe([['title' => 'Pelatihan Café – “Dasar”']]);

    $program->update(['kurikulum' => null]);
    expect(kurikulumMentah($program))->toBeNull()
        ->and($program->fresh()->kurikulum)->toBeNull();
});

// ---- jalur baca: dua bentuk data ------------------------------------------

test('cast membaca data lama ter-encode ganda dan data baru dengan hasil sama', function (mixed $mentah, mixed $diharapkan) {
    $program = programKurikulum($mentah);

    expect($program->kurikulum)->toBe($diharapkan);
})->with(function () {
    $k = kurikulumContoh();

    return [
        'ter-encode ganda (data lama)' => [json_encode(json_encode($k)), $k],
        'sekali-encode (benar)' => [json_encode($k), $k],
        'null' => [null, null],
        'string kosong' => ['', null],
        'JSON rusak' => ['[{"title":', null],
        'string JSON skalar' => [json_encode('halo'), 'halo'],
        'string non-JSON di dalam string' => [json_encode('bukan json'), 'bukan json'],
        'array kosong' => ['[]', []],
    ];
});

test('halaman publik identik untuk data ter-encode ganda dan data baru', function () {
    $k = kurikulumContoh();
    $lama = programKurikulum(json_encode(json_encode($k)));
    $baru = programKurikulum(json_encode($k));

    $htmlLama = $this->get(route('program.slug', $lama->slug))->assertOk()->getContent();
    $htmlBaru = $this->get(route('program.slug', $baru->slug))->assertOk()->getContent();

    $bagianLama = bagianKurikulum($htmlLama);
    $bagianBaru = bagianKurikulum($htmlBaru);

    expect($bagianLama)->toContain('Materi A / B')
        ->and($bagianLama)->toContain('Modul 2')
        ->and($bagianLama)->toBe($bagianBaru);
});

test('halaman edit admin terbuka untuk data ter-encode ganda dan data baru', function () {
    $k = kurikulumContoh();
    $lama = programKurikulum(json_encode(json_encode($k)));
    $baru = programKurikulum(json_encode($k));

    $this->actingAs($this->admin)->get(route('admin.program.edit', $lama->id))->assertOk();
    $this->actingAs($this->admin)->get(route('admin.program.edit', $baru->id))->assertOk();
});

test('seeder JsonDataSeeder menormalkan kurikulum ter-encode ganda dari backup', function () {
    $k = kurikulumContoh();
    $cleanRow = new ReflectionMethod(JsonDataSeeder::class, 'cleanRowData');
    $seeder = new JsonDataSeeder;

    $ganda = $cleanRow->invoke($seeder, ['kurikulum' => json_encode(json_encode($k))]);
    $benar = $cleanRow->invoke($seeder, ['kurikulum' => json_encode($k)]);
    $kosong = $cleanRow->invoke($seeder, ['kurikulum' => 'null']);

    expect(json_decode($ganda['kurikulum'], true))->toBe($k)
        ->and($benar['kurikulum'])->toBe(json_encode($k))
        ->and($kosong['kurikulum'])->toBeNull();
});

// ---- migrasi data ---------------------------------------------------------

function jalankanMigrasiKurikulum(): void
{
    $berkas = glob(database_path('migrations/*_normalisasi_kurikulum_program_ter_encode_ganda.php'));
    expect($berkas)->toHaveCount(1);

    (require $berkas[0])->up();
}

function sisipProgramMentah(string $slug, mixed $kurikulum, string $updatedAt = '2025-01-02 03:04:05'): int
{
    return DB::table('programs')->insertGetId([
        'title' => $slug, 'content' => 'x', 'slug' => $slug, 'link' => $slug, 'status' => 'active',
        'kurikulum' => $kurikulum, 'created_at' => $updatedAt, 'updated_at' => $updatedAt,
    ]);
}

test('migrasi menormalkan hanya baris ter-encode ganda dan idempoten', function () {
    $k = kurikulumContoh();
    $sekali = json_encode($k);
    $ganda = json_encode(json_encode($k));
    $skalar = json_encode('halo');
    $stringBukanJson = json_encode('bukan json');
    $rusak = '[{"title":';

    $idGanda = sisipProgramMentah('ganda', $ganda);
    $idGandaObj = sisipProgramMentah('ganda-objek', json_encode(json_encode(['a' => ['b' => 1]])));
    $idBenar = sisipProgramMentah('benar', $sekali);
    $idNull = sisipProgramMentah('null', null);
    $idKosong = sisipProgramMentah('kosong', '');
    $idSkalar = sisipProgramMentah('skalar', $skalar);
    $idBukanJson = sisipProgramMentah('bukan-json', $stringBukanJson);
    $idRusak = sisipProgramMentah('rusak', $rusak);

    jalankanMigrasiKurikulum();

    expect(kurikulumMentah($idGanda))->toBe($sekali)
        ->and(kurikulumMentah($idGandaObj))->toBe('{"a":{"b":1}}')
        ->and(kurikulumMentah($idBenar))->toBe($sekali)
        ->and(kurikulumMentah($idNull))->toBeNull()
        ->and(kurikulumMentah($idKosong))->toBe('')
        ->and(kurikulumMentah($idSkalar))->toBe($skalar)
        ->and(kurikulumMentah($idBukanJson))->toBe($stringBukanJson)
        ->and(kurikulumMentah($idRusak))->toBe($rusak);

    // updated_at tidak disentuh, di baris yang ditulis ulang maupun yang tidak
    foreach ([$idGanda, $idGandaObj, $idBenar, $idNull, $idRusak] as $id) {
        expect(DB::table('programs')->where('id', $id)->value('updated_at'))->toBe('2025-01-02 03:04:05');
    }

    // idempoten: menjalankan lagi tidak mengubah apa pun
    $sebelum = DB::table('programs')->orderBy('id')->pluck('kurikulum', 'id')->all();
    jalankanMigrasiKurikulum();
    expect(DB::table('programs')->orderBy('id')->pluck('kurikulum', 'id')->all())->toBe($sebelum);
});

test('migrasi juga menormalkan program soft-delete dan memproses banyak baris per potongan', function () {
    $k = kurikulumContoh();
    $ganda = json_encode(json_encode($k));

    $idTerhapus = sisipProgramMentah('terhapus', $ganda);
    DB::table('programs')->where('id', $idTerhapus)->update(['deleted_at' => '2025-02-02 00:00:00']);

    $ids = [];
    for ($i = 0; $i < 450; $i++) {
        $ids[] = sisipProgramMentah('massal-'.$i, $ganda);
    }

    jalankanMigrasiKurikulum();

    expect(kurikulumMentah($idTerhapus))->toBe(json_encode($k));
    expect(DB::table('programs')->whereIn('id', $ids)->where('kurikulum', json_encode($k))->count())->toBe(450);
});
