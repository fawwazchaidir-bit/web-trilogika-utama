<?php

use App\Support\CertificateImage;
use Tests\Support\CertificateViewData;

/*
 * Bug: view sertifikat mendeklarasikan fungsi global imgPath() di dalam Blade,
 * sehingga render kedua (view yang sama atau view sertifikat lain) dalam satu
 * proses memicu PHP Fatal "Cannot redeclare imgPath()".
 *
 * Catatan: Fatal error menghentikan seluruh proses PHPUnit, jadi pembuktian merah
 * dilakukan per-test (--filter) di proses terpisah.
 */

function renderCertificate(string $view, bool $isPdf = false): string
{
    return view($view, CertificateViewData::make($isPdf))->render();
}

it('merender view sertifikat dua kali berurutan tanpa fatal', function (string $view) {
    $pertama = renderCertificate($view);
    $kedua = renderCertificate($view);

    expect($pertama)->not->toBeEmpty()
        ->and($kedua)->toBe($pertama);
})->with(CertificateViewData::VIEWS);

it('merender view sertifikat mode PDF dua kali berurutan tanpa fatal', function (string $view) {
    $pertama = renderCertificate($view, true);
    $kedua = renderCertificate($view, true);

    expect($pertama)->not->toBeEmpty()
        ->and($kedua)->toBe($pertama);
})->with(CertificateViewData::VIEWS);

it('merender semua view sertifikat berurutan dalam satu proses', function () {
    foreach ([false, true, false] as $isPdf) {
        foreach (CertificateViewData::VIEWS as $view) {
            expect(renderCertificate($view, $isPdf))->toContain('Budi Santoso');
        }
    }
});

it('GET /sertif-dummy tidak lagi tersedia untuk guest (404)', function () {
    $this->get('/sertif-dummy')->assertNotFound();
});

it('GET /sertif-dummy tetap 404 untuk pengguna yang login', function () {
    $this->actingAs(\App\Models\User::factory()->create())
        ->get('/sertif-dummy')
        ->assertNotFound();
});

it('route bernama certificate.sertif-dummy sudah dihapus', function () {
    expect(\Illuminate\Support\Facades\Route::has('certificate.sertif-dummy'))->toBeFalse();
});

it('GET /contoh-sertifikat (contoh resmi) tetap dapat dibuka tanpa login', function () {
    $this->get('/contoh-sertifikat')->assertOk();
});

it('CertificateImage::path memakai asset() untuk tampilan web', function () {
    expect(CertificateImage::path('image/lpkk.png', false))->toBe(asset('image/lpkk.png'));
});

it('CertificateImage::path mengubah berkas ada menjadi data URI base64 untuk PDF', function () {
    $hasil = CertificateImage::path('image/lpkk.png', true);

    expect($hasil)->toStartWith('data:image/png;base64,')
        ->and(base64_decode(substr($hasil, strlen('data:image/png;base64,'))))
        ->toBe(file_get_contents(public_path('image/lpkk.png')));
});

it('CertificateImage::path mengembalikan string kosong untuk PDF bila berkas tidak ada', function () {
    expect(CertificateImage::path('image/tidak-ada.png', true))->toBe('');
});

/*
 * Bug: file_exists() bernilai true untuk direktori. Path seperti 'storage/'
 * (qr_code_path kosong) menunjuk ke direktori public/storage bila
 * `php artisan storage:link` sudah dijalankan, sehingga file_get_contents()
 * memberi warning (menjadi exception) pada mode PDF.
 */
function denganDirektoriPublik(string $nama, Closure $callback): void
{
    $path = public_path($nama);
    $dibuat = ! file_exists($path) && mkdir($path);

    try {
        $callback();
    } finally {
        if ($dibuat) {
            rmdir($path);
        }
    }
}

it('CertificateImage::path mengembalikan string kosong untuk PDF bila path berupa direktori', function () {
    denganDirektoriPublik('uji-direktori-sertifikat', function () {
        expect(CertificateImage::path('uji-direktori-sertifikat', true))->toBe('')
            ->and(CertificateImage::path('uji-direktori-sertifikat/', true))->toBe('');
    });
});

it('view sertifikat mode PDF aman walau public/storage ada dan QR kosong', function (string $view) {
    denganDirektoriPublik('storage', function () use ($view) {
        expect(renderCertificate($view, true))->toContain('Budi Santoso');
    });
})->with(CertificateViewData::VIEWS);

/*
 * Guard realpath(): berkas hanya dibaca bila berada di dalam public_path() atau
 * target symlink resmi (config filesystems.links, mis. public/storage).
 */
it('CertificateImage::path menolak path traversal keluar dari public_path()', function (string $path) {
    expect(file_exists(public_path($path)))->toBeTrue('berkas sasaran uji harus ada');

    expect(CertificateImage::path($path, true))->toBe('');
})->with([
    'naik satu level (composer.json)' => ['../composer.json'],
    'naik via subfolder' => ['image/../../composer.json'],
]);

it('CertificateImage::path mengembalikan string kosong untuk PDF bila path mengandung byte NUL', function () {
    expect(CertificateImage::path("image/lpkk.png\0../../.env", true))->toBe('')
        ->and(CertificateImage::path("\0", true))->toBe('');
});

it('CertificateImage::path menolak symlink di public yang menunjuk ke luar public_path()', function () {
    $outside = sys_get_temp_dir().'/cert-outside-'.uniqid();
    mkdir($outside);
    file_put_contents($outside.'/rahasia.png', 'RAHASIA');
    $link = public_path('uji-symlink-keluar');
    symlink($outside, $link);

    try {
        expect(CertificateImage::path('uji-symlink-keluar/rahasia.png', true))->toBe('');
    } finally {
        @unlink($link);
        @unlink($outside.'/rahasia.png');
        @rmdir($outside);
    }
});

it('CertificateImage::path tetap membaca berkas lewat symlink resmi di filesystems.links', function () {
    $target = sys_get_temp_dir().'/cert-link-target-'.uniqid();
    mkdir($target);
    file_put_contents($target.'/qr.png', 'ISI-QR');
    $link = public_path('uji-link-resmi');
    symlink($target, $link);
    config(['filesystems.links' => [$link => $target]]);

    try {
        $hasil = CertificateImage::path('uji-link-resmi/qr.png', true);

        expect($hasil)->toBe('data:image/png;base64,'.base64_encode('ISI-QR'));
    } finally {
        @unlink($link);
        @unlink($target.'/qr.png');
        @rmdir($target);
    }
});

it('CertificateImage::path tetap membaca berkas biasa di dalam public_path()', function () {
    expect(CertificateImage::path('image/certif/../lpkk.png', true))
        ->toStartWith('data:image/png;base64,');
});
