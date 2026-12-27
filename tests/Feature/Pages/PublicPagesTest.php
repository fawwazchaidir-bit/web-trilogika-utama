<?php

use App\Models\Article;
use App\Models\Category;
use App\Models\FbAds;
use App\Models\FbMessage;
use App\Models\Portofolio;
use App\Models\Program;
use App\Models\Tag;
use App\Models\Testimonial;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * TUGAS S1-b — karakterisasi halaman publik (katalog, kategori, artikel, portofolio,
 * halaman statis, lead Meta Ads). Ditulis dan dijalankan terhadap PageController lama,
 * lalu dijalankan ulang tanpa diubah setelah dipecah.
 */
beforeEach(function () {
    Schema::disableForeignKeyConstraints();
    Carbon::setTestNow('2026-12-10 09:00:00');
});

afterEach(fn () => Carbon::setTestNow());

function buatProgram(string $judul, int $harga, int $umurHari, array $extra = []): Program
{
    $program = Program::create(array_merge([
        'title' => $judul, 'content' => "Konten $judul", 'image' => 'x.jpg', 'status' => 'active',
        'slug' => str($judul)->slug()->toString(), 'link' => str($judul)->slug()->toString(), 'harga' => $harga,
    ], $extra));
    $program->forceFill(['created_at' => now()->subDays($umurHari)])->saveQuietly();

    return $program;
}

function judulDi(LengthAwarePaginator $paginator): array
{
    return $paginator->getCollection()->pluck('title')->all();
}

// ---- /programs --------------------------------------------------------------

test('katalog hanya menampilkan program aktif, terbaru dulu, 9 per halaman', function () {
    foreach (range(1, 11) as $i) {
        buatProgram("Program $i", 100000 * $i, 20 - $i);
    }
    buatProgram('Program Nonaktif', 1, 0, ['status' => 'inactive']);

    $res = $this->get('/programs')->assertOk()->assertViewIs('guest.category_program');
    $programs = $res->viewData('programs');

    expect($programs->total())->toBe(11)
        ->and($programs->perPage())->toBe(9)
        ->and($programs->count())->toBe(9)
        ->and(judulDi($programs)[0])->toBe('Program 11')
        ->and(judulDi($programs))->not->toContain('Program Nonaktif')
        ->and($res->viewData('sort'))->toBe('newest')
        ->and($res->viewData('search'))->toBeNull()
        ->and($res->viewData('priceMin'))->toBeNull()
        ->and($res->viewData('priceMax'))->toBeNull();

    $hal2 = $this->get('/programs?page=2')->viewData('programs');
    expect($hal2->count())->toBe(2);
});

test('urutan katalog', function (string $sort, array $diharapkan) {
    buatProgram('Bravo', 300000, 3);
    buatProgram('Alpha', 100000, 2);
    buatProgram('Charlie', 200000, 1);

    $programs = $this->get('/programs?sort='.$sort)->assertOk()->viewData('programs');

    expect(judulDi($programs))->toBe($diharapkan);
})->with([
    'newest' => ['newest', ['Charlie', 'Alpha', 'Bravo']],
    'oldest' => ['oldest', ['Bravo', 'Alpha', 'Charlie']],
    'price_low' => ['price_low', ['Alpha', 'Charlie', 'Bravo']],
    'price_high' => ['price_high', ['Bravo', 'Charlie', 'Alpha']],
    'title_az' => ['title_az', ['Alpha', 'Bravo', 'Charlie']],
    'title_za' => ['title_za', ['Charlie', 'Bravo', 'Alpha']],
    'tak dikenal = newest' => ['asal', ['Charlie', 'Alpha', 'Bravo']],
]);

test('pencarian dan filter harga katalog', function () {
    buatProgram('Pelatihan Excel', 500000, 3, ['content' => 'spreadsheet']);
    buatProgram('Pelatihan Word', 300000, 2, ['content' => 'dokumen excel dasar']);
    buatProgram('Desain Grafis', 900000, 1);

    $cari = fn (string $qs) => judulDi($this->get('/programs?'.$qs)->viewData('programs'));

    expect($cari('q=excel'))->toEqualCanonicalizing(['Pelatihan Excel', 'Pelatihan Word']) // judul ATAU isi
        ->and($cari('q=grafis'))->toBe(['Desain Grafis'])
        ->and($cari('price_min=400000&sort=price_low'))->toBe(['Pelatihan Excel', 'Desain Grafis'])
        ->and($cari('price_max=500000&sort=price_low'))->toBe(['Pelatihan Word', 'Pelatihan Excel'])
        ->and($cari('price_min=400000&price_max=600000'))->toBe(['Pelatihan Excel'])
        ->and($cari('q=tidakada'))->toBe([]);

    $res = $this->get('/programs?q=excel&price_min=100&price_max=900&sort=title_az');
    expect($res->viewData('search'))->toBe('excel')
        ->and($res->viewData('priceMin'))->toBe('100')
        ->and($res->viewData('priceMax'))->toBe('900')
        ->and($res->viewData('sort'))->toBe('title_az');
});

