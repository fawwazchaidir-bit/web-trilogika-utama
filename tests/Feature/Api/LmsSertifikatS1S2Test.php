<?php

use App\Models\ESertif;
use App\Models\Peserta;
use App\Models\Program;
use App\Models\Schema;
use App\Services\SertifikatService;
use Illuminate\Support\Facades\Cache;

/**
 * S1 (idempoten per peserta + program) dan S2 (input umum tidak lagi 500) untuk
 * POST /api/lms/certificates.
 */
beforeEach(function () {
    config(['services.lms.incoming_api_key' => 'kunci-lms-uji']);

    // Gambar QR memerlukan ekstensi imagick yang tidak ada di lingkungan tes; yang diuji di sini
    // adalah alur API, jadi pembuatan file QR diganti path tiruan.
    test()->partialMock(SertifikatService::class, fn ($mock) => $mock
        ->shouldReceive('generateQRCode')
        ->andReturnUsing(fn ($uuid) => 'qrcodes/'.$uuid.'.png'));

    // Schema eksplisit supaya tes S1 dan S2 (program, jenis_kelamin) berdiri sendiri; tes schema
    // default (S2) mengirim schema_id null.
    test()->schemaUji = s12Schema();
});

function s12Kirim(array $data = [])
{
    return test()->postJson('/api/lms/certificates', array_merge([
        'nama' => 'Budi LMS',
        'email' => 'budi@example.test',
        'course_title' => 'Kursus Dasar',
        'schema_id' => test()->schemaUji->id,
    ], $data), ['X-API-Key' => 'kunci-lms-uji']);
}

function s12Schema(): Schema
{
    return Schema::unguarded(fn () => Schema::create([
        'jenis' => 'KKNI', 'nomor' => 'SKM-1', 'judul' => 'Skema Uji', 'status' => 'active',
    ]));
}

function s12Program(array $atribut = []): Program
{
    return Program::unguarded(fn () => Program::create(array_merge([
        'title' => 'Kursus Dasar',
        'content' => 'isi',
        'status' => 'active',
        'harga' => 100000,
        'link' => 'kursus-dasar',
        'slug' => 'kursus-dasar',
        'lms_course_id' => 900,
    ], $atribut)));
}

// ---- S1 ----------------------------------------------------------------------------------

test('S1: request LMS yang diulang mengembalikan sertifikat yang sama dan tidak membuat sertifikat ganda', function () {
    $pertama = s12Kirim()->assertStatus(201)->assertJson(['success' => true]);
    $ulang = s12Kirim()->assertStatus(200)->assertJson(['success' => true]);

    expect($ulang->json('data.id'))->toBe($pertama->json('data.id'))
        ->and($ulang->json('data.uuid'))->toBe($pertama->json('data.uuid'))
        ->and($ulang->json('data.no_sertifikat'))->toBe($pertama->json('data.no_sertifikat'))
        ->and($ulang->json('data.validation_url'))->toBe($pertama->json('data.validation_url'))
        ->and($ulang->json('data.status'))->toBe('published');
    expect(ESertif::count())->toBe(1)->and(Peserta::count())->toBe(1)->and(Program::count())->toBe(1);
});

test('S1: retry LMS tidak memakai nomor urut resmi', function () {
    $a = s12Kirim(['email' => 'a@example.test'])->assertStatus(201);
    s12Kirim(['email' => 'a@example.test'])->assertStatus(200);
    s12Kirim(['email' => 'a@example.test'])->assertStatus(200);
    $b = s12Kirim(['email' => 'b@example.test'])->assertStatus(201);

    $nomorA = (int) substr($a->json('data.no_sertifikat'), -5);
    $nomorB = (int) substr($b->json('data.no_sertifikat'), -5);

    expect($nomorB)->toBe($nomorA + 1);
});

test('S1: peserta lain atau program lain tetap mendapat sertifikat sendiri', function () {
    $a1 = s12Kirim(['email' => 'a@example.test', 'course_title' => 'Kursus Satu'])->assertStatus(201);
    $a2 = s12Kirim(['email' => 'a@example.test', 'course_title' => 'Kursus Dua'])->assertStatus(201);
    $b1 = s12Kirim(['email' => 'b@example.test', 'course_title' => 'Kursus Satu'])->assertStatus(201);

    expect(collect([$a1, $a2, $b1])->map->json('data.id')->unique())->toHaveCount(3);
    expect(ESertif::count())->toBe(3);
});

