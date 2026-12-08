<?php

use App\Models\User;
use App\Support\GantiPasswordAktif;
use Illuminate\Auth\Events\OtherDeviceLogout;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Spatie\Permission\Models\Role;
use Tests\Support\PerambanSimulasi;

/**
 * Ganti password saat sedang login: sesi ini harus tetap hidup, sesi/cookie "remember" di perangkat lain harus putus.
 *
 * Semua tes memakai alur login NYATA lewat PerambanSimulasi (cookie + sesi di file, tiap request = proses baru),
 * bukan actingAs(): bug aslinya (admin ter-logout setelah ganti password di profil) tidak terlihat dengan actingAs.
 */
beforeEach(function () {
    foreach (['super-admin', 'admin', 'alumni', 'guest'] as $role) {
        Role::findOrCreate($role);
    }

    $this->folderSesi = PerambanSimulasi::siapkanSesiFile();
});

afterEach(function () {
    PerambanSimulasi::bersihkanSesiFile($this->folderSesi);
});

function gpsUser(string $peran): User
{
    $user = User::factory()->create(['name' => 'Pengguna '.$peran, 'password_set_at' => now()]);
    $user->assignRole($peran);

    return $user;
}

function gpsPasswordBaru(): string
{
    return 'Sandi-Aman-2026x';
}

function gpsPeramban(Tests\TestCase $uji): PerambanSimulasi
{
    return new PerambanSimulasi($uji);
}

/** Ganti password lewat form profil (PUT /password) atau form pengaturan alumni, persis seperti dikirim browser. */
function gpsGanti(PerambanSimulasi $peramban, string $jalur, string $passwordLama = 'password')
{
    $data = [
        'current_password' => $passwordLama,
        'password' => gpsPasswordBaru(),
        'password_confirmation' => gpsPasswordBaru(),
    ];

    return $jalur === 'profil'
        ? $peramban->put('/password', $data, '/profile')
        : $peramban->put(route('alumni.update-password', [], false), $data, route('alumni.settings', [], false));
}

dataset('jalur ganti password', [
    'admin lewat profil' => ['admin', 'admin.user.index', 'profil'],
    'super-admin lewat profil' => ['super-admin', 'admin.user.index', 'profil'],
    'alumni lewat profil' => ['alumni', 'alumni.settings', 'profil'],
    'alumni lewat pengaturan alumni' => ['alumni', 'alumni.settings', 'alumni'],
]);

// ---- sesi ini tetap hidup -----------------------------------------------------------------------------------------------

test('setelah ganti password, sesi perangkat ini tetap hidup di halaman berikutnya', function (string $peran, string $rute, string $jalur) {
    $user = gpsUser($peran);
    $halaman = route($rute, [], false);
    $a = gpsPeramban($this)->masuk($user, $halaman);

    gpsGanti($a, $jalur)->assertSessionHasNoErrors()->assertRedirect();

    expect(Hash::check(gpsPasswordBaru(), $user->fresh()->password))->toBeTrue();

    // Request-request berikutnya BUKAN redirect ke login
    $a->get($halaman)->assertOk();
    $a->get('/profile')->assertOk();
    $a->get($halaman)->assertOk();
})->with('jalur ganti password');

test('password_set_at terisi dan remember_token berganti setelah ganti password', function (string $peran, string $rute, string $jalur) {
    $user = gpsUser($peran);
    $user->forceFill(['password_set_at' => null, 'remember_token' => 'token-lama'])->save();
    $a = gpsPeramban($this)->masuk($user, route($rute, [], false));

    gpsGanti($a, $jalur)->assertSessionHasNoErrors();

    $user->refresh();
    expect($user->password_set_at)->not->toBeNull()
        ->and($user->remember_token)->not->toBe('token-lama');
})->with('jalur ganti password');

test('password saat ini salah: password tidak berubah dan sesi tetap hidup', function (string $peran, string $rute, string $jalur) {
    $user = gpsUser($peran);
    $halaman = route($rute, [], false);
    $a = gpsPeramban($this)->masuk($user, $halaman);
    $hashLama = $user->password;

    gpsGanti($a, $jalur, 'salah-total')->assertSessionHasErrors();

    expect($user->fresh()->password)->toBe($hashLama);
    $a->get($halaman)->assertOk();
})->with('jalur ganti password');

// ---- sesi lain terputus -------------------------------------------------------------------------------------------------

