<?php

use App\Models\User;
use App\Services\LmsService;
use Spatie\Permission\Models\Role;

/**
 * T-2: alamat login peserta LMS = LMS_LOGIN_URL bila terisi dan berupa URL http/https yang punya host; selain itu
 * {asal LMS_API_URL}/login (halaman "/" LMS adalah landing page). Nilai berbahaya atau tak sah dianggap kosong.
 */
test('loginUrl: LMS_LOGIN_URL dipakai bila sah, selain itu diturunkan dari LMS_API_URL', function (?string $apiUrl, mixed $loginUrl, ?string $diharapkan) {
    config(['services.lms.url' => $apiUrl, 'services.lms.login_url' => $loginUrl]);

    expect((new LmsService)->loginUrl())->toBe($diharapkan);
})->with([
    // LMS_LOGIN_URL sah: dipakai apa adanya (garis miring akhir dibuang)
    'login_url sah' => ['https://lms.example.test/api/v1', 'https://belajar.example.test/masuk', 'https://belajar.example.test/masuk'],
    'login_url sah dengan port' => ['https://lms.example.test/api/v1', 'http://localhost:8001/auth/login', 'http://localhost:8001/auth/login'],
    'login_url sah dengan garis miring akhir' => ['https://lms.example.test/api/v1', 'https://belajar.example.test/masuk/', 'https://belajar.example.test/masuk'],
    'login_url sah dengan query dipertahankan' => ['https://lms.example.test/api/v1', 'https://belajar.example.test/masuk?next=/', 'https://belajar.example.test/masuk?next=/'],
    'login_url sah, spasi di tepi dipangkas' => ['https://lms.example.test/api/v1', "  https://belajar.example.test/masuk \n", 'https://belajar.example.test/masuk'],
    'login_url sah, skema huruf besar' => ['https://lms.example.test/api/v1', 'HTTPS://belajar.example.test/masuk', 'HTTPS://belajar.example.test/masuk'],
    'login_url sah walau LMS_API_URL kosong' => [null, 'https://belajar.example.test/masuk', 'https://belajar.example.test/masuk'],

    // LMS_LOGIN_URL kosong atau tidak sah: dianggap kosong, jatuh ke turunan dari LMS_API_URL
    'login_url null' => ['https://lms.example.test/api/v1', null, 'https://lms.example.test/login'],
    'login_url kosong' => ['https://lms.example.test/api/v1', '', 'https://lms.example.test/login'],
    'login_url hanya spasi' => ['https://lms.example.test/api/v1', '   ', 'https://lms.example.test/login'],
    'login_url teks biasa' => ['https://lms.example.test/api/v1', 'bukan url', 'https://lms.example.test/login'],
    'login_url tanpa skema' => ['https://lms.example.test/api/v1', 'belajar.example.test/login', 'https://lms.example.test/login'],
    'login_url skema relatif' => ['https://lms.example.test/api/v1', '//belajar.example.test/login', 'https://lms.example.test/login'],
    'login_url javascript:' => ['https://lms.example.test/api/v1', 'javascript:alert(document.cookie)', 'https://lms.example.test/login'],
    'login_url JavaScript: huruf campur' => ['https://lms.example.test/api/v1', 'JaVaScRiPt://belajar.example.test/%0Aalert(1)', 'https://lms.example.test/login'],
    'login_url data:' => ['https://lms.example.test/api/v1', 'data:text/html,<script>alert(1)</script>', 'https://lms.example.test/login'],
    'login_url ftp' => ['https://lms.example.test/api/v1', 'ftp://belajar.example.test/login', 'https://lms.example.test/login'],
    'login_url tanpa host' => ['https://lms.example.test/api/v1', 'https:///login', 'https://lms.example.test/login'],
    'login_url hanya skema' => ['https://lms.example.test/api/v1', 'https://', 'https://lms.example.test/login'],
    'login_url berisi spasi di tengah' => ['https://lms.example.test/api/v1', 'https://belajar.example.test/log in', 'https://lms.example.test/login'],
    'login_url berisi baris baru di tengah' => ['https://lms.example.test/api/v1', "https://belajar.example.test/login\nhttps://jahat.example", 'https://lms.example.test/login'],
    'login_url berisi kutip' => ['https://lms.example.test/api/v1', 'https://belajar.example.test/login"onmouseover="alert(1)', 'https://lms.example.test/login'],
    'login_url berisi tanda lebih kecil' => ['https://lms.example.test/api/v1', 'https://belajar.example.test/<script>', 'https://lms.example.test/login'],
    'login_url berisi user:password@' => ['https://lms.example.test/api/v1', 'https://admin:rahasia@belajar.example.test/login', 'https://lms.example.test/login'],
    'login_url bukan teks' => ['https://lms.example.test/api/v1', ['https://belajar.example.test/login'], 'https://lms.example.test/login'],

    // Turunan dari LMS_API_URL
    'turunan dengan path api' => ['https://lms.example.test/api/v1', null, 'https://lms.example.test/login'],
    'turunan dengan garis miring akhir' => ['https://lms.example.test/api/v1/', null, 'https://lms.example.test/login'],
    'turunan tanpa path' => ['https://lms.example.test', null, 'https://lms.example.test/login'],
    'turunan dengan port' => ['http://localhost:8001/api', null, 'http://localhost:8001/login'],
    'turunan, API URL kosong' => ['', null, null],
    'turunan, API URL null' => [null, null, null],
    'turunan, API URL bukan URL' => ['lms-saja', null, null],
    'turunan, API URL javascript:' => ['javascript:alert(1)', null, null],
    'turunan, API URL tanpa host' => ['https:///api', null, null],
    'turunan, API URL ftp' => ['ftp://lms.example.test/api', null, null],
    'turunan, kedua nilai tak sah' => ['bukan url', 'javascript:alert(1)', null],
]);