test('S1: draft buatan admin untuk peserta dan program yang sama tidak dipakai atau diubah', function () {
    $peserta = Peserta::create(['nama' => 'Budi LMS', 'email' => 'budi@example.test', 'alamat' => 'Jl. Uji', 'status' => 'active']);
    $program = s12Program();
    $draft = ESertif::create(['peserta_id' => $peserta->id, 'program_id' => $program->id, 'schema_id' => test()->schemaUji->id, 'status' => 'draft']);

    $res = s12Kirim(['course_id' => 900])->assertStatus(201);

    expect($res->json('data.id'))->not->toBe($draft->id);
    expect($draft->fresh()->status)->toBe('draft')->and($draft->fresh()->no_sertifikat)->toBeNull();
});

test('S1: kegagalan saat menerbitkan tidak meninggalkan draft atau peserta setengah jadi dan retry berhasil', function () {
    $gagal = true;
    ESertif::updating(function () use (&$gagal) {
        if ($gagal) {
            throw new RuntimeException('gagal terbit uji');
        }
    });

    s12Kirim()->assertStatus(500)->assertJson(['success' => false]);
    expect(ESertif::count())->toBe(0)->and(Peserta::count())->toBe(0)->and(Program::count())->toBe(0);

    $gagal = false;
    s12Kirim()->assertStatus(201);
    expect(ESertif::count())->toBe(1)->and(ESertif::first()->status)->toBe('published');
});

test('S1: request untuk peserta dan kursus yang sama yang sedang diproses menunggu lalu dijawab 503', function () {
    $kunci = Cache::lock('lms-sertifikat:'.sha1('budi@example.test|kursus dasar'), 30);
    expect($kunci->get())->toBeTrue();

    s12Kirim()->assertStatus(503)->assertJson(['success' => false]);
    expect(ESertif::count())->toBe(0);

    // Setelah request pertama selesai, retry diterima.
    $kunci->release();
    s12Kirim()->assertStatus(201);
});

test('S1: kunci dilepas setelah request selesai sehingga request berikutnya tidak menunggu', function () {
    s12Kirim()->assertStatus(201);

    $kunci = Cache::lock('lms-sertifikat:'.sha1('budi@example.test|kursus dasar'), 30);
    expect($kunci->get())->toBeTrue();
    $kunci->release();
});

// ---- S2 ----------------------------------------------------------------------------------

test('S2: tanpa schema_id memakai schema default yang valid dan sertifikat terbit', function () {
    $res = s12Kirim(['schema_id' => null])->assertStatus(201)->assertJson(['success' => true, 'data' => ['status' => 'published']]);

    $schema = Schema::where('judul', 'LMS Course Completion')->first();
    expect($schema)->not->toBeNull()
        ->and($schema->status)->toBe('active')
        ->and($schema->jenis)->not->toBeEmpty()
        ->and($schema->nomor)->not->toBeEmpty();
    expect(ESertif::find($res->json('data.id'))->schema_id)->toBe($schema->id);
    expect($res->json('data.no_sertifikat'))->not->toBeEmpty();
});

test('S2: schema default dipakai ulang oleh panggilan berikutnya', function () {
    s12Kirim(['email' => 'a@example.test', 'schema_id' => null])->assertStatus(201);
    s12Kirim(['email' => 'b@example.test', 'schema_id' => null])->assertStatus(201);

    expect(Schema::where('judul', 'LMS Course Completion')->count())->toBe(1);
});

test('S2: jenis_kelamin dari LMS dipetakan ke L atau P', function (string $kiriman, string $tersimpan) {
    s12Kirim(['jenis_kelamin' => $kiriman])->assertStatus(201);

    expect(Peserta::first()->jenis_kelamin)->toBe($tersimpan);
})->with([
    'Laki-Laki' => ['Laki-Laki', 'L'],
    'Perempuan' => ['Perempuan', 'P'],
    'L' => ['L', 'L'],
    'P' => ['P', 'P'],
]);

test('S2: jenis_kelamin yang tidak dikenal ditolak 422 dan tidak membuat data', function () {
    s12Kirim(['jenis_kelamin' => 'Lainnya'])->assertStatus(422)->assertJsonValidationErrors('jenis_kelamin');

    expect(Peserta::count())->toBe(0)->and(ESertif::count())->toBe(0);
});