test('sesi di perangkat lain terputus pada request berikutnya setelah password diganti', function (string $peran, string $rute, string $jalur) {
    $user = gpsUser($peran);
    $halaman = route($rute, [], false);
    $a = gpsPeramban($this)->masuk($user, $halaman);
    $b = gpsPeramban($this)->masuk($user, $halaman);

    gpsGanti($a, $jalur)->assertSessionHasNoErrors();

    $b->get($halaman)->assertRedirect(route('login'));
    // dan tetap terputus (sesinya sudah dibuang), bukan sekali lalu lolos lagi
    $b->get($halaman)->assertRedirect(route('login'));
    $a->get($halaman)->assertOk();
})->with('jalur ganti password');

test('perangkat yang baru login dan belum membuka halaman terproteksi juga terputus setelah password diganti', function (string $peran, string $rute, string $jalur) {
    $user = gpsUser($peran);
    $halaman = route($rute, [], false);
    $a = gpsPeramban($this)->masuk($user, $halaman);

    // B login tetapi TIDAK mengikuti redirect: sesinya belum pernah lewat auth.session. Hash password harus sudah
    // dicatat saat login, bukan menunggu request terproteksi pertama (saat itu password sudah berganti dan hash
    // baru yang tercatat, sehingga sesi B lolos padahal dibuat dengan password lama).
    $b = gpsPeramban($this);
    $b->loginSaja($user)->assertSessionHas('password_hash_web', $user->fresh()->password);

    gpsGanti($a, $jalur)->assertSessionHasNoErrors();

    $b->get($halaman)->assertRedirect(route('login'));
    $b->get($halaman)->assertRedirect(route('login'));
    $a->get($halaman)->assertOk();
})->with('jalur ganti password');

test('perangkat baru login dengan remember me tanpa membuka halaman terproteksi juga terputus setelah password diganti', function (string $peran, string $rute, string $jalur) {
    $user = gpsUser($peran);
    $halaman = route($rute, [], false);
    $a = gpsPeramban($this)->masuk($user, $halaman, ingat: true);
    $b = gpsPeramban($this);
    $b->loginSaja($user, ingat: true);

    gpsGanti($a, $jalur)->assertSessionHasNoErrors();

    $b->get($halaman)->assertRedirect(route('login'));
    $a->get($halaman)->assertOk();
})->with('jalur ganti password');

test('login lewat cookie remember (sesi sudah kedaluwarsa) mencatat hash password di sesi barunya', function () {
    $user = gpsUser('admin');
    $halaman = route('admin.user.index', [], false);
    $a = gpsPeramban($this)->masuk($user, $halaman, ingat: true)->sesiBerakhir();

    // Sesi baru dibuat oleh cookie remember; tanpa login lewat form, hash di sesi harus tetap tercatat
    $a->get($halaman)->assertOk()->assertSessionHas('password_hash_web', $user->fresh()->password);
});

test('sesi basi tidak bisa memakai route ganti password walau sudah tahu password barunya', function (string $peran, string $rute) {
    $user = gpsUser($peran);
    $halaman = route($rute, [], false);
    $a = gpsPeramban($this)->masuk($user, $halaman);
    $b = gpsPeramban($this)->masuk($user, $halaman);

    gpsGanti($a, 'profil')->assertSessionHasNoErrors();
    $hashSetelahGanti = $user->fresh()->password;

    // Sesi B dibuat dengan password lama; password baru bisa saja bocor/dibagikan, sesi itu tetap tidak boleh bertindak
    $b->put('/password', [
        'current_password' => gpsPasswordBaru(),
        'password' => 'Sandi-Lain-2027y',
        'password_confirmation' => 'Sandi-Lain-2027y',
    ], '/profile')->assertRedirect(route('login'));

    expect($user->fresh()->password)->toBe($hashSetelahGanti);
})->with([
    'admin' => ['admin', 'admin.user.index'],
    'alumni' => ['alumni', 'alumni.settings'],
]);

// ---- remember me ---------------------------------------------------------------------------------------------------------

test('remember me: cookie perangkat ini tetap valid setelah ganti password', function (string $peran, string $rute, string $jalur) {
    $user = gpsUser($peran);
    $halaman = route($rute, [], false);
    $a = gpsPeramban($this)->masuk($user, $halaman, ingat: true);
    expect($a->punyaCookieIngat())->toBeTrue();
    $cookieLama = $a->cookieIngat();

    gpsGanti($a, $jalur)->assertSessionHasNoErrors();

    // Cookie dibuat ulang (hash password + token baru); tanpa itu pemilik akun terlempar begitu sesinya kedaluwarsa
    expect($a->cookieIngat())->not->toBeNull()->not->toBe($cookieLama);

    // Sesi berakhir (tutup peramban / kedaluwarsa), hanya cookie remember yang tersisa: harus tetap masuk
    $a->sesiBerakhir();
    $a->get($halaman)->assertOk();
    $a->get('/profile')->assertOk();
})->with('jalur ganti password');

