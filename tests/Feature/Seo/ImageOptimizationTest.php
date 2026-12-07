<?php

use App\Models\Article;
use App\Models\Category;
use App\Models\Portofolio;
use App\Models\User;
use App\Support\ImageOptimizer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Spatie\Permission\Models\Role;

/**
 * Salinan WebP berdampingan ("foto.jpg.webp"): pembuatan, pemakaian oleh img_url(),
 * pembersihan saat gambar diganti/dihapus, dan perintah backfill images:webp.
 * public_path() diarahkan ke folder sementara supaya berkas asli di public/ tidak tersentuh.
 */
beforeEach(function () {
    if (! ImageOptimizer::supported()) {
        $this->markTestSkipped('PHP GD tanpa dukungan WebP.');
    }

    $this->publicDir = sys_get_temp_dir().'/trilogika-webp-'.bin2hex(random_bytes(4));
    foreach (['article', 'portofolio', 'category', 'program', 'partner'] as $folder) {
        File::makeDirectory($this->publicDir.'/image/'.$folder, 0755, true);
    }
    $this->app->usePublicPath($this->publicDir);
});

afterEach(fn () => File::deleteDirectory($this->publicDir));

/** Gambar "foto" berisi gradasi dan derau (> 20 KB; WebP-nya lebih kecil dari JPEG/PNG aslinya). */
function fotoUji(string $path, int $lebar = 1700, int $tinggi = 1000, string $type = 'jpg'): string
{
    $img = imagecreatetruecolor($lebar, $tinggi);
    mt_srand(7);
    for ($y = 0; $y < $tinggi; $y++) {
        for ($x = 0; $x < $lebar; $x++) {
            $derau = mt_rand(0, 30);
            imagesetpixel($img, $x, $y, ((int) ($x * 200 / $lebar) + $derau) << 16 | ((int) ($y * 200 / $tinggi) + $derau) << 8 | (120 + $derau));
        }
    }
    $type === 'png' ? imagepng($img, $path, 9) : imagejpeg($img, $path, 95);
    imagedestroy($img);

    return $path;
}

test('optimizer membuat salinan WebP yang lebih kecil dan mengecilkan lebar maksimal, asli tidak diubah', function () {
    $asli = fotoUji(public_path('image/article/foto.jpg'));
    $hash = md5_file($asli);

    $webp = ImageOptimizer::optimize($asli);

    expect($webp)->toBe($asli.'.webp')
        ->and(filesize($webp))->toBeLessThan(filesize($asli))
        ->and(getimagesize($webp)[0])->toBe(ImageOptimizer::MAX_WIDTH)
        ->and(getimagesize($webp)['mime'])->toBe('image/webp')
        ->and(md5_file($asli))->toBe($hash);
});

test('PNG dengan transparansi tetap transparan di WebP', function () {
    $path = public_path('image/partner/logo.png');
    $img = imagecreatetruecolor(1000, 600);
    imagealphablending($img, false);
    imagesavealpha($img, true);
    imagefill($img, 0, 0, imagecolorallocatealpha($img, 0, 0, 0, 127));
    imagealphablending($img, true);
    for ($i = 0; $i < 400; $i++) {
        imagefilledellipse($img, random_int(50, 950), random_int(50, 550), 80, 80, imagecolorallocatealpha($img, random_int(0, 255), random_int(0, 255), random_int(0, 255), 20));
    }
    imagepng($img, $path);
    imagedestroy($img);

    $webp = ImageOptimizer::optimize($path, 640);
    expect($webp)->not->toBeNull();

    $hasil = imagecreatefromwebp($webp);
    expect(imagesx($hasil))->toBe(640);
    expect((imagecolorat($hasil, 0, 0) >> 24) & 0x7F)->toBeGreaterThan(100); // sudut kiri atas tetap transparan
});

test('gambar kecil, format tak didukung, dan berkas rusak dilewati tanpa error', function () {
    $kecil = public_path('image/article/kecil.jpg');
    $img = imagecreatetruecolor(20, 20);
    imagejpeg($img, $kecil);

    $rusak = public_path('image/article/rusak.jpg');
    File::put($rusak, str_repeat('bukan gambar', 5000));

    $svg = public_path('image/partner/logo.svg');
    File::put($svg, '<svg xmlns="http://www.w3.org/2000/svg">'.str_repeat(' ', 25000).'</svg>');

    expect(ImageOptimizer::optimize($kecil))->toBeNull()
        ->and(ImageOptimizer::optimize($rusak))->toBeNull()
        ->and(ImageOptimizer::optimize($svg))->toBeNull()
        ->and(ImageOptimizer::optimize(public_path('image/article/tidak-ada.jpg')))->toBeNull()
        ->and(glob(public_path('image/*/*.webp')))->toBe([]);
});