test('tautan paginasi katalog membawa parameter pencarian', function () {
    foreach (range(1, 10) as $i) {
        buatProgram("Kelas $i", 1000 * $i, $i);
    }

    $programs = $this->get('/programs?q=Kelas&sort=title_az')->viewData('programs');

    expect($programs->nextPageUrl())->toContain('q=Kelas')->toContain('sort=title_az')->toContain('page=2');
});

test('katalog memuat kategori induk beserta anak, urut nama', function () {
    $b = Category::create(['name' => 'Bisnis', 'slug' => 'bisnis']);
    $a = Category::create(['name' => 'Akuntansi', 'slug' => 'akuntansi']);
    Category::create(['name' => 'Pajak', 'slug' => 'pajak', 'parent_id' => $a->id]);

    $parents = $this->get('/programs')->viewData('parents');

    // (migrasi sudah menyemai kategori 'Webinar' dan sejenisnya; yang diuji urutan & relasi children)
    $nama = $parents->pluck('name')->all();
    $urut = $nama;
    sort($urut);

    expect($nama)->toBe($urut)
        ->and($nama)->toContain('Akuntansi', 'Bisnis')
        ->and(array_search('Akuntansi', $nama))->toBeLessThan(array_search('Bisnis', $nama))
        ->and($parents->first()->relationLoaded('children'))->toBeTrue()
        ->and($parents->firstWhere('name', 'Akuntansi')->children->pluck('name')->all())->toBe(['Pajak']);
});

// ---- /category-program/{category} --------------------------------------------------

function siapkanKategori(): array
{
    $induk = Category::create(['name' => 'Bidang Keuangan', 'slug' => 'bidang-keuangan']);
    $anak1 = Category::create(['name' => 'Pajak', 'slug' => 'pajak', 'parent_id' => $induk->id]);
    $anak2 = Category::create(['name' => 'Audit', 'slug' => 'audit', 'parent_id' => $induk->id]);
    $lain = Category::create(['name' => 'Desain', 'slug' => 'desain']);
    $anakLain = Category::create(['name' => 'Grafis', 'slug' => 'grafis', 'parent_id' => $lain->id]);

    buatProgram('Kelas Pajak', 100, 3, ['category_id' => $anak1->id]);
    buatProgram('Kelas Audit', 200, 2, ['category_id' => $anak2->id]);
    buatProgram('Kelas Grafis', 300, 1, ['category_id' => $anakLain->id]);
    buatProgram('Kelas Tanpa Kategori', 400, 0);

    return compact('induk', 'anak1', 'anak2', 'lain', 'anakLain');
}

test('kategori induk menampilkan program semua subkategorinya', function () {
    $k = siapkanKategori();

    $res = $this->get('/category-program/bidang-keuangan')->assertOk()->assertViewIs('guest.category_program');

    expect(judulDi($res->viewData('programs')))->toBe(['Kelas Audit', 'Kelas Pajak'])
        ->and($res->viewData('parent')->id)->toBe($k['induk']->id)
        ->and($res->viewData('subcategories')->pluck('name')->all())->toBe(['Audit', 'Pajak'])
        ->and(array_key_exists('child', $res->original->getData()))->toBeFalse();
});

test('subkategori menampilkan programnya dan saudara-saudaranya', function () {
    $k = siapkanKategori();

    $res = $this->get('/category-program/pajak')->assertOk();

    expect(judulDi($res->viewData('programs')))->toBe(['Kelas Pajak'])
        ->and($res->viewData('child')->id)->toBe($k['anak1']->id)
        ->and($res->viewData('parent')->id)->toBe($k['induk']->id)
        ->and($res->viewData('subcategories')->pluck('name')->all())->toBe(['Audit', 'Pajak']);
});

