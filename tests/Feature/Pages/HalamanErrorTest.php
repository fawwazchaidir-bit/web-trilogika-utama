<?php

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * R9: halaman error 404/403/419/500 berbahasa Indonesia (gaya errors/429.blade.php) dengan tombol
 * kembali/muat ulang. Route uji sengaja didaftarkan di luar grup "web" (tanpa session/auth) untuk
 * membuktikan halaman error tidak bergantung pada session, login, atau layout yang butuh $errors.
 */
beforeEach(function () {
    // Di production APP_DEBUG=false; dengan debug menyala exception non-HTTP tampil sebagai halaman debug.
    config(['app.debug' => false]);
});

dataset('kode error', [
    '404' => [404, 'Halaman Tidak Ditemukan'],
    '403' => [403, 'Akses Ditolak'],
    '419' => [419, 'Halaman Kedaluwarsa'],
    '500' => [500, 'Terjadi Kesalahan pada Server'],
]);

test('R9: abort() menampilkan view error berbahasa Indonesia dengan tombol beranda', function (int $kode, string $judul) {
    Route::get('/uji-error/abort', fn () => abort($kode));

    $res = $this->get('/uji-error/abort')->assertStatus($kode);

    $res->assertSee('<html lang="id">', false)
        ->assertSee((string) $kode)
        ->assertSee($judul)
        ->assertSee('Kembali ke Beranda')
        ->assertSee('href="'.url('/').'"', false)
        // Teks bawaan Laravel (Inggris) tidak boleh muncul.
        ->assertDontSee('Not Found')
        ->assertDontSee('Forbidden')
        ->assertDontSee('Page Expired')
        ->assertDontSee('Server Error');
})->with('kode error');

test('R9: view error tidak bergantung pada layout, session, login, atau $errors', function (string $kode) {
    $isi = file_get_contents(resource_path("views/errors/{$kode}.blade.php"))
        .file_get_contents(resource_path('views/errors/dasar.blade.php'));

    expect($isi)->not->toContain('layouts.front')
        ->and($isi)->not->toContain('@auth')
        ->and($isi)->not->toContain('@guest')
        ->and($isi)->not->toContain('Auth::')
        ->and($isi)->not->toContain('auth()')
        ->and($isi)->not->toContain('$errors')
        ->and($isi)->not->toContain('csrf_token')
        ->and($isi)->not->toContain('session(')
        ->and($isi)->not->toContain('DB::');
})->with(['404', '403', '419', '500']);

test('R9: view error bisa dirender sendirian tanpa exception, session, atau login', function (int $kode, string $judul) {
    $html = view("errors.{$kode}")->render();

    expect($html)->toContain($judul)
        ->and($html)->toContain('Kembali ke Beranda');
})->with('kode error');

// ---- 404 --------------------------------------------------------------------------------------------

test('R9: URL yang tidak ada menampilkan halaman 404 Indonesia dengan tombol kembali', function () {
    $this->get('/halaman-yang-tidak-ada-sama-sekali')
        ->assertNotFound()
        ->assertSee('Halaman Tidak Ditemukan')
        ->assertSee('history.back()', false)
        ->assertDontSee('could not be found')
        ->assertDontSee('The route');
});

test('R9: 404 hasil route model binding tidak membocorkan nama model', function () {
    Route::get('/uji-error/model', fn () => throw (new ModelNotFoundException)->setModel(App\Models\Program::class, [5]));

    $this->get('/uji-error/model')
        ->assertNotFound()
        ->assertSee('Halaman Tidak Ditemukan')
        ->assertDontSee('No query results')
        ->assertDontSee('App\\Models');
});

test('R9: pesan 404 buatan aplikasi ditampilkan, termasuk di halaman bayar', function () {
    $this->get(route('pay.program', 'uuid-yang-tidak-ada'))
        ->assertNotFound()
        ->assertSee('Data pembayaran tidak ditemukan.');
});

test('R9: pesan abort kustom dalam HTML di-escape', function () {
    Route::get('/uji-error/xss', fn () => abort(404, '<script>alert(1)</script>'));

    $this->get('/uji-error/xss')
        ->assertNotFound()
        ->assertDontSee('<script>alert(1)</script>', false);
});

// ---- 403 --------------------------------------------------------------------------------------------

