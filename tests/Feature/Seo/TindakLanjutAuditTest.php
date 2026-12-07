<?php

use App\Models\Category;
use App\Models\Program;
use App\Models\SlugRedirect;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Tindak lanjut audit PR SEO: tautan kategori yang benar-benar ada, halaman program nonaktif tidak diindeks,
 * dan pencatatan slug lama yang tidak boleh menggagalkan penyimpanan.
 * (Tes optimasi gambar ada di ImageOptimizationTest.)
 */
beforeEach(function () {
    Schema::disableForeignKeyConstraints();
    Cache::flush();
    config(['seo.base_url' => 'https://trilogikaedutama.id', 'seo.allow_indexing' => true]);
});

function programTl(string $judul, array $extra = []): Program
{
    return Program::create(array_merge([
        'title' => $judul, 'content' => '<p>Isi program.</p>', 'image' => 'x.jpg',
        'status' => 'active', 'slug' => str($judul)->slug()->toString(), 'link' => str($judul)->slug()->toString(), 'harga' => 100000,
    ], $extra));
}

// ---- tautan kategori ---------------------------------------------------------------------------------

test('menu, footer, beranda, dan cara daftar tidak lagi menaut ke slug kategori yang tidak ada', function () {
    $semua = $this->get('/')->assertOk()->getContent().$this->get('/cara-daftar')->assertOk()->getContent();

    expect($semua)
        ->toContain('/category-program/pelatihan-berbasis-kompetensi')
        ->toContain('/category-program/webinar')
        ->not->toMatch('#/category-program/(seminar|berbasis-kompetensi)["\'?\s]#');
});

test('slug kategori lama dialihkan 301 ke kategori yang benar-benar ada', function () {
    $this->get('/category-program/seminar')->assertStatus(301)->assertRedirect('/category-program/webinar');
    $this->get('/category-program/berbasis-kompetensi?sort=price_low')->assertStatus(301)
        ->assertRedirect('/category-program/pelatihan-berbasis-kompetensi?sort=price_low');
});

test('peta redirect tidak menimpa kategori yang memang ada dengan slug itu', function () {
    Category::create(['name' => 'Seminar', 'slug' => 'seminar', 'parent_id' => null]);

    $this->get('/category-program/seminar')->assertOk();
});

test('kategori induk tanpa subkategori menampilkan program yang langsung ditaruh di dalamnya', function () {
    // Kategori ini dibuat oleh migrasi add_webinar_category (juga ada di database produksi).
    $webinar = Category::where('slug', 'webinar')->firstOrFail();
    programTl('Webinar Pajak 2026', ['category_id' => $webinar->id]);

    $this->get('/category-program/webinar')->assertOk()->assertSee('Webinar Pajak 2026');
});

// ---- program nonaktif --------------------------------------------------------------------------------

test('program aktif bisa diindeks dan memuat Course', function () {
    $program = programTl('Pelatihan Aktif');

    $html = $this->get("/program/{$program->slug}")->assertOk()->getContent();

    expect($html)->toContain('"@type":"Course"')
        ->and($html)->not->toContain('<meta name="robots" content="noindex, nofollow">');
});

test('program nonaktif tetap bisa dibuka tetapi noindex dan tanpa Course', function () {
    $program = programTl('Pelatihan Ditutup', ['status' => 'inactive']);

    $html = $this->get("/program/{$program->slug}")->assertOk()->getContent();

    expect($html)->toContain('<meta name="robots" content="noindex, nofollow">')
        ->and($html)->not->toContain('"@type":"Course"');
    // sitemap hanya memuat program aktif
    expect($this->get('/sitemap.xml')->getContent())->not->toContain("/program/{$program->slug}");
});

// ---- riwayat slug ------------------------------------------------------------------------------------

test('slug lama yang lebih panjang dari kolom (191) dilewati tanpa menggagalkan penyimpanan', function () {
    $panjang = str_repeat('a', 200);
    $program = programTl('Judul Awal', ['slug' => $panjang, 'link' => 'judul-awal']);

    $program->update(['slug' => 'slug-baru']);

    expect($program->fresh()->slug)->toBe('slug-baru')
        ->and(SlugRedirect::where('old_slug', $panjang)->exists())->toBeFalse()
        ->and(SlugRedirect::count())->toBe(0);
});

test('slug lama sepanjang batas (191) masih dicatat', function () {
    $batas = str_repeat('b', SlugRedirect::MAX_SLUG_LENGTH);
    $program = programTl('Judul Lain', ['slug' => $batas, 'link' => 'judul-lain']);

    $program->update(['slug' => 'slug-lain-baru']);

    expect(SlugRedirect::where('old_slug', $batas)->exists())->toBeTrue();
});
