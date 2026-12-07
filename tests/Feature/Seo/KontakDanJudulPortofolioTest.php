<?php

use App\Models\Portofolio;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Perbaikan lanjutan PR SEO:
 * - form kontak tidak boleh mengirim `Lead` (itu khusus pendaftaran program), dan `Contact` hanya saat tombol kirim
 *   ditekan, bukan saat halaman dibuka;
 * - <h1> portofolio tidak boleh tersembunyi di tampilan HP.
 */
beforeEach(function () {
    Schema::disableForeignKeyConstraints();
    Cache::flush();
    config(['seo.base_url' => 'https://trilogikaedutama.id', 'seo.allow_indexing' => true]);
});

test('halaman kontak hanya PageView saat dimuat, tanpa event Contact atau Lead otomatis', function () {
    config(['tracking.meta_pixel.enabled' => true, 'tracking.meta_pixel.pixel_id' => '9876543210']);

    $html = $this->get('/contact')->assertOk()->getContent();

    expect($html)
        ->toContain("fbq('init', \"9876543210\");")
        ->toContain("window.fbq && fbq('track', 'PageView');")
        ->not->toContain('page_type')        // payload Contact lama yang dikirim saat halaman dibuka
        ->not->toContain("'Lead'");
});

test('event Contact dikirim sekali dari tombol kirim, dengan eventID dan tanpa data pribadi', function () {
    $html = $this->get('/contact')->assertOk()->getContent();

    // Hanya satu pemanggilan track di handler submit: Contact, bukan Lead.
    expect(substr_count($html, "fbq('track', 'Contact'"))->toBe(1)
        ->and($html)->not->toContain("fbq('track', 'Lead'")
        ->and($html)->toContain('contactTracked')          // penjaga: klik berulang tidak menggandakan
        ->and($html)->toContain('eventID: ');

    // Payload event tidak boleh memuat isian formulir (nama, email, pesan).
    preg_match("/fbq\('track', 'Contact',(.*?)\n\s*\);/s", $html, $m);
    expect($m[1] ?? '')->not->toContain('data.get')->not->toContain('pesan')->not->toContain('email');
});

test('judul portofolio adalah satu h1 yang tidak disembunyikan di HP', function () {
    $porto = Portofolio::create(['title' => 'Pelatihan Hotel Syariah', 'content' => '<p>x</p>', 'image' => 'p.jpg']);

    $html = $this->get("/portofolio/{$porto->slug}")->assertOk()->getContent();

    // Tidak ada lagi pasangan blok desktop/HP yang menyembunyikan judul.
    expect($html)->not->toContain('d-none d-md-block');

    // Judul tampil tepat satu kali, sebagai <h1> di dalam blok yang tidak punya kelas penyembunyi.
    expect(substr_count($html, '>Pelatihan Hotel Syariah</h1>'))->toBe(1);
    expect($html)->toMatch('/<div class="porto-judul">\s*<h1 class="h4 fs-2">Pelatihan Hotel Syariah<\/h1>/');
    expect(preg_match_all('/<div class="h4 fs-2">/', $html))->toBe(0);
});