test('R9: 403 buatan aplikasi menampilkan pesannya, sedangkan pesan bawaan framework diganti teks Indonesia', function () {
    Route::get('/uji-error/kustom', fn () => abort(403, 'Sertifikat yang sudah terbit hanya dapat diubah oleh super-admin.'));
    Route::get('/uji-error/otorisasi', fn () => throw new AuthorizationException);
    Route::get('/uji-error/bawaan', fn () => abort(403, 'Forbidden'));

    $this->get('/uji-error/kustom')->assertForbidden()
        ->assertSee('Sertifikat yang sudah terbit hanya dapat diubah oleh super-admin.');

    $this->get('/uji-error/otorisasi')->assertForbidden()
        ->assertSee('Anda tidak memiliki izin untuk membuka halaman ini.')
        ->assertDontSee('This action is unauthorized');

    $this->get('/uji-error/bawaan')->assertForbidden()
        ->assertSee('Anda tidak memiliki izin untuk membuka halaman ini.');
});

test('R9: pengguna tanpa role yang membuka /admin melihat 403 Indonesia tanpa pesan Spatie', function () {
    Role::findOrCreate('admin');

    $this->actingAs(User::factory()->create())->get(route('admin.program.index'))
        ->assertForbidden()
        ->assertSee('Akses Ditolak')
        ->assertDontSee('right roles')
        ->assertDontSee('User does not have');
});

// ---- 419 --------------------------------------------------------------------------------------------

test('R9: token CSRF kedaluwarsa menampilkan 419 Indonesia dengan tombol muat ulang ke halaman asal', function () {
    // Di test, CSRF dilewati karena env "testing"; env diganti agar middleware benar-benar memeriksa token.
    $this->app['env'] = 'local';

    $res = $this->withHeader('referer', url('/login'))
        ->post('/login', ['email' => 'a@example.com', 'password' => 'rahasia'])
        ->assertStatus(419);

    $res->assertSee('Halaman Kedaluwarsa')
        ->assertSee('Muat Ulang Halaman')
        ->assertSee('href="'.url('/login').'"', false)
        ->assertDontSee('Page Expired')
        ->assertDontSee('CSRF');
});

test('R9: tombol muat ulang 419 tidak mengarah ke situs lain', function () {
    $this->app['env'] = 'local';

    $this->withHeader('referer', 'https://situs-jahat.example/halaman')
        ->post('/login', ['email' => 'a@example.com', 'password' => 'x'])
        ->assertStatus(419)
        ->assertDontSee('situs-jahat.example')
        ->assertSee('href="'.url('/').'"', false);

    $this->withHeader('referer', 'javascript:alert(1)')
        ->post('/login', ['email' => 'a@example.com', 'password' => 'x'])
        ->assertStatus(419)
        ->assertDontSee('javascript:alert(1)', false);
});

// ---- 500 --------------------------------------------------------------------------------------------

test('R9: error 500 dari exception tidak membocorkan detail teknis', function () {
    Route::get('/uji-error/meledak', fn () => throw new RuntimeException('SQLSTATE[HY000] [1045] Access denied for user "rahasia"@"10.0.0.5" di /var/www/app/Http/X.php'));

    $this->get('/uji-error/meledak')
        ->assertStatus(500)
        ->assertSee('Terjadi Kesalahan pada Server')
        ->assertSee('Muat Ulang')
        ->assertDontSee('SQLSTATE')
        ->assertDontSee('Access denied')
        ->assertDontSee('rahasia')
        ->assertDontSee('/var/www')
        ->assertDontSee('RuntimeException');
});

test('R9: abort(500, pesan) tidak menampilkan pesannya', function () {
    Route::get('/uji-error/abort500', fn () => abort(500, 'kunci-api-rahasia-123'));

    $this->get('/uji-error/abort500')
        ->assertStatus(500)
        ->assertDontSee('kunci-api-rahasia-123');
});

test('R9: error 500 pada permintaan non-GET menawarkan kembali, bukan muat ulang yang mengirim ulang form', function () {
    Route::post('/uji-error/post500', fn () => throw new RuntimeException('meledak'));

    $this->post('/uji-error/post500')
        ->assertStatus(500)
        ->assertSee('history.back()', false)
        ->assertDontSee('location.reload()', false);
});

test('R9: view 500 tidak menyentuh exception sama sekali', function () {
    $html = view('errors.500', ['exception' => new HttpException(500, 'SQLSTATE rahasia')])->render();

    expect($html)->not->toContain('SQLSTATE')->and($html)->not->toContain('rahasia');
});

test('R9: error 429 dan 503 yang sudah ada tidak berubah', function () {
    expect(view('errors.429', ['exception' => new HttpException(429, 'Tunggu.')])->render())
        ->toContain('Terlalu Banyak Permintaan');
});
