<?php

use App\Http\Middleware\NoIndex;
use App\Models\ESertif;
use App\Models\FbAds;
use App\Models\PesanProgram;
use App\Models\Peserta;
use App\Models\Program;
use App\Models\Surat;
use App\Models\User;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/** Data minimal untuk mengisi placeholder URL. */
function guardFixtures(): array
{
    Schema::disableForeignKeyConstraints();
    $program = Program::create(['title' => 'Program Uji', 'slug' => 'program-uji', 'link' => 'program-uji', 'harga' => 1000000,
        'content' => 'c', 'image' => 'i.jpg', 'status' => 'active']);
    $order = PesanProgram::create(['nama' => 'Peserta Uji', 'email' => 'p@gmail.com', 'no_hp' => '081234567890', 'tempat_lahir' => 'Yogyakarta',
        'tgl_lahir' => '1995-01-01', 'jenis_kelamin' => 'L', 'profesi' => 'Guru', 'instansi' => 'SMA 1', 'alamat_ktp' => 'Jl. KTP',
        'alamat_domisili' => 'Jl. Domisili', 'pendidikan' => 'S1', 'nama_sekolah' => 'UGM', 'id_program' => $program->id, 'payment_method' => 'bank_transfer']);
    $skema = \App\Models\Schema::create(['jenis' => 'x', 'nomor' => '1', 'judul' => 'Skema Uji', 'status' => 'active']);
    $peserta = Peserta::create(['nama' => 'Budi', 'nik' => '3471000000000001', 'alamat' => 'Jl. Uji']);
    $sertif = ESertif::create(['peserta_id' => $peserta->id, 'program_id' => $program->id, 'schema_id' => $skema->id, 'no_sertifikat' => 'No. 001',
        'tanggal_terbit' => '2026-01-15', 'uuid' => (string) Str::uuid(), 'status' => 'published']);
    $surat = Surat::create(['nomor_surat' => '001/X', 'tipe' => 'external', 'perihal' => 'Uji', 'tanggal_surat' => '2026-01-01', 'tujuan_nama' => 'A',
        'isi_surat' => 'isi', 'penandatangan_nama' => 'B', 'penandatangan_jabatan' => 'C', 'uuid' => (string) Str::uuid(), 'status' => 'published',
        'created_by' => User::factory()->create()->id]);
    FbAds::create(['title' => 'Iklan', 'price' => 1, 'link' => 'iklan-uji', 'image' => 'i.jpg', 'pixels' => '123456789012345']);

    return [
        '{order}' => $order->uuid, '{sertif}' => $sertif->uuid, '{surat}' => $surat->uuid, '{tak-dikenal}' => (string) Str::uuid(),
    ];
}

// method, URL, role pengguna (null = tamu), status yang diharapkan
dataset('rute sensitif', [
    'pay-program valid' => ['GET', '/pay-program/{order}', null, 200],
    'pay-program uuid tak dikenal' => ['GET', '/pay-program/{tak-dikenal}', null, 404],
    'pay-success valid' => ['POST', '/pay-success/{order}', null, 200],
    'sertifikat search' => ['GET', '/sertifikat/search', null, 200],
    'sertifikat scanner' => ['GET', '/sertifikat/scanner', null, 200],
    'sertifikat validasi valid' => ['GET', '/sertifikat/validasi/{sertif}', null, 200],
    'sertifikat validasi tak dikenal' => ['GET', '/sertifikat/validasi/{tak-dikenal}', null, 200],
    'api sertifikat valid' => ['GET', '/api/sertifikat/validate/{sertif}', null, 200],
    'api sertifikat tak dikenal' => ['GET', '/api/sertifikat/validate/{tak-dikenal}', null, 404],
    'surat verify valid' => ['GET', '/surat/verify/{surat}', null, 200],
    'surat verify tak dikenal' => ['GET', '/surat/verify/{tak-dikenal}', null, 200],
    'surat verify render tak dikenal' => ['GET', '/surat/verify/{tak-dikenal}/render', null, 404],
    'api surat valid' => ['GET', '/api/surat/verify/{surat}', null, 200],
    'alumni dashboard (alumni)' => ['GET', '/alumni', 'alumni', 200],
    'alumni settings (alumni)' => ['GET', '/alumni/settings', 'alumni', 200],
    'alumni dashboard (non-alumni)' => ['GET', '/alumni', 'guest', 403],
    'alumni update-password gagal validasi' => ['PUT', '/alumni/update-password', 'alumni', 302],
    'meta landing' => ['GET', '/meta/iklan-uji', null, 200],
    'meta landing tak dikenal' => ['GET', '/meta/tidak-ada', null, 404],
    'meta sukses validasi gagal' => ['POST', '/meta/sukses', null, 302],
    'daftar' => ['GET', '/daftar/program-uji', null, 200],
    'pesan-program store gagal validasi' => ['POST', '/pesan-program/store', null, 302],
    'payment-method' => ['GET', '/payment-method', null, 200],
    'dashboard' => ['GET', '/dashboard', 'guest', 200],
    'profile' => ['GET', '/profile', 'guest', 200],
    'admin (admin)' => ['GET', '/admin/program', 'admin', 200],
    'admin (non-admin)' => ['GET', '/admin/program', 'guest', 403],
    'login' => ['GET', '/login', null, 200],
    'register' => ['GET', '/register', null, 200],
    'forgot-password' => ['GET', '/forgot-password', null, 200],
    'reset-password' => ['GET', '/reset-password/abc', null, 200],
    'verify-email' => ['GET', '/verify-email', 'unverified', 200],
    'auth google' => ['GET', '/auth/google', null, 302],
    // Respons yang dibuat middleware lain (redirect login, 404 binding, API): dulu tanpa header karena
    // urutan prioritas middleware menempatkan NoIndex di dalamnya; kini NoIndex ada di paling luar.
    'alumni tamu (redirect login)' => ['GET', '/alumni', null, 302],
    'dashboard tamu (redirect login)' => ['GET', '/dashboard', null, 302],
    'profile tamu (redirect login)' => ['GET', '/profile', null, 302],
    'admin tamu (redirect login)' => ['GET', '/admin/program', null, 302],
    'admin edit id tak ada (404 binding)' => ['GET', '/admin/program/999999/edit', 'admin', 404],
    'pay-success tak dikenal (404 binding)' => ['POST', '/pay-success/{tak-dikenal}', null, 404],
    'api user tamu' => ['GET', '/api/user', null, 302],
    'api lms validasi sertifikat tak dikenal' => ['GET', '/api/lms/certificates/validate/{tak-dikenal}', null, 404],
]);