test('img_url memilih salinan WebP bila ada dan berkas asli bila tidak', function () {
    $asli = fotoUji(public_path('image/article/foto.jpg'));
    fotoUji(public_path('image/article/lain.jpg'));

    expect(img_url('image/article/foto.jpg'))->toBe(asset('image/article/foto.jpg'));

    ImageOptimizer::optimize($asli);

    expect(img_url('image/article/foto.jpg'))->toBe(asset('image/article/foto.jpg.webp'))
        ->and(img_url('/image/article/foto.jpg'))->toBe(asset('image/article/foto.jpg.webp'))
        ->and(img_url('image/article/lain.jpg'))->toBe(asset('image/article/lain.jpg'));
});

test('forget menghapus salinan WebP saja', function () {
    $asli = fotoUji(public_path('image/article/foto.jpg'));
    $webp = ImageOptimizer::optimize($asli);

    ImageOptimizer::forget($asli);

    expect(file_exists($webp))->toBeFalse()->and(file_exists($asli))->toBeTrue();
    ImageOptimizer::forget(null); // tidak error
});

test('perintah images:webp mengonversi yang belum punya WebP, melewati yang sudah, dan dry-run tidak menulis', function () {
    fotoUji(public_path('image/article/a.jpg'));
    fotoUji(public_path('image/partner/b.png'), 1000, 600, 'png');
    $c = fotoUji(public_path('image/article/c.jpg'));
    ImageOptimizer::optimize($c);
    $mtime = filemtime($c.'.webp');

    $this->artisan('images:webp --dry-run')->expectsOutputToContain('akan dikonversi: image/article/a.jpg')->assertSuccessful();
    expect(file_exists(public_path('image/article/a.jpg.webp')))->toBeFalse();

    $this->artisan('images:webp')->expectsOutputToContain('2 dikonversi, 1 sudah ada')->assertSuccessful();
    expect(file_exists(public_path('image/article/a.jpg.webp')))->toBeTrue()
        ->and(file_exists(public_path('image/partner/b.png.webp')))->toBeTrue()
        ->and(filemtime($c.'.webp'))->toBe($mtime);
    expect(getimagesize(public_path('image/partner/b.png.webp'))[0])->toBe(640); // logo mitra dibatasi 640px

    $this->artisan('images:webp --folder=image/tidak-ada')->assertFailed();
});

// ---- terpasang pada alur unggah admin ---------------------------------------------------------------------

function adminUji(): User
{
    Role::findOrCreate('admin');
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    return $admin;
}

function unggahFoto(string $nama = 'foto.jpg'): UploadedFile
{
    $tmp = tempnam(sys_get_temp_dir(), 'foto');
    fotoUji($tmp);

    return new UploadedFile($tmp, $nama, 'image/jpeg', null, true);
}

test('unggah, ganti, dan hapus gambar artikel mengelola salinan WebP bersama aslinya', function () {
    $admin = adminUji();

    $this->actingAs($admin)->post(route('admin.article.store'), [
        'title' => 'Artikel Foto', 'content' => 'Isi', 'image' => unggahFoto(),
        'meta_title' => 'Judul SEO', 'meta_description' => 'Deskripsi SEO.', 'image_alt' => 'Peserta pelatihan',
    ])->assertSessionHasNoErrors();

    $artikel = Article::firstOrFail();
    $lama = public_path('image/article/'.$artikel->image);
    expect(file_exists($lama))->toBeTrue()->and(file_exists($lama.'.webp'))->toBeTrue()
        ->and($artikel->meta_title)->toBe('Judul SEO')
        ->and($artikel->image_alt)->toBe('Peserta pelatihan');

    $this->actingAs($admin)->put(route('admin.article.update', $artikel), [
        'title' => 'Artikel Foto', 'content' => 'Isi', 'created_at' => '2026-01-01 00:00:00', 'image' => unggahFoto('baru.jpg'),
    ])->assertSessionHasNoErrors();

    $artikel->refresh();
    $baru = public_path('image/article/'.$artikel->image);
    expect(file_exists($lama))->toBeFalse()->and(file_exists($lama.'.webp'))->toBeFalse()
        ->and(file_exists($baru.'.webp'))->toBeTrue();

    $this->actingAs($admin)->delete(route('admin.article.destroy', $artikel))->assertRedirect();
    expect(glob(public_path('image/article/*')))->toBe([]);
});

test('admin menyimpan dan memvalidasi field SEO artikel, portofolio, dan kategori', function () {
    $admin = adminUji();

    $this->actingAs($admin)->post(route('admin.article.store'), [
        'title' => 'X', 'content' => 'Y', 'image' => unggahFoto(), 'meta_title' => str_repeat('a', 61),
    ])->assertSessionHasErrors('meta_title');
    $this->actingAs($admin)->post(route('admin.article.store'), [
        'title' => 'X', 'content' => 'Y', 'image' => unggahFoto(), 'meta_description' => str_repeat('a', 161),
    ])->assertSessionHasErrors('meta_description');

    $this->actingAs($admin)->post(route('admin.portofolio.store'), [
        'title' => 'Porto SEO', 'content' => 'Isi', 'image' => unggahFoto(),
        'meta_title' => 'Meta Porto', 'meta_description' => 'Desk porto', 'image_alt' => 'Alt porto',
    ])->assertSessionHasNoErrors();
    expect(Portofolio::firstOrFail())->meta_title->toBe('Meta Porto')->image_alt->toBe('Alt porto');

    $this->actingAs($admin)->post(route('admin.categories.store'), [
        'name' => 'Kategori SEO', 'meta_title' => 'Meta Kat', 'meta_description' => 'Desk kat',
    ])->assertSessionHasNoErrors();
    expect(Category::where('slug', 'kategori-seo')->firstOrFail())->meta_title->toBe('Meta Kat')->meta_description->toBe('Desk kat');
});