test('slug kategori dengan garis bawah dan huruf besar dialihkan 301 ke slug kanonik', function () {
    siapkanKategori();

    // Varian lama yang masih ditautkan dari menu/Google tidak boleh menjadi halaman kembar:
    // satu URL kanonik, sisanya 301 (query ikut dibawa).
    $this->get('/category-program/Bidang_Keuangan')->assertStatus(301)->assertRedirect('/category-program/bidang-keuangan');
    $this->get('/category-program/Bidang_Keuangan?sort=price_low')->assertStatus(301)
        ->assertRedirect('/category-program/bidang-keuangan?sort=price_low');

    expect(judulDi($this->followingRedirects()->get('/category-program/Bidang_Keuangan')->viewData('programs')))
        ->toBe(['Kelas Audit', 'Kelas Pajak']);
});

test('kategori tidak dikenal 404, bukan halaman katalog kembar', function () {
    siapkanKategori();

    $this->get('/category-program/tidak-ada')->assertNotFound();
    $this->get('/category-program/tidak-ada?sort=price_low')->assertNotFound();
});

test('filter dan urutan juga berlaku di halaman kategori', function () {
    siapkanKategori();

    $res = $this->get('/category-program/bidang-keuangan?sort=price_low&price_min=150&q=Kelas');

    expect(judulDi($res->viewData('programs')))->toBe(['Kelas Audit'])
        ->and($res->viewData('sort'))->toBe('price_low')
        ->and($res->viewData('search'))->toBe('Kelas')
        ->and($res->viewData('priceMin'))->toBe('150');
});

// ---- artikel -----------------------------------------------------------------

function buatArtikel(string $judul, int $umurHari, array $tags = [], string $isi = 'Isi'): Article
{
    $artikel = Article::create(['title' => $judul, 'content' => $isi, 'image' => 'a.jpg', 'slug' => str($judul)->slug()->toString(), 'created_at' => now()->subDays($umurHari)]);
    foreach ($tags as $nama) {
        $artikel->tags()->attach(Tag::firstOrCreate(['name' => $nama])->id);
    }

    return $artikel;
}

test('daftar artikel: terbaru dulu, 9 per halaman, tag yang punya artikel saja', function () {
    foreach (range(1, 10) as $i) {
        buatArtikel("Artikel $i", 20 - $i, $i === 1 ? ['SDM'] : []);
    }
    Tag::create(['name' => 'Kosong']);

    $res = $this->get('/articles')->assertOk()->assertViewIs('guest.article-list');

    expect($res->viewData('articles')->total())->toBe(10)
        ->and($res->viewData('articles')->count())->toBe(9)
        ->and($res->viewData('articles')->first()->title)->toBe('Artikel 10')
        ->and($res->viewData('tags')->pluck('name')->all())->toBe(['SDM'])
        ->and($res->viewData('sort'))->toBe('newest')
        ->and($res->viewData('activeTag'))->toBeNull();
});

test('filter artikel: pencarian, tag, dan urutan', function () {
    buatArtikel('Belajar Excel', 3, ['Tips'], 'rumus');
    buatArtikel('Manajemen SDM', 2, ['SDM', 'Tips'], 'rekrutmen excel');
    buatArtikel('Pajak UMKM', 1, ['Pajak'], 'tarif');

    $cari = fn (string $qs) => $this->get('/articles?'.$qs)->viewData('articles')->pluck('title')->all();

    expect($cari('q=excel'))->toBe(['Manajemen SDM', 'Belajar Excel'])
        ->and($cari('tag=Tips'))->toBe(['Manajemen SDM', 'Belajar Excel'])
        ->and($cari('tag=SDM'))->toBe(['Manajemen SDM'])
        ->and($cari('tag=Tips&q=rumus'))->toBe(['Belajar Excel'])
        ->and($cari('sort=oldest'))->toBe(['Belajar Excel', 'Manajemen SDM', 'Pajak UMKM'])
        ->and($cari('sort=apa-saja'))->toBe(['Pajak UMKM', 'Manajemen SDM', 'Belajar Excel']);

    $res = $this->get('/articles?tag=Tips&q=excel&sort=oldest');
    expect($res->viewData('activeTag'))->toBe('Tips')->and($res->viewData('search'))->toBe('excel');
});

