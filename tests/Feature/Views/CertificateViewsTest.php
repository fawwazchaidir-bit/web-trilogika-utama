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

it('GET /sertif-dummy menampilkan sertifikat contoh tanpa error', function () {
    $this->get('/sertif-dummy')
        ->assertOk()
        ->assertSee('SERTIFIKAT PELATIHAN');
});

it('GET /sertif-dummy aman diakses berulang dan setelah view sertifikat lain', function () {
    renderCertificate('certificates.sertif-preview');

    $this->get('/sertif-dummy')->assertOk();
    $this->get('/sertif-dummy')->assertOk();

    renderCertificate('certificates.sertif-kompetensi-preview');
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