test('alt gambar dan meta kosong dirender dengan fallback judul', function () {
    config(['seo.base_url' => 'https://trilogikaedutama.id']);
    $artikel = Article::create(['title' => 'Artikel Alt', 'content' => 'x', 'image' => 'a.jpg']);
    $dengan = Article::create(['title' => 'Artikel Alt Dua', 'content' => 'x', 'image' => 'a.jpg', 'image_alt' => 'Deskripsi gambar khusus']);

    $this->get("/article/{$artikel->slug}")->assertSee('alt="Artikel Alt"', false);
    $this->get("/article/{$dengan->slug}")->assertSee('alt="Deskripsi gambar khusus"', false);
});

// ---- batas aman: piksel, memori, setelah respons, perintah backfill --------------------------------------

/** PNG berkepala valid dengan ukuran piksel sebesar yang diminta tetapi hampir tanpa data (tidak pernah didecode). */
function pngRaksasa(string $path, int $lebar, int $tinggi): string
{
    $chunk = fn (string $type, string $data) => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    $png = "\x89PNG\r\n\x1a\n"
        .$chunk('IHDR', pack('NNCCCCC', $lebar, $tinggi, 8, 2, 0, 0, 0))
        .$chunk('IDAT', gzcompress("\0"))
        .$chunk('IEND', '')
        .str_repeat("\0", 30_000); // lolos batas ukuran berkas minimum
    file_put_contents($path, $png);

    return $path;
}

test('gambar di atas batas piksel dilewati tanpa didecode', function () {
    $raksasa = pngRaksasa(public_path('image/article/raksasa.png'), 5000, 4000); // 20 MP

    expect(ImageOptimizer::skipReason($raksasa))->toBe(ImageOptimizer::SKIP_TOO_MANY_PIXELS)
        ->and(ImageOptimizer::optimize($raksasa))->toBeNull()
        ->and(file_exists($raksasa.'.webp'))->toBeFalse();

    // 16 MP (4000x4000) persis di batas masih boleh; 4001x4000 tidak.
    expect(ImageOptimizer::skipReason(pngRaksasa(public_path('image/article/batas.png'), 4000, 4000)))->not->toBe(ImageOptimizer::SKIP_TOO_MANY_PIXELS)
        ->and(ImageOptimizer::skipReason(pngRaksasa(public_path('image/article/lewat.png'), 4001, 4000)))->toBe(ImageOptimizer::SKIP_TOO_MANY_PIXELS);
});

test('gambar dilewati bila sisa memori tidak cukup, dan normal bila cukup', function () {
    $foto = fotoUji(public_path('image/article/foto.jpg'));
    expect(ImageOptimizer::skipReason($foto))->toBeNull();

    $asli = ini_get('memory_limit');
    try {
        ini_set('memory_limit', (string) (memory_get_usage(true) + 10 * 1024 * 1024));

        expect(ImageOptimizer::skipReason($foto))->toBe(ImageOptimizer::SKIP_MEMORY)
            ->and(ImageOptimizer::optimize($foto))->toBeNull()
            ->and(file_exists($foto.'.webp'))->toBeFalse();
    } finally {
        ini_set('memory_limit', $asli);
    }
});

test('optimizeAfterResponse baru bekerja setelah respons, bukan saat dipanggil', function () {
    $foto = fotoUji(public_path('image/article/nanti.jpg'));

    ImageOptimizer::optimizeAfterResponse($foto);
    expect(file_exists($foto.'.webp'))->toBeFalse();

    $this->app->terminate(); // tahap sesudah respons terkirim
    expect(file_exists($foto.'.webp'))->toBeTrue();
});

test('images:webp melaporkan gambar raksasa dan tetap menyelesaikan berkas lain', function () {
    pngRaksasa(public_path('image/article/raksasa.png'), 6000, 5000);
    fotoUji(public_path('image/article/ok.jpg'));

    $this->artisan('images:webp')
        ->expectsOutputToContain('dilewati: image/article/raksasa.png (terlalu besar)')
        ->expectsOutputToContain('1 dikonversi')
        ->assertSuccessful();

    expect(file_exists(public_path('image/article/ok.jpg.webp')))->toBeTrue()
        ->and(file_exists(public_path('image/article/raksasa.png.webp')))->toBeFalse();
});