function loginUrlLmsAdmin(): User
{
    foreach (['super-admin', 'admin', 'guest', 'alumni'] as $nama) {
        Role::findOrCreate($nama);
    }
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    return $admin;
}

test('halaman enrollment tidak pernah memuat skema berbahaya dari LMS_LOGIN_URL', function () {
    config([
        'services.lms.url' => 'https://lms.example.test/api/v1',
        'services.lms.login_url' => 'javascript:alert(document.cookie)',
        'app.url' => 'https://web-utama.example.test',
    ]);

    $res = test()->actingAs(loginUrlLmsAdmin())->get(route('admin.enrollment.index'))->assertOk();

    // Jatuh ke turunan yang aman; tidak ada jejak javascript: di halaman
    $res->assertSee('<code>https://lms.example.test/login</code>', false);
    $res->assertDontSee('javascript:alert', false);
    $res->assertDontSee('web-utama.example.test', false);
});

test('halaman enrollment memakai LMS_LOGIN_URL yang sah di kartu info', function () {
    config(['services.lms.url' => 'https://lms.example.test/api/v1', 'services.lms.login_url' => 'https://belajar.example.test/masuk']);

    $res = test()->actingAs(loginUrlLmsAdmin())->get(route('admin.enrollment.index'))->assertOk();

    $res->assertSee('<code>https://belajar.example.test/masuk</code>', false);
    $res->assertDontSee('lms.example.test/login', false);
});

test('tanpa URL login yang sah, kartu info tidak tampil dan halaman tetap terbuka', function () {
    config(['services.lms.url' => '', 'services.lms.login_url' => 'bukan url']);

    $res = test()->actingAs(loginUrlLmsAdmin())->get(route('admin.enrollment.index'))->assertOk();

    $res->assertDontSee('Alamat login LMS untuk peserta', false);
});

test('config services.lms.login_url membaca LMS_LOGIN_URL dan .env.example mendaftarkannya', function () {
    $config = file_get_contents(config_path('services.php'));
    $env = file_get_contents(base_path('.env.example'));

    expect($config)->toContain("'login_url' => env('LMS_LOGIN_URL')")
        ->and($env)->toMatch('/^LMS_LOGIN_URL=$/m');
});
