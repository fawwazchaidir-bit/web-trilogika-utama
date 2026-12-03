<?php

use App\Models\ESertif;
use App\Models\Peserta;
use App\Models\Program;
use App\Models\ProgramSchedule;
use App\Models\Schema as SkemaSertifikasi;
use App\Services\SertifikatService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * TUGAS S3 — accessor start_date/end_date Program tidak boleh menembak query
 * sendiri (N+1), dan lazy loading harus gagal keras di luar produksi.
 */
beforeEach(function () {
    Schema::disableForeignKeyConstraints();
});

function buatProgramLazy(string $judul, array $jadwal = []): Program
{
    $program = Program::create([
        'title' => $judul,
        'content' => 'Konten',
        'image' => 'x.jpg',
        'slug' => Str::slug($judul).'-'.Str::random(5),
        'link' => Str::slug($judul).'-'.Str::random(5),
        'status' => 'active',
        'harga' => 1000000,
    ]);

    foreach ($jadwal as [$mulai, $selesai]) {
        ProgramSchedule::create([
            'program_id' => $program->id,
            'start_time' => $mulai,
            'end_time' => $selesai,
            'quota' => 10,
            'status' => 'open',
        ]);
    }

    return $program;
}

test('preventLazyLoading aktif di luar produksi', function () {
    expect(Model::preventsLazyLoading())->toBeTrue();
});

test('start_date dan end_date diambil dari jadwal paling awal bila relasi sudah dimuat', function () {
    $program = buatProgramLazy('Program Jadwal', [
        ['2027-03-10 08:00:00', '2027-03-12 16:00:00'],
        ['2027-01-05 08:00:00', '2027-01-07 16:00:00'],
        ['2027-02-01 08:00:00', '2027-02-03 16:00:00'],
    ]);

    $dimuat = Program::with('schedules')->findOrFail($program->id);

    // Keduanya berasal dari jadwal yang SAMA (yang paling awal)
    expect($dimuat->start_date->format('Y-m-d'))->toBe('2027-01-05')
        ->and($dimuat->end_date->format('Y-m-d'))->toBe('2027-01-07');
});

test('start_date dan end_date null (tanpa query) bila relasi schedules belum dimuat', function () {
    $program = buatProgramLazy('Program Tanpa Eager', [['2027-01-05 08:00:00', '2027-01-07 16:00:00']]);

    $mentah = Program::findOrFail($program->id);

    DB::enableQueryLog();
    $mulai = $mentah->start_date;
    $selesai = $mentah->end_date;
    $jumlahQuery = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($mulai)->toBeNull()
        ->and($selesai)->toBeNull()
        ->and($jumlahQuery)->toBe(0);
});

test('kolom start_date/end_date di tabel programs tetap diprioritaskan bila terisi', function () {
    $program = buatProgramLazy('Program Kolom', [['2027-01-05 08:00:00', '2027-01-07 16:00:00']]);
    DB::table('programs')->where('id', $program->id)->update([
        'start_date' => '2026-12-24 09:00:00',
        'end_date' => '2026-12-25 17:00:00',
    ]);

    $dimuat = Program::with('schedules')->findOrFail($program->id);

    expect((string) $dimuat->getRawOriginal('start_date'))->toContain('2026-12-24')
        ->and((string) $dimuat->end_date)->toContain('2026-12-25');
});

test('halaman katalog dan beranda tidak menambah query saat jumlah program bertambah', function () {
    foreach (range(1, 3) as $i) {
        buatProgramLazy("Program Awal $i", [['2027-01-0'.$i.' 08:00:00', '2027-01-0'.$i.' 16:00:00']]);
    }

    $hitung = function (string $url): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($url)->assertOk();
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $n;
    };

    $katalogSedikit = $hitung('/programs');
    $berandaSedikit = $hitung('/');

    foreach (range(4, 30) as $i) {
        buatProgramLazy("Program Tambahan $i", [['2027-02-01 08:00:00', '2027-02-02 16:00:00']]);
    }

    expect($hitung('/programs'))->toBe($katalogSedikit)
        ->and($hitung('/'))->toBe($berandaSedikit);
});

test('data sertifikat memuat tanggal program dari jadwal tanpa lazy loading', function () {
    $program = buatProgramLazy('Program Sertif', [
        ['2027-03-10 08:00:00', '2027-03-12 16:00:00'],
        ['2027-01-05 08:00:00', '2027-01-07 16:00:00'],
    ]);
    $skema = SkemaSertifikasi::create(['jenis' => 'Klaster', 'nomor' => 'SK-1', 'judul' => 'Skema Uji', 'status' => 'active']);
    // Dua sertifikat agar pelanggaran lazy loading benar-benar terdeteksi (hanya memicu bila >1 model)
    foreach ([1, 2] as $n) {
        $peserta = Peserta::create(['nama' => "Peserta $n", 'nik' => "347100000000000$n", 'alamat' => 'Jl. Uji']);
        $sertif = ESertif::create([
            'peserta_id' => $peserta->id,
            'program_id' => $program->id,
            'schema_id' => $skema->id,
            'no_sertifikat' => "No. 00$n/TE/I/2027",
            'tanggal_terbit' => '2027-01-10',
            'uuid' => (string) Str::uuid(),
            'status' => 'published',
        ]);

        $data = app(SertifikatService::class)->getSertifikatData($sertif->id);
        expect($data)->toBeArray()->not->toBeEmpty()
            // Tanpa eager load 'program.schedules', accessor mengembalikan null
            ->and($data['program']->start_date->format('Y-m-d'))->toBe('2027-01-05')
            ->and($data['program']->end_date->format('Y-m-d'))->toBe('2027-01-07');
    }
});
