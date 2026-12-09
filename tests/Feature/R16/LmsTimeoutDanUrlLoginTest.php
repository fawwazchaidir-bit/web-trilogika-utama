<?php

use App\Models\User;
use App\Services\LmsService;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;

/**
 * R16 (LMS): permintaan ke LMS harus punya timeout 15 detik (klik enroll admin tidak menggantung),
 * dan teks "Copy Semua" di halaman enrollment harus memuat URL LMS, bukan config('app.url').
 */
beforeEach(function () {
    config(['services.lms.url' => 'https://lms.example.test/api/v1', 'services.lms.api_key' => 'kunci-uji']);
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

test('R16: URL login LMS diturunkan dari asal LMS_API_URL', function (?string $apiUrl, ?string $diharapkan) {
    config(['services.lms.url' => $apiUrl]);

    expect((new LmsService)->loginUrl())->toBe($diharapkan);
})->with([
    'dengan path api' => ['https://lms.example.test/api/v1', 'https://lms.example.test'],
    'dengan garis miring akhir' => ['https://lms.example.test/api/v1/', 'https://lms.example.test'],
    'tanpa path' => ['https://lms.example.test', 'https://lms.example.test'],
    'dengan port' => ['http://localhost:8001/api', 'http://localhost:8001'],
    'kosong' => ['', null],
    'null' => [null, null],
    'bukan URL' => ['lms-saja', null],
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

test('R16: teks Copy Semua di halaman enrollment memakai URL LMS, bukan app.url', function () {
    config(['app.url' => 'https://web-utama.example.test']);

    $res = $this->actingAs(r16AdminHalamanEnrollment())
        ->withSession(['credentials' => ['email' => 'baru@example.test', 'password' => 'rahasia123']])
        ->get(route('admin.enrollment.index'))
        ->assertOk();

    $res->assertSee('lms.example.test', false);
    $res->assertDontSee('web-utama.example.test', false);
    $res->assertSee('Silakan login di: ', false);
});

test('R16: tanpa URL LMS, teks Copy Semua tidak memuat baris login dan tidak error', function () {
    config(['services.lms.url' => null, 'app.url' => 'https://web-utama.example.test']);

    $res = $this->actingAs(r16AdminHalamanEnrollment())
        ->withSession(['credentials' => ['email' => 'baru@example.test', 'password' => 'rahasia123']])
        ->get(route('admin.enrollment.index'))
        ->assertOk();

    $res->assertDontSee('web-utama.example.test', false);
    $res->assertSee('const loginUrl = null;', false);
});
