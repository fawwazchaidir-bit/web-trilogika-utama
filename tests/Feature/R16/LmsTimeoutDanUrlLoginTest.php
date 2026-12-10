<?php

use App\Models\User;
use App\Services\LmsService;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;

/**
 * R16 (LMS): permintaan ke LMS harus punya timeout 15 detik (klik enroll admin tidak menggantung),
 * dan alamat login di halaman enrollment (kartu info dan pesan "Copy Pesan untuk Peserta") harus menunjuk ke halaman
 * login LMS (/login), bukan config('app.url').
 */
beforeEach(function () {
    config(['services.lms.url' => 'https://lms.example.test/api/v1', 'services.lms.api_key' => 'kunci-uji', 'services.lms.login_url' => null]);
});

/** Catat opsi `timeout` yang dipakai tiap permintaan HTTP ke LMS. */
function r16CatatTimeout(array &$timeouts, mixed $balasan = ['ok' => true]): void
{
    Http::fake(function ($request, $options) use (&$timeouts, $balasan) {
        $timeouts[] = $options['timeout'] ?? null;

        return Http::response($balasan, 200);
    });
}

test('R16: enrollUser ke LMS memakai timeout 15 detik', function () {
    $timeouts = [];
    r16CatatTimeout($timeouts);

    $hasil = (new LmsService)->enrollUser(['name' => 'Budi', 'email' => 'budi@example.test', 'lms_course_id' => 7]);

    expect($hasil['success'])->toBeTrue()->and($timeouts)->toBe([15]);
});

test('R16: resetPassword ke LMS memakai timeout 15 detik', function () {
    $timeouts = [];
    r16CatatTimeout($timeouts);

    (new LmsService)->resetPassword('budi@example.test');

    expect($timeouts)->toBe([15]);
});

test('R16: getCourses ke LMS memakai timeout 15 detik', function () {
    $timeouts = [];
    r16CatatTimeout($timeouts, []);

    (new LmsService)->getCourses();

    expect($timeouts)->toBe([15]);
});

test('R16: URL login LMS = {asal LMS_API_URL}/login, atau LMS_LOGIN_URL bila terisi dan berupa URL', function (?string $apiUrl, ?string $loginUrl, ?string $diharapkan) {
    config(['services.lms.url' => $apiUrl, 'services.lms.login_url' => $loginUrl]);

    expect((new LmsService)->loginUrl())->toBe($diharapkan);

    // Semua hasil non-null adalah halaman login, bukan asal domain (landing page LMS)
    if ($diharapkan !== null && $loginUrl === null) {
        expect($diharapkan)->toEndWith('/login');
    }
})->with([
    'dengan path api' => ['https://lms.example.test/api/v1', null, 'https://lms.example.test/login'],
    'dengan garis miring akhir' => ['https://lms.example.test/api/v1/', null, 'https://lms.example.test/login'],
    'tanpa path' => ['https://lms.example.test', null, 'https://lms.example.test/login'],
    'dengan port' => ['http://localhost:8001/api', null, 'http://localhost:8001/login'],
    'kosong' => ['', null, null],
    'null' => [null, null, null],
    'bukan URL' => ['lms-saja', null, null],
    'LMS_LOGIN_URL terisi dipakai apa adanya' => ['https://lms.example.test/api/v1', 'https://belajar.example.test/masuk', 'https://belajar.example.test/masuk'],
    'LMS_LOGIN_URL terisi, garis miring akhir dibuang' => ['https://lms.example.test/api/v1', 'https://belajar.example.test/masuk/', 'https://belajar.example.test/masuk'],
    'LMS_LOGIN_URL terisi walau LMS_API_URL kosong' => [null, 'https://belajar.example.test/login', 'https://belajar.example.test/login'],
    'LMS_LOGIN_URL berisi teks bukan URL jatuh ke turunan' => ['https://lms.example.test/api/v1', 'bukan url', 'https://lms.example.test/login'],
    'LMS_LOGIN_URL tanpa skema jatuh ke turunan' => ['https://lms.example.test/api/v1', 'belajar.example.test/login', 'https://lms.example.test/login'],
    'LMS_LOGIN_URL kosong jatuh ke turunan' => ['https://lms.example.test/api/v1', '', 'https://lms.example.test/login'],
]);

function r16AdminHalamanEnrollment(): User
{
    foreach (['super-admin', 'admin', 'guest', 'alumni'] as $nama) {
        Role::findOrCreate($nama);
    }
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    return $admin;
}

test('R16: kartu alamat login di halaman enrollment memakai URL login LMS, bukan app.url', function () {
    config(['app.url' => 'https://web-utama.example.test']);

    $res = $this->actingAs(r16AdminHalamanEnrollment())
        ->get(route('admin.enrollment.index'))
        ->assertOk();

    $res->assertSee('Alamat login LMS untuk peserta', false);
    $res->assertSee('https://lms.example.test/login', false);
    $res->assertDontSee('web-utama.example.test', false);
    $res->assertDontSee('Copy Semua', false);
});

test('R16: tanpa URL LMS, kartu alamat login tidak tampil dan halaman tidak error', function () {
    config(['services.lms.url' => null, 'app.url' => 'https://web-utama.example.test']);

    $res = $this->actingAs(r16AdminHalamanEnrollment())
        ->get(route('admin.enrollment.index'))
        ->assertOk();

    $res->assertDontSee('web-utama.example.test', false);
    $res->assertDontSee('Alamat login LMS untuk peserta', false);
});