test('remember me: perangkat lain yang hanya punya cookie remember lama ditolak', function (string $peran, string $rute, string $jalur) {
    $user = gpsUser($peran);
    $halaman = route($rute, [], false);
    $a = gpsPeramban($this)->masuk($user, $halaman, ingat: true);
    $b = gpsPeramban($this)->masuk($user, $halaman, ingat: true)->sesiBerakhir();
    expect($b->punyaCookieIngat())->toBeTrue();

    gpsGanti($a, $jalur)->assertSessionHasNoErrors();

    // Route tanpa auth.session (halaman login khusus tamu): cookie lama tidak boleh dikenali lagi karena
    // remember_token dirotasi. Kalau dikenali, B dianggap sudah login dan dialihkan ke dashboard.
    $b->get('/login')->assertOk();
    $b->get($halaman)->assertRedirect(route('login'));
})->with('jalur ganti password');

// ---- reset lewat link dari perangkat lain -------------------------------------------------------------------------------

test('reset lewat link di perangkat lain memutus sesi dan cookie remember pemilik akun', function (string $peran, string $rute) {
    $user = gpsUser($peran);
    $halaman = route($rute, [], false);
    $a = gpsPeramban($this)->masuk($user, $halaman, ingat: true);
    $aTanpaSesi = gpsPeramban($this)->masuk($user, $halaman, ingat: true)->sesiBerakhir();

    // Pihak lain (perangkat tanpa login) memakai link reset yang sah
    $token = Password::broker()->createToken($user);
    $pemakaiLink = gpsPeramban($this);
    $pemakaiLink->post('/reset-password', [
        'token' => $token, 'email' => $user->email,
        'password' => gpsPasswordBaru(), 'password_confirmation' => gpsPasswordBaru(),
    ])->assertSessionHasNoErrors()->assertRedirect(route('login'));

    expect(Hash::check(gpsPasswordBaru(), $user->fresh()->password))->toBeTrue();

    $a->get($halaman)->assertRedirect(route('login'));
    $aTanpaSesi->get($halaman)->assertRedirect(route('login'));
})->with([
    'admin' => ['admin', 'admin.user.index'],
    'alumni' => ['alumni', 'alumni.settings'],
]);

test('pengguna yang sedang login tidak bisa memakai form reset: route reset khusus tamu, password tidak berubah', function () {
    $user = gpsUser('admin');
    $a = gpsPeramban($this)->masuk($user, route('admin.user.index', [], false));
    $hashLama = $user->password;

    $token = Password::broker()->createToken($user);
    $a->post('/reset-password', [
        'token' => $token, 'email' => $user->email,
        'password' => gpsPasswordBaru(), 'password_confirmation' => gpsPasswordBaru(),
    ])->assertRedirect();

    expect($user->fresh()->password)->toBe($hashLama);
    $a->get(route('admin.user.index', [], false))->assertOk();
});

// ---- helper bersama -------------------------------------------------------------------------------------------------------

test('GantiPasswordAktif: simpan password baru, rotasi remember_token, perbarui hash di sesi, putus sesi lain', function () {
    Event::fake([OtherDeviceLogout::class]);
    $user = gpsUser('admin');
    $user->forceFill(['password_set_at' => null, 'remember_token' => 'token-lama'])->save();
    $hashLama = $user->password;

    $this->actingAs($user);
    $sesi = app('session')->driver();
    $sesi->put('password_hash_web', $hashLama);
    $request = Request::create('/password', 'PUT');
    $request->setLaravelSession($sesi);
    $request->setUserResolver(fn () => Auth::user());

    GantiPasswordAktif::terapkan($request, gpsPasswordBaru());

    $user->refresh();
    expect(Hash::check(gpsPasswordBaru(), $user->password))->toBeTrue()
        ->and($user->password)->not->toBe($hashLama)
        ->and($user->password_set_at)->not->toBeNull()
        ->and($user->remember_token)->not->toBe('token-lama')
        // Hash di sesi ini = hash terakhir di database (bukan hash sebelum logoutOtherDevices me-rehash)
        ->and($sesi->get('password_hash_web'))->toBe($user->password);
    Event::assertDispatched(OtherDeviceLogout::class);
});