test('detail artikel: 404 untuk slug salah, artikel terkait dari yang lebih lama lalu yang lebih baru', function () {
    buatArtikel('Lama Satu', 10);
    buatArtikel('Lama Dua', 9);
    $tengah = buatArtikel('Tengah', 5);
    buatArtikel('Baru', 1);

    $this->get('/article/tidak-ada')->assertNotFound();

    $res = $this->get('/article/'.$tengah->slug)->assertOk()->assertViewIs('guest.article-show');
    expect($res->viewData('article')->id)->toBe($tengah->id)
        ->and($res->viewData('related')->pluck('title')->all())->toBe(['Lama Dua', 'Lama Satu']);

    // artikel paling lama: tidak ada yang lebih lama -> pakai yang lebih baru
    $res = $this->get('/article/lama-satu')->assertOk();
    expect($res->viewData('related')->pluck('title')->all())->toBe(['Baru', 'Tengah', 'Lama Dua']);
});

// ---- portofolio & galeri --------------------------------------------------

test('portofolio: daftar, detail by slug, 404, dan galeri', function () {
    foreach (range(1, 13) as $i) {
        Portofolio::create(['title' => "Porto $i", 'content' => 'c', 'image' => 'p.jpg', 'slug' => "porto-$i", 'created_at' => now()->subDays(20 - $i)]);
    }

    $daftar = $this->get('/list_portofolio')->assertOk()->assertViewIs('list_portofolio')->viewData('portofolios');
    expect($daftar->total())->toBe(13)->and($daftar->perPage())->toBe(12)->and($daftar->first()->title)->toBe('Porto 13');

    $this->get('/portofolio/porto-3')->assertOk()->assertViewIs('show_portofolio')->assertViewHas('portofolio', fn ($p) => $p->title === 'Porto 3');
    $this->get('/portofolio/tidak-ada')->assertNotFound();

    $galeri = $this->get('/gallery')->assertOk()->assertViewIs('guest.gallery')->viewData('gallery');
    expect($galeri->total())->toBe(13)->and($galeri->perPage())->toBe(12)->and($galeri->first()->title)->toBe('Porto 13');
});

// ---- beranda, kelas alumni, statis -----------------------------------------------

test('beranda memuat 3 program terbaru dan semua partner', function () {
    foreach (range(1, 5) as $i) {
        buatProgram("Program $i", 1000, 10 - $i);
    }
    buatProgram('Program Nonaktif Terbaru', 1, 0, ['status' => 'inactive']);

    $res = $this->get('/')->assertOk()->assertViewIs('guest.home');

    // Perilaku sekarang: tidak memfilter status (nonaktif ikut tampil di beranda)
    expect($res->viewData('programs')->pluck('title')->all())->toBe(['Program Nonaktif Terbaru', 'Program 5', 'Program 4'])
        ->and($res->viewData('partners'))->not->toBeNull();
});

test('kelas alumni memuat testimoni aktif dan highlight', function () {
    foreach (range(1, 6) as $i) {
        Testimonial::create(['name' => "T$i", 'testimonial' => 'x', 'is_active' => 1, 'is_highlight' => $i <= 5 ? 1 : 0, 'rating' => 5]);
    }
    Testimonial::create(['name' => 'Nonaktif', 'testimonial' => 'x', 'is_active' => 0, 'is_highlight' => 1, 'rating' => 5]);

    $res = $this->get('/kelas-alumni')->assertOk()->assertViewIs('guest.kelas-alumni');

    expect($res->viewData('testimonials'))->toHaveCount(6)
        ->and($res->viewData('highlightTestimonials'))->toHaveCount(4)
        ->and($res->viewData('testimonials')->pluck('name')->all())->not->toContain('Nonaktif');
});

test('halaman statis dirender dari view yang benar', function (string $url, string $view, string $nama) {
    $this->get($url)->assertOk()->assertViewIs($view);

    expect(route($nama, [], false))->toBe($url);
})->with([
    'contact' => ['/contact', 'guest.contact', 'page.contact'],
    'privacy' => ['/privacy-policy', 'guest.privacy-policy', 'page.privacy_policy'],
    'visi misi' => ['/visi-misi', 'guest.visi-misi', 'page.visi-misi'],
    'history' => ['/history', 'guest.history', 'page.history'],
    'profil pimpinan' => ['/profil-pimpinan', 'guest.profil-pimpinan', 'page.profil-pimpinan'],
    'profil lembaga' => ['/profil-lembaga', 'guest.profil-lembaga', 'page.profil-lembaga'],
    'kerja sama' => ['/kerja-sama', 'guest.kerja-sama', 'page.kerja-sama'],
    'cara daftar' => ['/cara-daftar', 'guest.how-to-register', 'page.how.to.register'],
    'cara bayar' => ['/cara-bayar', 'guest.how-to-pay', 'page.how.to.pay'],
    'metode pembayaran' => ['/payment-method', 'guest.payment_method', 'payment.method'],
    'contoh sertifikat' => ['/contoh-sertifikat', 'certificates.sample', 'certificate.sample'],
]);

