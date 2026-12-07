<?php

use App\Models\Article;
use App\Models\Category;
use App\Models\Portofolio;
use App\Models\Program;
use App\Models\SlugRedirect;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * SEO: meta per halaman, canonical, noindex halaman transaksional, sitemap/robots,
 * JSON-LD, Open Graph, satu <h1> per halaman, redirect URL lama.
 */
beforeEach(function () {
    Schema::disableForeignKeyConstraints();
    Cache::flush();
    config(['seo.base_url' => 'https://trilogikaedutama.id', 'seo.allow_indexing' => true]);
});

function programSeo(string $judul = 'Pelatihan K3 Umum', array $extra = []): Program
{
    return Program::create(array_merge([
        'title' => $judul, 'content' => '<p>Belajar K3 dasar untuk pekerja konstruksi.</p>', 'image' => 'x.jpg',
        'status' => 'active', 'slug' => str($judul)->slug()->toString(), 'link' => str($judul)->slug()->toString(), 'harga' => 100000,
    ], $extra));
}

/** Hitung <h1> di HTML hasil render (komentar HTML, <script> dan <style> diabaikan). */
function jumlahH1(string $html): int
{
    $html = preg_replace(['/<!--.*?-->/s', '/<script\b.*?<\/script>/is', '/<style\b.*?<\/style>/is'], '', $html);

    return preg_match_all('/<h1[\s>]/i', $html);
}

