<?php

use App\Models\Category;
use App\Models\Program;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * R16 (CatalogController): urutan harga/tanggal tanpa tiebreaker id membuat urutan antar-halaman
 * tidak pasti bila banyak program berharga/bertanggal/berjudul sama, sehingga program bisa dobel
 * atau hilang saat pindah halaman.
 */
beforeEach(function () {
    Schema::disableForeignKeyConstraints();
    Carbon::setTestNow('2026-12-10 09:00:00');
});

afterEach(fn () => Carbon::setTestNow());

/** 12 program aktif dengan harga, tanggal buat, dan judul identik (9 per halaman: 2 halaman). */
function r16ProgramKembar(?int $kategoriId = null): array
{
    $ids = [];
    foreach (range(1, 12) as $i) {
        $program = Program::create([
            'title' => 'Program Kembar', 'content' => 'Konten', 'image' => 'x.jpg', 'status' => 'active',
            'slug' => "program-kembar-$i", 'link' => "program-kembar-$i", 'harga' => 500000,
            'category_id' => $kategoriId,
        ]);
        $program->forceFill(['created_at' => now()->subDays(3)])->saveQuietly();
        $ids[] = $program->id;
    }

    return $ids;
}

/** Id program per halaman 1 dan 2, berurutan seperti yang ditampilkan. */
function r16IdPerHalaman($test, string $url): array
{
    $semua = [];
    foreach ([1, 2] as $halaman) {
        $glue = str_contains($url, '?') ? '&' : '?';
        $res = $test->get($url.$glue.'page='.$halaman)->assertOk();
        $semua = array_merge($semua, $res->viewData('programs')->getCollection()->pluck('id')->all());
    }

    return $semua;
}

dataset('r16_urutan', [
    'newest (bawaan)' => ['newest', 'desc'],
    'oldest' => ['oldest', 'asc'],
    'harga terendah' => ['price_low', 'asc'],
    'harga tertinggi' => ['price_high', 'desc'],
    'judul A-Z' => ['title_az', 'asc'],
    'judul Z-A' => ['title_za', 'desc'],
]);

// Catatan: SQLite mengurutkan seri secara deterministik, jadi tes ini hanya penjaga kelengkapan.
// Bukti perbaikannya ada di dua tes berikutnya (urutan seri mengikuti id, dan SQL memuat tiebreaker).
test('R16: katalog dengan nilai urut kembar tidak menggandakan atau menghilangkan program antar-halaman', function (string $sort, string $arah) {
    $ids = r16ProgramKembar();

    $tampil = r16IdPerHalaman($this, '/programs?sort='.$sort);

    expect($tampil)->toHaveCount(12)
        ->and(array_unique($tampil))->toHaveCount(12)
        ->and(collect($tampil)->sort()->values()->all())->toBe($ids);
})->with('r16_urutan');

test('R16: urutan seri di katalog mengikuti id sesuai arah urutan utama', function (string $sort, string $arah) {
    $ids = r16ProgramKembar();

    $tampil = r16IdPerHalaman($this, '/programs?sort='.$sort);

    $diharapkan = $arah === 'asc' ? $ids : array_reverse($ids);
    expect($tampil)->toBe($diharapkan);
})->with('r16_urutan');

test('R16: query katalog memuat tiebreaker id pada setiap pilihan urutan', function (string $sort, string $arah) {
    r16ProgramKembar();
    $kolomUtama = match ($sort) {
        'oldest', 'newest' => 'created_at',
        'price_low', 'price_high' => 'harga',
        default => 'title',
    };

    DB::enableQueryLog();
    $this->get('/programs?sort='.$sort)->assertOk();
    $sql = collect(DB::getQueryLog())->pluck('query')
        ->first(fn ($q) => str_contains($q, 'order by') && str_contains($q, 'limit 9'));
    DB::disableQueryLog();

    expect($sql)->not->toBeNull()
        ->and(strtolower($sql))->toContain('order by "'.$kolomUtama.'" '.$arah.', "id" '.$arah);
})->with('r16_urutan');

test('R16: halaman kategori dengan harga kembar juga stabil antar-halaman', function () {
    $kategori = Category::create(['name' => 'Kategori Uji', 'slug' => 'kategori-uji']);
    $ids = r16ProgramKembar($kategori->id);

    $tampil = r16IdPerHalaman($this, '/category-program/kategori-uji?sort=price_high');

    expect($tampil)->toBe(array_reverse($ids));
});