test('kebijakan privasi memuat pernyataan lokasi pemrosesan dan penyimpanan data di akhir Bagian 4, sebelum Bagian 5', function () {
    $frasa = 'Data pribadi yang Anda isi digunakan Trilogika Edutama untuk memproses pendaftaran, pelatihan, dan sertifikasi Anda. Demi keamanan lebih serta meminimalisir kebocoran, data dapat diproses dan disimpan di luar Indonesia, yaitu di server kami di Malaysia dan di layanan penyimpanan Google, dengan akses terbatas dan salinan cadangan terenkripsi.';

    // Urutan: judul Bagian 4, butir terakhir daftar pihak ketiga, pernyataan lokasi, judul Bagian 5.
    $this->get('/privacy-policy')->assertOk()->assertSeeInOrder([
        '4. Pihak Ketiga yang Memproses Data',
        'Instansi berwenang (LSP, BNSP, Dinas Ketenagakerjaan, atau aparat penegak hukum) bila diwajibkan peraturan.',
        $frasa,
        '5. Kerahasiaan dan Keamanan Data Pribadi',
    ]);
});

// ---- lead Meta Ads ------------------------------------------------------------

test('halaman meta ads dirender dari link, 404 bila tidak ada', function () {
    $iklan = FbAds::create(['title' => 'Iklan', 'price' => 100, 'image' => 'i.jpg', 'link' => 'promo-ads', 'pixels' => '123']);

    $this->get('/meta/promo-ads')->assertOk()->assertViewIs('layouts.meta.fb_ads')->assertViewHas('data', fn ($d) => $d->id === $iklan->id);
    $this->get('/meta/tidak-ada')->assertNotFound();
});

test('lead meta ads tersimpan dan mengembalikan JSON sukses', function () {
    $iklan = FbAds::create(['title' => 'Iklan', 'price' => 100, 'image' => 'i.jpg', 'link' => 'promo-ads', 'pixels' => '123']);

    $this->postJson('/meta/sukses', ['phone' => '+6281234567890', 'fbads_id' => $iklan->id, 'name' => 'Budi', 'institution' => 'PT Maju'])
        ->assertOk()->assertExactJson(['message' => 'Data berhasil disimpan!', 'success' => true]);

    $lead = FbMessage::firstOrFail();
    expect($lead->fbads_id)->toBe($iklan->id)->and($lead->name)->toBe('Budi')
        ->and($lead->no_tlp)->toBe('+6281234567890')->and($lead->instansi)->toBe('PT Maju');

    $this->postJson('/meta/sukses', ['phone' => '081234', 'fbads_id' => $iklan->id, 'name' => 'Ani', 'institution' => 'CV Jaya'])->assertOk();
    expect(FbMessage::count())->toBe(2);
});

test('lead meta ads menolak data tidak valid', function (array $data, string $field) {
    $this->postJson('/meta/sukses', $data)->assertStatus(422)->assertJsonValidationErrors([$field]);
    expect(FbMessage::count())->toBe(0);
})->with([
    'tanpa telepon' => [['fbads_id' => 1, 'name' => 'Budi'], 'phone'],
    'telepon berhuruf' => [['phone' => 'abc123', 'fbads_id' => 1, 'name' => 'Budi'], 'phone'],
    'telepon terlalu pendek' => [['phone' => '123', 'fbads_id' => 1, 'name' => 'Budi'], 'phone'],
    'tanpa nama' => [['phone' => '081234', 'fbads_id' => 1], 'name'],
    'tanpa id iklan' => [['phone' => '081234', 'name' => 'Budi'], 'fbads_id'],
    'id iklan bukan angka' => [['phone' => '081234', 'fbads_id' => 'x', 'name' => 'Budi'], 'fbads_id'],
]);
