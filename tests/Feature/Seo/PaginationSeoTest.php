<?php

use App\Models\Article;
use App\Models\Category;
use App\Models\Portofolio;
use App\Models\Program;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Paginasi: halaman 2..N yang valid boleh diindeks (kanonik sendiri), tetapi nomor halaman
 * di luar jangkauan harus 404, bukan halaman kosong 200 + index (soft-404, ruang URL tak terbatas).
 */
beforeEach(function () {
    Schema::disableForeignKeyConstraints();
    Cache::flush();
    config(['seo.base_url' => 'https://trilogikaedutama.id', 'seo.allow_indexing' => true]);
});

function isiDaftar(int $jumlah = 14): Category
{
    // Induk tidak punya program langsung: halaman induk menampilkan program semua anaknya.
    $induk = Category::create(['name' => 'Induk', 'slug' => 'induk']);
    $kategori = Category::create(['name' => 'Anak', 'slug' => 'anak', 'parent_id' => $induk->id]);
    foreach (range(1, $jumlah) as $i) {
        Program::create(['title' => "Kelas $i", 'content' => 'x', 'image' => 'x.jpg', 'status' => 'active', 'slug' => "kelas-$i",
            'link' => "kelas-$i", 'harga' => 1000 * $i, 'category_id' => $kategori->id]);
        Article::create(['title' => "Artikel $i", 'content' => 'isi', 'image' => 'a.jpg']);
        Portofolio::create(['title' => "Porto $i", 'content' => 'isi', 'image' => 'p.jpg']);
    }

    return $kategori;
}

dataset('daftar berpaginasi', [
    'katalog' => '/programs',
    'artikel' => '/articles',
    'portofolio' => '/list_portofolio',
    'galeri' => '/gallery',
    'kategori induk' => '/category-program/induk',
    'kategori anak' => '/category-program/anak',
]);

test('halaman di luar jangkauan menjawab 404, halaman terakhir yang valid tetap 200 dan indexable', function (string $url) {
    isiDaftar(14);

    $this->get($url)->assertOk();
    $terakhir = $this->get($url.'?page=2')->assertOk();
    expect($terakhir->getContent())->toContain('<link rel="canonical" href="https://trilogikaedutama.id'.$url.'?page=2">')
        ->and($terakhir->headers->has('X-Robots-Tag'))->toBeFalse();

    $this->get($url.'?page=3')->assertNotFound();
    $this->get($url.'?page=999')->assertNotFound();
})->with('daftar berpaginasi');

test('nomor halaman tidak valid dipetakan ke halaman 1 dan berkanonik ke halaman dasar', function (string $url) {
    isiDaftar(14);

    foreach (['abc', '0', '-1', '1.5'] as $nilai) {
        $res = $this->get($url.'?page='.$nilai)->assertOk();
        expect($res->getContent())->toContain('<link rel="canonical" href="https://trilogikaedutama.id'.$url.'">')
            ->not->toContain('Halaman '.$nilai);
    }
})->with('daftar berpaginasi');

test('daftar kosong: halaman 1 tetap 200, halaman 2 ke atas 404', function (string $url) {
    $induk = Category::create(['name' => 'Induk', 'slug' => 'induk']);
    Category::create(['name' => 'Anak', 'slug' => 'anak', 'parent_id' => $induk->id]);

    $this->get($url)->assertOk();
    $this->get($url.'?page=1')->assertOk();
    $this->get($url.'?page=2')->assertNotFound();
})->with('daftar berpaginasi');

test('filter dengan nomor halaman di luar jangkauan juga 404', function () {
    isiDaftar(14);

    $this->get('/programs?q=Kelas&page=999')->assertNotFound();
    $this->get('/programs?sort=price_low&page=999')->assertNotFound();
    $this->get('/articles?q=Artikel&page=999')->assertNotFound();
    $this->get('/programs?q=Kelas&page=2')->assertOk();
});

test('halaman tunggal (kurang dari satu halaman penuh) tidak punya halaman 2', function () {
    isiDaftar(5);

    $this->get('/programs')->assertOk();
    $this->get('/programs?page=2')->assertNotFound();
});