test('halaman sensitif dan akun selalu mengirim X-Robots-Tag noindex', function (string $method, string $url, ?string $role, int $status) {
    foreach (['admin', 'super-admin', 'guest', 'alumni'] as $r) {
        Role::findOrCreate($r);
    }
    $url = strtr($url, guardFixtures());

    if ($role) {
        $user = $role === 'unverified' ? User::factory()->unverified()->create() : User::factory()->create();
        $user->assignRole($role === 'unverified' ? 'guest' : $role);
        $this->actingAs($user);
    }

    $res = $this->call($method, $url);

    expect($res->getStatusCode())->toBe($status, "$method $url");
    $res->assertHeader('X-Robots-Tag', 'noindex, nofollow');
})->with('rute sensitif');

test('429 (throttle) pada halaman noindex juga membawa X-Robots-Tag', function () {
    $url = '/pay-success/'.Str::uuid();

    foreach (range(1, 20) as $i) {
        $this->post($url)->assertStatus(404);
    }

    $this->post($url)->assertStatus(429)->assertHeader('X-Robots-Tag', 'noindex, nofollow');
});

test('struktur: setiap rute auth atau berpola privat memuat middleware noindex', function () {
    $privat = '#^(pay-|sertifikat/|api/sertifikat/|api/surat/|api/lms/certificates/validate|surat/verify|alumni|admin|dashboard|profile|meta/|daftar/|pesan-program|payment-method|auth/|login|register|forgot-password|reset-password|verify-email|confirm-password|password|logout|apl-01|from-app|form-app|bukti-persyaratan|daftar-sertifikasi|show-sertifikasi|regence|district|village)#';
    $pengecualian = [ // server-to-server / framework; JSON dengan API key atau webhook bertanda tangan, bukan halaman
        'api/peserta/*', 'api/lms/certificates', 'api/lms/certificates/by-email', 'api/webhooks/*', 'api/payments/*',
        'sanctum/csrf-cookie', '_debugbar/*', '_ignition/*',
    ];

    $router = app('router');
    $kurang = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        $uri = ltrim($route->uri(), '/');
        if (Str::is($pengecualian, $uri)) {
            continue;
        }
        $mw = array_map(fn ($m) => is_string($m) ? Str::before($m, ':') : '', $router->gatherRouteMiddleware($route));
        $pakaiAuth = (bool) array_filter($mw, fn ($m) => $m !== '' && class_exists($m) && is_subclass_of($m, AuthenticatesRequests::class));

        if (($pakaiAuth || preg_match($privat, $uri)) && ! in_array(NoIndex::class, $mw, true)) {
            $kurang[] = implode('|', array_diff($route->methods(), ['HEAD'])).' /'.$uri;
        }
    }

    expect($kurang)->toBe([]);
});

test('struktur: detektor menangkap rute auth baru tanpa noindex (uji detektor)', function () {
    Route::middleware(['web', 'auth'])->get('/uji-privat-baru', fn () => 'x');
    $router = app('router');
    $route = Route::getRoutes()->match(\Illuminate\Http\Request::create('/uji-privat-baru'));
    $mw = array_map(fn ($m) => is_string($m) ? Str::before($m, ':') : '', $router->gatherRouteMiddleware($route));
    expect(in_array(NoIndex::class, $mw, true))->toBeFalse()
        ->and((bool) array_filter($mw, fn ($m) => $m !== '' && class_exists($m) && is_subclass_of($m, AuthenticatesRequests::class)))->toBeTrue();
});