test('S2: course_id mencari program lewat lms_course_id walau admin sudah mengganti judulnya', function () {
    $program = s12Program(['title' => 'Judul Baru Dari Admin', 'link' => 'kursus-dasar', 'slug' => 'kursus-dasar']);

    $res = s12Kirim(['course_title' => 'Kursus Dasar', 'course_id' => 900])->assertStatus(201);

    expect($res->json('data.program.id'))->toBe($program->id)
        ->and($res->json('data.program.title'))->toBe('Judul Baru Dari Admin');
    expect(Program::withTrashed()->count())->toBe(1);
});

test('S2: course_id yang belum punya program membuat program dengan lms_course_id dan link unik', function () {
    // link "kursus-dasar" sudah dipakai program lain: program baru tidak boleh bentrok (dulu 500).
    s12Program(['lms_course_id' => 111]);

    $res = s12Kirim(['course_title' => 'Kursus Dasar', 'course_id' => 222])->assertStatus(201);

    $baru = Program::find($res->json('data.program.id'));
    expect($baru->lms_course_id)->toBe(222)
        ->and($baru->link)->toBe('kursus-dasar-2')
        ->and(Program::count())->toBe(2);
});

test('S2: program baru tidak bentrok slug dengan program terhapus yang judulnya sudah berbeda', function () {
    $terhapus = s12Program(['title' => 'Judul Lain', 'lms_course_id' => null]);
    $terhapus->delete();

    $res = s12Kirim(['course_title' => 'Kursus Dasar'])->assertStatus(201)->assertJson(['success' => true]);

    $baru = Program::find($res->json('data.program.id'));
    expect($baru->id)->not->toBe($terhapus->id)
        ->and($baru->link)->toBe('kursus-dasar-2')
        ->and($baru->slug)->toBe('kursus-dasar-2')
        ->and(Program::withTrashed()->count())->toBe(2)
        ->and(Program::withTrashed()->find($terhapus->id)->trashed())->toBeTrue();
});

test('S2: program yang dihapus admin tidak dibuat ulang: sertifikat ditolak 422 tanpa 500 dan tanpa data baru', function () {
    $program = s12Program();
    $program->delete();

    $dariId = s12Kirim(['course_id' => 900])->assertStatus(422)->assertJson(['success' => false]);
    $dariJudul = s12Kirim()->assertStatus(422)->assertJson(['success' => false]);

    expect($dariId->json('message'))->toContain('dihapus');
    expect(Program::withTrashed()->count())->toBe(1)
        ->and(Program::withTrashed()->find($program->id)->trashed())->toBeTrue()
        ->and(Peserta::count())->toBe(0)
        ->and(ESertif::count())->toBe(0);
});

test('S1: sertifikat yang sudah terbit tetap dikembalikan walau program-nya kemudian dihapus admin', function () {
    $program = s12Program();
    $pertama = s12Kirim(['course_id' => 900])->assertStatus(201);

    $program->delete();
    $ulang = s12Kirim(['course_id' => 900])->assertStatus(200);

    expect($ulang->json('data.id'))->toBe($pertama->json('data.id'));
    expect(ESertif::count())->toBe(1);
});

test('S2: tanpa course_id program lama tetap dicari lewat judul, termasuk yang dibuat webhook', function () {
    $program = s12Program();

    $res = s12Kirim()->assertStatus(201);

    expect($res->json('data.program.id'))->toBe($program->id)->and(Program::count())->toBe(1);
});

test('S2: course_id tidak menyamakan program berjudul sama yang terhubung ke kursus LMS lain', function () {
    $lain = s12Program(['lms_course_id' => 555]);

    $res = s12Kirim(['course_id' => 900])->assertStatus(201);

    expect($res->json('data.program.id'))->not->toBe($lain->id);
    expect(Program::find($res->json('data.program.id'))->lms_course_id)->toBe(900);
});

test('S2: course_id yang bukan angka positif ditolak 422', function (mixed $nilai) {
    s12Kirim(['course_id' => $nilai])->assertStatus(422)->assertJsonValidationErrors('course_id');
})->with(['nol' => [0], 'negatif' => [-3], 'teks' => ['abc'], 'terlalu besar' => [3000000000]]);
