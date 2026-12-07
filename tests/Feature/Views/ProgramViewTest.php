<?php

use App\Helpers\MetaPixelHelper;
use App\Models\Category;
use App\Models\Program;
use App\Models\ProgramSchedule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\LazyLoadingViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * TUGAS S2 — logika tampilan detail program pindah dari Blade ke model/helper.
 */
beforeEach(function () {
    // Simpan keadaan semula supaya perubahan di test ini tidak bocor ke test lain.
    $this->lazyLoadingSemula = Model::preventsLazyLoading();
    Schema::disableForeignKeyConstraints();
    Carbon::setTestNow('2026-12-10 09:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
    Model::preventLazyLoading($this->lazyLoadingSemula);
});

function programUji(array $atribut = []): Program
{
    $judul = 'Program '.Str::random(6);

    return Program::create(array_merge([
        'title' => $judul,
        'content' => 'Konten',
        'image' => 'x.jpg',
        'slug' => Str::slug($judul),
        'link' => Str::slug($judul),
        'status' => 'active',
        'harga' => 750000,
    ], $atribut));
}

function jadwalUji(Program $program, string $mulai, string $selesai, string $status = 'open'): ProgramSchedule
{
    return ProgramSchedule::create([
        'program_id' => $program->id,
        'start_time' => $mulai,
        'end_time' => $selesai,
        'quota' => 20,
        'status' => $status,
    ]);
}

// ---- nearest_schedule ------------------------------------------------------

test('nearest_schedule memilih jadwal open yang belum berakhir dengan start_time paling awal', function () {
    $program = programUji();
    jadwalUji($program, '2026-12-01 08:00:00', '2026-12-05 16:00:00'); // sudah berakhir
    $kedua = jadwalUji($program, '2027-02-01 08:00:00', '2027-02-02 16:00:00');
    $pertama = jadwalUji($program, '2027-01-10 08:00:00', '2027-01-11 16:00:00');
    jadwalUji($program, '2026-12-20 08:00:00', '2026-12-21 16:00:00', 'closed'); // bukan open

    $hasil = Program::with('activeSchedules')->find($program->id)->nearest_schedule;

    expect($hasil->id)->toBe($pertama->id)->and($hasil->id)->not->toBe($kedua->id);
});

test('nearest_schedule null bila semua jadwal sudah berakhir atau tidak ada', function () {
    $kosong = programUji();
    $berakhir = programUji();
    jadwalUji($berakhir, '2026-11-01 08:00:00', '2026-11-02 16:00:00');

    expect(Program::with('activeSchedules')->find($kosong->id)->nearest_schedule)->toBeNull()
        ->and(Program::with('activeSchedules')->find($berakhir->id)->nearest_schedule)->toBeNull();
});

test('jadwal yang berakhir hari ini masih dihitung selama belum lewat jam selesai', function () {
    $program = programUji();
    $jadwal = jadwalUji($program, '2026-12-10 08:00:00', '2026-12-10 17:00:00');

    $dimuat = Program::with('activeSchedules')->find($program->id);

    expect($dimuat->nearest_schedule->id)->toBe($jadwal->id)
        ->and($dimuat->isScheduleOpenForRegistration($jadwal->fresh()))->toBeTrue();

    Carbon::setTestNow('2026-12-10 17:00:01');
    expect($dimuat->isScheduleOpenForRegistration($jadwal->fresh()))->toBeFalse();
});

test('pendaftaran jadwal ditutup bila program tidak aktif', function () {
    $program = programUji(['status' => 'inactive']);
    $jadwal = jadwalUji($program, '2027-01-10 08:00:00', '2027-01-11 16:00:00');

    expect($program->isScheduleOpenForRegistration($jadwal))->toBeFalse();
});

// ---- tipe_pelaksanaan_info -------------------------------------------------

test('tipe_pelaksanaan_info memberi ikon dan label per tipe, default online', function (?string $tipe, string $ikon, string $label) {
    $program = new Program(['tipe_pelaksanaan' => $tipe]);

    expect($program->tipe_pelaksanaan_info)->toBe(['icon' => $ikon, 'label' => $label]);
})->with([
    'online' => ['online', 'bi-camera-video', 'Full Online'],
    'offline' => ['offline', 'bi-building', 'Full Offline'],
    'hybrid' => ['hybrid', 'bi-arrows-angle-expand', 'Hybrid (Online & Offline)'],
    'kosong' => [null, 'bi-camera-video', 'Full Online'],
    'tak dikenal' => ['webinar', 'bi-camera-video', 'Full Online'],
]);

// ---- kurikulum (data lama & baru) -----------------------------------------

test('kurikulum_sections membaca semua format simpan', function (mixed $mentah, array $diharapkan) {
    $program = programUji();
    DB::table('programs')->where('id', $program->id)->update(['kurikulum' => $mentah]);

    expect(Program::find($program->id)->kurikulum_sections)->toBe($diharapkan);
})->with(function () {
    $section = [['title' => 'Modul 1', 'materi' => [['name' => 'Materi A', 'jp' => '2']]]];

    return [
        'string JSON ter-encode dua kali (format form admin sekarang)' => [json_encode(json_encode($section)), $section],
        'JSON biasa (data lama)' => [json_encode($section), $section],
        'null' => [null, []],
        'teks rusak' => ['bukan json', []],
        'JSON skalar' => [json_encode(123), []],
        'array kosong' => [json_encode([]), []],
    ];
});

test('kurikulum yang disimpan lewat form admin tetap terbaca sebagai section', function () {
    $section = [['title' => 'Modul Admin', 'materi' => []]];
    $program = programUji(['kurikulum' => json_encode($section)]); // admin mengirim string JSON

    expect(Program::find($program->id)->kurikulum_sections)->toBe($section);
});

// ---- halaman detail -------------------------------------------------------

test('halaman detail menampilkan kurikulum data lama (JSON biasa) tanpa error', function () {
    $program = programUji();
    jadwalUji($program, '2027-01-10 08:00:00', '2027-01-11 16:00:00');
    DB::table('programs')->where('id', $program->id)->update([
        'kurikulum' => json_encode([['title' => 'Modul Lama', 'materi' => [['name' => 'Materi Lama', 'jp' => '3']]]]),
    ]);

    $this->get(route('program.slug', $program->slug))
        ->assertOk()
        ->assertSee('Modul Lama')
        ->assertSee('Materi Lama');
});

test('halaman detail menampilkan tipe pelaksanaan, jadwal terdekat, dan tombol daftar', function () {
    $program = programUji(['tipe_pelaksanaan' => 'hybrid']);
    $dekat = jadwalUji($program, '2027-01-10 08:00:00', '2027-01-11 16:00:00');
    jadwalUji($program, '2026-12-01 08:00:00', '2026-12-02 16:00:00');

    $res = $this->get(route('program.slug', $program->slug))->assertOk();

    $res->assertSee('Hybrid (Online &amp; Offline)', false)
        ->assertSee('schedule_id='.$dekat->id, false)
        ->assertSee('btn-daftar ', false)
        ->assertSee('Pendaftaran Ditutup');
});

test('halaman detail tanpa jadwal aktif menampilkan pesan kosong', function () {
    $program = programUji();

    $this->get(route('program.slug', $program->slug))
        ->assertOk()
        ->assertSee('Belum ada jadwal aktif.')
        ->assertDontSee('schedule_id=', false);
});

test('halaman detail dengan semua jadwal sudah berakhir menampilkan tombol nonaktif', function () {
    $program = programUji();
    jadwalUji($program, '2026-11-01 08:00:00', '2026-11-02 16:00:00');

    $this->get(route('program.slug', $program->slug))
        ->assertOk()
        ->assertSee('Jadwal Belum Tersedia')
        ->assertSee('Pendaftaran Ditutup')
        ->assertDontSee('schedule_id=', false);
});

test('event Meta Pixel ViewContent tetap identik (tanpa kategori content_category = Program)', function () {
    config(['tracking.meta_pixel.enabled' => true, 'tracking.meta_pixel.pixel_id' => '123456789']);
    $program = programUji(['title' => 'Pelatihan "Uji" & Co', 'harga' => 1250000]);

    $json = json_encode([
        'content_name' => 'Pelatihan "Uji" & Co',
        'content_ids' => [(string) $program->id],
        'content_type' => 'product',
        'content_category' => 'Program',
        'value' => 1250000,
        'currency' => 'IDR',
    ], JSON_UNESCAPED_UNICODE | JSON_HEX_QUOT);

    $this->get(route('program.slug', $program->slug))
        ->assertOk()
        ->assertSee("fbq('track', 'ViewContent', ".$json.');', false);
});

// ---- content_category Meta Pixel (Bugfix: relasi Program::category) ----------

function kategoriUji(string $nama, ?Category $induk = null): Category
{
    return Category::create([
        'name' => $nama,
        'slug' => Str::slug($nama).'-'.Str::random(4),
        'parent_id' => $induk?->id,
    ]);
}

/** Ambil payload JSON event ViewContent dari HTML halaman detail. */
function payloadViewContent(string $html): array
{
    preg_match("/fbq\('track', 'ViewContent', (\{.*\})\);/", $html, $m);

    return json_decode($m[1] ?? 'null', true) ?? [];
}

function aktifkanPixelUji(): void
{
    config(['tracking.meta_pixel.enabled' => true, 'tracking.meta_pixel.pixel_id' => '123456789']);
}

test('content_category memakai nama kategori program tanpa induk', function () {
    aktifkanPixelUji();
    $kategori = kategoriUji('Pelatihan K3');
    $program = programUji(['category_id' => $kategori->id]);

    $html = $this->get(route('program.slug', $program->slug))->assertOk()->getContent();

    expect(payloadViewContent($html)['content_category'])->toBe('Pelatihan K3');
});

test('content_category memakai format "Induk > Anak" bila kategori punya induk', function () {
    aktifkanPixelUji();
    $induk = kategoriUji('Keselamatan Kerja');
    $anak = kategoriUji('Ahli K3 Umum', $induk);
    $program = programUji(['category_id' => $anak->id]);

    $html = $this->get(route('program.slug', $program->slug))->assertOk()->getContent();

    expect(payloadViewContent($html)['content_category'])->toBe('Keselamatan Kerja > Ahli K3 Umum');
});

test('content_category program yang langsung di kategori induk hanya nama induk', function () {
    aktifkanPixelUji();
    $induk = kategoriUji('Keselamatan Kerja');
    kategoriUji('Ahli K3 Umum', $induk);
    $program = programUji(['category_id' => $induk->id]);

    $html = $this->get(route('program.slug', $program->slug))->assertOk()->getContent();

    expect(payloadViewContent($html)['content_category'])->toBe('Keselamatan Kerja');
});

test('content_category jatuh ke Program bila program tanpa kategori', function () {
    aktifkanPixelUji();
    $program = programUji(['category_id' => null]);

    $html = $this->get(route('program.slug', $program->slug))->assertOk()->getContent();

    expect(payloadViewContent($html)['content_category'])->toBe('Program');
});

test('content_category jatuh ke Program bila kategori sudah dihapus', function () {
    aktifkanPixelUji();
    $kategori = kategoriUji('Kategori Lama');
    $program = programUji(['category_id' => $kategori->id]);
    $kategori->delete(); // FK dimatikan di beforeEach: category_id menggantung

    $html = $this->get(route('program.slug', $program->slug))->assertOk()->getContent();

    expect(payloadViewContent($html)['content_category'])->toBe('Program');
});

test('content_category memakai nama anak saja bila induk sudah dihapus', function () {
    aktifkanPixelUji();
    $induk = kategoriUji('Induk Lama');
    $anak = kategoriUji('Anak Tersisa', $induk);
    $program = programUji(['category_id' => $anak->id]);
    $induk->delete();

    $html = $this->get(route('program.slug', $program->slug))->assertOk()->getContent();

    expect(payloadViewContent($html)['content_category'])->toBe('Anak Tersisa');
});

/**
 * Catatan: Laravel hanya menyalakan preventsLazyLoading bila satu query memuat
 * LEBIH DARI SATU model (Builder::hydrate). Satu model dari ->first()/find()
 * tidak pernah melempar, jadi uji lazy loading harus memakai koleksi >= 2 program.
 */
test('kontrol: koleksi dua program memang melempar saat category di-lazy-load (uji tidak hampa)', function () {
    $anak = kategoriUji('Anak', kategoriUji('Induk'));
    $a = programUji(['category_id' => $anak->id]);
    $b = programUji(['category_id' => $anak->id]);
    Model::preventLazyLoading(true);

    $programs = Program::whereIn('id', [$a->id, $b->id])->get();

    expect(fn () => $programs->first()->category)->toThrow(LazyLoadingViolationException::class);
});

test('helper programViewContent aman dari lazy loading pada program dari koleksi tanpa eager load', function () {
    $induk = kategoriUji('Induk');
    $anak = kategoriUji('Anak', $induk);
    $a = programUji(['category_id' => $anak->id]);
    $b = programUji(['category_id' => $anak->id]);
    Model::preventLazyLoading(true);

    $programs = Program::whereIn('id', [$a->id, $b->id])->get();

    // Tanpa loadMissing di helper, baris ini melempar LazyLoadingViolationException.
    $data = MetaPixelHelper::programViewContent($programs->first());

    expect($data['content_category'])->toBe('Induk > Anak');
});

test('helper programViewContent tetap memberi fallback Program pada koleksi tanpa kategori saat lazy loading dilarang', function () {
    $a = programUji(['category_id' => null]);
    $b = programUji(['category_id' => null]);
    Model::preventLazyLoading(true);

    $programs = Program::whereIn('id', [$a->id, $b->id])->get();

    expect(MetaPixelHelper::programViewContent($programs->first())['content_category'])->toBe('Program');
});

/** Hitung query ke tabel categories selama request ke halaman detail. */
function queryCategoriesSaatDetail($uji, Program $program): int
{
    $jumlah = 0;
    DB::listen(function ($q) use (&$jumlah) {
        if (preg_match('/from [`"\[]?categories[`"\]]?/i', $q->sql)) {
            $jumlah++;
        }
    });
    $uji->get(route('program.slug', $program->slug))->assertOk();

    return $jumlah;
}

test('detail program memuat kategori dengan query konstan: anak+induk = 2, tanpa induk = 1, tanpa kategori = 0', function () {
    $induk = kategoriUji('Induk');
    $anak = kategoriUji('Anak', $induk);

    $dengan = programUji(['category_id' => $anak->id, 'schema_id' => null]);
    expect(queryCategoriesSaatDetail($this, $dengan))->toBe(2);

    $tanpaInduk = programUji(['category_id' => $induk->id, 'schema_id' => null]);
    expect(queryCategoriesSaatDetail($this, $tanpaInduk))->toBe(1);

    $tanpa = programUji(['category_id' => null, 'schema_id' => null]);
    expect(queryCategoriesSaatDetail($this, $tanpa))->toBe(0);
});

test('nama kategori dengan kutip, tag, dan karakter khusus di-encode aman di script inline', function () {
    aktifkanPixelUji();
    $nama = 'Kelas "Pro" & O\'Reilly </script><script>alert(1)</script> <!-- \\ é';
    $kategori = kategoriUji($nama);
    $program = programUji(['category_id' => $kategori->id]);

    $html = $this->get(route('program.slug', $program->slug))->assertOk()->getContent();

    // Tidak ada penutup script / pembuka script baru yang lolos dari nama kategori.
    expect($html)->not->toContain('</script><script>alert(1)')
        ->and($html)->not->toContain('<script>alert(1)')
        ->and($html)->not->toContain('<!-- \\');
    // Nilai setelah di-parse JSON sama persis dengan nama aslinya.
    expect(payloadViewContent($html)['content_category'])->toBe($nama);
});

test('halaman detail tidak memicu lazy loading', function () {
    $program = programUji(['schema_id' => null]);
    jadwalUji($program, '2027-01-10 08:00:00', '2027-01-11 16:00:00');
    jadwalUji($program, '2027-02-10 08:00:00', '2027-02-11 16:00:00');
    Model::preventLazyLoading(true);

    $this->get(route('program.slug', $program->slug))->assertOk();
});

test('preventLazyLoading dari test sebelumnya tidak bocor ke test berikutnya', function () {
    // preventLazyLoading kini aktif dari AppServiceProvider di luar produksi; test ini memastikan
    // nilai yang diubah test sebelumnya dikembalikan ke nilai bawaan aplikasi.
    expect(Model::preventsLazyLoading())->toBe(! app()->isProduction());
});

test('jumlah query halaman detail tidak bertambah seiring jumlah jadwal', function () {
    $hitung = function (Program $program): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(route('program.slug', $program->slug))->assertOk();
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $n;
    };

    $sedikit = programUji();
    jadwalUji($sedikit, '2027-01-10 08:00:00', '2027-01-11 16:00:00');
    $banyak = programUji();
    foreach (range(1, 12) as $i) {
        jadwalUji($banyak, '2027-01-'.sprintf('%02d', $i).' 08:00:00', '2027-01-'.sprintf('%02d', $i).' 16:00:00');
    }

    expect($hitung($banyak))->toBe($hitung($sedikit));
});

test('view detail program tidak berisi PHP mentah', function () {
    $isi = file_get_contents(resource_path('views/guest/show_program.blade.php'));

    expect($isi)->not->toContain('@php')
        ->and($isi)->not->toMatch('/<\?php/')
        ->and($isi)->not->toMatch('/^\s*use\s+[A-Za-z\\\\]+;/m')
        ->and($isi)->not->toContain('Carbon::');
});