/** Semua blok JSON-LD pada halaman, sebagai array @graph. */
function jsonLd(string $html): array
{
    preg_match_all('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $m);

    return collect($m[1])->flatMap(fn ($json) => json_decode($json, true)['@graph'] ?? [])->all();
}

// ---- title, description, canonical -------------------------------------------------------------

test('beranda memakai judul, deskripsi, canonical, lang id, dan favicon yang valid', function () {
    $html = $this->get('/')->assertOk()->getContent();

    expect($html)
        ->toContain('<html lang="id">')
        ->toContain('<title>Trilogika Edutama | Pelatihan &amp; Sertifikasi Kompetensi BNSP</title>')
        ->toContain('<link rel="canonical" href="https://trilogikaedutama.id/">')
        ->toContain('<meta name="robots" content="index, follow')
        ->toContain('href="http://localhost/favicon.ico"')
        ->not->toContain('index.html');
});

test('setiap halaman statis punya judul dan deskripsi sendiri', function () {
    $judul = [];
    $deskripsi = [];

    foreach (['/', '/programs', '/articles', '/gallery', '/list_portofolio', '/kelas-alumni', '/kerja-sama', '/profil-lembaga',
        '/history', '/profil-pimpinan', '/visi-misi', '/contact', '/cara-daftar', '/cara-bayar', '/privacy-policy'] as $url) {
        $html = $this->get($url)->assertOk()->getContent();
        preg_match('/<title>(.*?)<\/title>/s', $html, $t);
        preg_match('/<meta name="description" content="(.*?)">/s', $html, $d);

        expect($t[1] ?? '')->not->toBe('', "title kosong di $url");
        expect($d[1] ?? '')->not->toBe('', "description kosong di $url");
        $judul[$url] = $t[1];
        $deskripsi[$url] = $d[1];
    }

    expect(array_unique($judul))->toHaveCount(count($judul))
        ->and(array_unique($deskripsi))->toHaveCount(count($deskripsi));
});

test('program tanpa meta mendapat judul dan deskripsi otomatis dari judul dan ringkasan isi', function () {
    $program = programSeo();

    $html = $this->get("/program/{$program->slug}")->assertOk()->getContent();

    expect($html)
        ->toContain('<title>Pelatihan K3 Umum | Trilogika Edutama</title>')
        ->toContain('<meta name="description" content="Belajar K3 dasar untuk pekerja konstruksi.">')
        ->toContain('<link rel="canonical" href="https://trilogikaedutama.id/program/pelatihan-k3-umum">');
});

test('program dengan meta SEO diisi admin memakai nilai itu', function () {
    $program = programSeo('Program A', ['meta_title' => 'Judul Khusus K3', 'meta_description' => 'Deskripsi khusus K3.']);

    $this->get("/program/{$program->slug}")->assertOk()
        ->assertSee('<title>Judul Khusus K3</title>', false)
        ->assertSee('<meta name="description" content="Deskripsi khusus K3.">', false);
});

test('artikel dan portofolio memakai meta SEO atau fallback otomatis', function () {
    $artikel = Article::create(['title' => 'Cara Jadi Trainer', 'content' => '<p>Panduan singkat menjadi trainer profesional.</p>', 'image' => 'a.jpg']);
    $porto = Portofolio::create(['title' => 'Pelatihan Hotel', 'content' => '<p>Kegiatan pelatihan di hotel.</p>', 'image' => 'p.jpg',
        'meta_title' => 'Portofolio Pelatihan Hotel Terbaik', 'meta_description' => 'Dokumentasi pelatihan hotel.']);

    $this->get("/article/{$artikel->slug}")->assertOk()
        ->assertSee('<title>Cara Jadi Trainer | Trilogika Edutama</title>', false)
        ->assertSee('<meta name="description" content="Panduan singkat menjadi trainer profesional.">', false);
    $this->get("/portofolio/{$porto->slug}")->assertOk()
        ->assertSee('<title>Portofolio Pelatihan Hotel Terbaik</title>', false)
        ->assertSee('<meta name="description" content="Dokumentasi pelatihan hotel.">', false);
});

test('varian query katalog memakai canonical halaman dasar, halaman berikutnya canonical sendiri', function () {
    foreach (range(1, 14) as $i) {
        programSeo("Kelas $i");
    }

    $filter = $this->get('/programs?q=Kelas&sort=price_low')->assertOk()->getContent();
    expect($filter)->toContain('<link rel="canonical" href="https://trilogikaedutama.id/programs">');

    $hal2 = $this->get('/programs?page=2')->assertOk()->getContent();
    expect($hal2)
        ->toContain('<link rel="canonical" href="https://trilogikaedutama.id/programs?page=2">')
        ->toContain('Halaman 2');
});

// ---- noindex -------------------------------------------------------------------------------------

test('halaman transaksional dan akun noindex lewat meta dan header', function () {
    $program = programSeo();

    foreach (['/login', '/register', '/payment-method', "/daftar/{$program->link}", '/contoh-sertifikat'] as $url) {
        $res = $this->get($url);
        expect($res->status())->toBeIn([200, 302], "$url");
        if ($res->status() === 200) {
            $res->assertHeader('X-Robots-Tag', 'noindex, nofollow');
            expect(str_contains($res->getContent(), '<meta name="robots" content="noindex, nofollow">'))->toBeTrue()
                ->and(str_contains($res->getContent(), 'application/ld+json'))->toBeFalse();
        }
    }
});

test('halaman publik tidak noindex', function () {
    $res = $this->get('/')->assertOk();

    expect($res->headers->has('X-Robots-Tag'))->toBeFalse()
        ->and($res->getContent())->not->toContain('noindex');
});

test('halaman transaksional tidak di-Disallow di robots.txt agar noindex terbaca', function () {
    $robots = $this->get('/robots.txt')->assertOk()->getContent();

    expect($robots)
        ->toContain('Sitemap: https://trilogikaedutama.id/sitemap.xml')
        ->toContain('Disallow: /admin/')
        ->not->toContain('/pay-program')
        ->not->toContain('/daftar/')
        ->not->toContain('/login');
});

test('staging (SEO_ALLOW_INDEXING=false) menutup seluruh situs', function () {
    config(['seo.allow_indexing' => false]);

    expect($this->get('/robots.txt')->getContent())->toContain('Disallow: /')->not->toContain('Sitemap:');
    $this->get('/sitemap.xml')->assertNotFound();
    $this->get('/')->assertSee('noindex', false);
});

// ---- sitemap ---------------------------------------------------------------------------------------

test('sitemap.xml memuat halaman statis, program aktif, artikel, portofolio, dan tidak memuat yang noindex atau nonaktif', function () {
    $aktif = programSeo('Program Aktif');
    programSeo('Program Draft', ['status' => 'inactive']);
    $artikel = Article::create(['title' => 'Artikel Satu', 'content' => 'x', 'image' => 'a.jpg']);
    $porto = Portofolio::create(['title' => 'Porto Satu', 'content' => 'x', 'image' => 'p.jpg']);

    $res = $this->get('/sitemap.xml')->assertOk();
    $xml = $res->getContent();

    expect($res->headers->get('Content-Type'))->toContain('application/xml');
    expect($xml)
        ->toContain('<loc>https://trilogikaedutama.id/</loc>')
        ->toContain('<loc>https://trilogikaedutama.id/programs</loc>')
        ->toContain("<loc>https://trilogikaedutama.id/program/{$aktif->slug}</loc>")
        ->toContain("<loc>https://trilogikaedutama.id/article/{$artikel->slug}</loc>")
        ->toContain("<loc>https://trilogikaedutama.id/portofolio/{$porto->slug}</loc>")
        ->not->toContain('program-draft')
        ->not->toContain('/daftar/')
        ->not->toContain('/pay-program')
        ->not->toContain('/login')
        ->not->toContain('contoh-sertifikat');

    expect(simplexml_load_string($xml))->not->toBeFalse();
});

test('sitemap hanya memuat kategori yang punya program aktif', function () {
    $induk = Category::create(['name' => 'Keuangan', 'slug' => 'keuangan']);
    $anak = Category::create(['name' => 'Pajak', 'slug' => 'pajak', 'parent_id' => $induk->id]);
    Category::create(['name' => 'Kosong', 'slug' => 'kosong']);
    programSeo('Kelas Pajak', ['category_id' => $anak->id]);

    $xml = $this->get('/sitemap.xml')->getContent();

    expect($xml)->toContain('/category-program/keuangan')->toContain('/category-program/pajak')->not->toContain('/category-program/kosong');
});

// ---- JSON-LD / Open Graph ----------------------------------------------------------------------------

test('beranda memuat Organization dengan sameAs dan FAQPage yang sama dengan FAQ yang terlihat', function () {
    $html = $this->get('/')->assertOk()->getContent();
    $graph = collect(jsonLd($html));

    $org = $graph->first(fn ($n) => in_array('Organization', (array) $n['@type']));
    $faq = $graph->firstWhere('@type', 'FAQPage');

    expect($org['name'])->toBe('Trilogika Edutama')
        ->and($org['sameAs'])->not->toBeEmpty()
        ->and($faq['mainEntity'])->toHaveCount(3);

    foreach ($faq['mainEntity'] as $q) {
        expect($html)->toContain(e($q['name']));
    }
});

test('program memuat Course dan BreadcrumbList, artikel memuat Article', function () {
    $program = programSeo();
    $artikel = Article::create(['title' => 'Artikel JSON', 'content' => '<p>Isi artikel.</p>', 'image' => 'a.jpg']);

    $p = collect(jsonLd($this->get("/program/{$program->slug}")->getContent()));
    expect($p->pluck('@type')->flatten()->all())->toContain('Course', 'BreadcrumbList')
        ->and($p->firstWhere('@type', 'Course')['name'])->toBe('Pelatihan K3 Umum');

    $a = collect(jsonLd($this->get("/article/{$artikel->slug}")->getContent()));
    expect($a->pluck('@type')->flatten()->all())->toContain('Article', 'BreadcrumbList')
        ->and($a->firstWhere('@type', 'Article')['headline'])->toBe('Artikel JSON');
});

test('Open Graph dan Twitter Card lengkap dengan gambar bawaan 1200x630', function () {
    $html = $this->get('/')->assertOk()->getContent();

    expect($html)
        ->toContain('<meta property="og:type" content="website">')
        ->toContain('<meta property="og:url" content="https://trilogikaedutama.id/">')
        ->toContain('<meta property="og:image" content="https://trilogikaedutama.id/image/og-default.jpg">')
        ->toContain('<meta property="og:image:width" content="1200">')
        ->toContain('<meta name="twitter:card" content="summary_large_image">');
    expect(getimagesize(public_path('image/og-default.jpg'))[0])->toBe(1200);
});

test('JSON-LD aman dari penutupan script lewat judul program', function () {
    $program = programSeo('Uji </script><script>alert(1)</script>', ['slug' => 'uji-xss', 'link' => 'uji-xss']);

    $html = $this->get('/program/uji-xss')->assertOk()->getContent();

    expect($html)->not->toContain('</script><script>alert(1)');
});

// ---- satu h1 ---------------------------------------------------------------------------------------

test('setiap halaman publik punya tepat satu h1', function () {
    $program = programSeo();
    $artikel = Article::create(['title' => 'Artikel H1', 'content' => '<h1>H1 dari editor</h1><p>x</p>', 'image' => 'a.jpg']);
    $porto = Portofolio::create(['title' => 'Porto H1', 'content' => '<h1>H1 editor</h1>', 'image' => 'p.jpg']);
    $program->update(['content' => '<h1>H1 dari editor program</h1><p>x</p>']);

    $urls = ['/', '/programs', '/articles', '/gallery', '/list_portofolio', '/kelas-alumni', '/kerja-sama', '/profil-lembaga',
        '/history', '/profil-pimpinan', '/visi-misi', '/contact', '/cara-daftar', '/cara-bayar', '/privacy-policy',
        "/program/{$program->slug}", "/article/{$artikel->slug}", "/portofolio/{$porto->slug}", "/daftar/{$program->link}"];

    foreach ($urls as $url) {
        $html = $this->get($url)->assertOk()->getContent();
        expect(jumlahH1($html))->toBe(1, "jumlah <h1> di $url");
    }
});

// ---- URL ganda & redirect ------------------------------------------------------------------------------

test('slug lama program, artikel, dan portofolio dialihkan 301 ke slug baru', function () {
    $program = programSeo('Judul Lama');
    $artikel = Article::create(['title' => 'Artikel Lama', 'content' => 'x', 'image' => 'a.jpg']);
    $porto = Portofolio::create(['title' => 'Porto Lama', 'content' => 'x', 'image' => 'p.jpg']);
    $lama = [$program->slug, $artikel->slug, $porto->slug];

    $program->update(['slug' => 'judul-baru']);
    $artikel->update(['slug' => 'artikel-baru']);
    $porto->update(['slug' => 'porto-baru']);

    $this->get("/program/{$lama[0]}")->assertStatus(301)->assertRedirect('/program/judul-baru');
    $this->get("/article/{$lama[1]}")->assertStatus(301)->assertRedirect('/article/artikel-baru');
    $this->get("/portofolio/{$lama[2]}")->assertStatus(301)->assertRedirect('/portofolio/porto-baru');
    $this->get('/program/judul-baru')->assertOk();
    expect(SlugRedirect::count())->toBe(3);
});

test('slug yang tidak pernah ada tetap 404', function () {
    $this->get('/program/tidak-pernah-ada')->assertNotFound();
    $this->get('/article/tidak-pernah-ada')->assertNotFound();
    $this->get('/portofolio/tidak-pernah-ada')->assertNotFound();
});

test('URL lama di peta config dialihkan 301 dengan query terbawa, metode non-GET tetap 404', function () {
    config(['seo.redirects' => ['/halaman-lama' => '/programs']]);

    $this->get('/halaman-lama')->assertStatus(301)->assertRedirect('/programs');
    $this->get('/halaman-lama?utm_source=ig')->assertStatus(301)->assertRedirect('/programs?utm_source=ig');
    $this->post('/halaman-lama')->assertNotFound();
    $this->get('/halaman-yang-tidak-ada')->assertNotFound();
    $this->patch('/halaman-yang-tidak-ada')->assertNotFound();
});

// ---- WhatsApp & formulir kontak ----------------------------------------------------------------------------

test('nomor WhatsApp dan telepon berasal dari satu konfigurasi', function () {
    config(['contact.whatsapp' => '6281234567890', 'contact.phone' => '6285701246319']);

    expect(wa_number())->toBe('6281234567890')
        ->and(wa_url())->toBe('https://wa.me/6281234567890')
        ->and(wa_url('Halo & selamat'))->toBe('https://wa.me/6281234567890?text=Halo%20%26%20selamat')
        ->and(phone_display())->toBe('+62 857-0124-6319');

    $html = $this->get('/')->assertOk()->getContent();
    expect($html)->toContain('wa.me/6281234567890')->not->toContain('6285711196319');
});

test('formulir kontak diteruskan ke WhatsApp admisi dan tidak lagi action "#"', function () {
    $html = $this->get('/contact')->assertOk()->getContent();

    expect($html)
        ->toContain('id="contactForm"')
        ->toContain('action="https://wa.me/6285711196319"')
        ->toContain('https://wa.me/6285711196319?text=')
        ->not->toContain('action="#"');
});
