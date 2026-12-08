<?php

use App\Models\User;
use App\Notifications\AdminInvitation;
use App\Support\AdminInvitations;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;

/**
 * PR-B (perbaikan): link undangan HARUS mati begitu password akun ditetapkan lewat jalur apa pun.
 *
 * Sebelumnya token undangan (24 jam) hanya terhapus bila admin memakai link undangan itu sendiri. Bila admin
 * mengatur password lewat Lupa Password, halaman profil, link reset dari super-admin, atau tinker, token tetap
 * hidup dan pemegang link (email yang diteruskan, link hasil "Salin link undangan", log email) bisa menimpa
 * password admin tersebut.
 *
 * Berkas ini berdiri sendiri (helper berawalan "undangan") supaya tidak bergantung pada urutan muat KelolaAdminTest.
 */
beforeEach(function () {
    foreach (['super-admin', 'admin', 'alumni', 'guest'] as $role) {
        Role::findOrCreate($role);
    }

    $this->super = User::factory()->create(['name' => 'Super Satu']);
    $this->super->assignRole('super-admin');
});

const SANDI_ADMIN = 'Sandi-Admin-4417qW';
const SANDI_PENYUSUP = 'Sandi-Penyusup-8830zK';

/**
 * Staf yang diundang tetapi belum aktivasi. Password awalnya DIKETAHUI ('password' dari factory) supaya jalur
 * "ganti password di profil" bisa diuji; password_set_at kosong seperti akun hasil undangan.
 */
function undanganAdminBelumAktif(string $role = 'admin'): User
{
    $user = User::factory()->create();
    $user->assignRole($role);
    $user->forceFill(['password_set_at' => null])->save(); // tidak menyentuh password, jadi bukan pemicu pencabutan

    return $user->fresh();
}

/** Pecah URL set-password menjadi data form (token, email, invite). */
function undanganData(string $url): array
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return [
        'token' => basename((string) parse_url($url, PHP_URL_PATH)),
        'email' => $query['email'] ?? null,
        'invite' => $query['invite'] ?? null,
    ];
}

function undanganTokenAda(string $email): bool
{
    return DB::table('admin_invitation_tokens')->where('email', $email)->exists();
}

/** Pemegang link lama (tamu, tanpa sesi) mencoba menimpa password lewat form undangan. */
function pakaiUndanganLama(array $data, string $password = SANDI_PENYUSUP)
{
    auth()->forgetGuards();

    return test()->post('/reset-password', $data + ['password' => $password, 'password_confirmation' => $password]);
}

/** Tolakan harus berupa balasan token-tidak-valid yang generik, dan password tidak boleh berubah. */
function expectUndanganDitolak($respons, User $user, string $passwordSekarang): void
{
    $respons->assertSessionHasErrors(['email' => __(Password::INVALID_TOKEN)]);

    $user->refresh();
    expect(Hash::check($passwordSekarang, $user->password))->toBeTrue()
        ->and(Hash::check(SANDI_PENYUSUP, $user->password))->toBeFalse();
}

/** Tangkap token lupa-password (broker `users`) yang dikirim ke user. */
function undanganTokenLupaPassword(User $user): string
{
    $token = null;
    Notification::assertSentTo($user, ResetPassword::class, function ($n) use (&$token) {
        $token = $n->token;

        return true;
    });

    return $token;
}

/** Semua URL tombol (reset-password) pada email yang terkirim ke alamat ini lewat transport `array`, urut kirim. */
function undanganEmailTerkirim(string $email): array
{
    return app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()
        ->map(fn ($m) => $m->getOriginalMessage())
        ->filter(fn ($e) => collect($e->getTo())->contains(fn ($a) => $a->getAddress() === $email))
        ->map(function ($e) {
            preg_match('/href="([^"]*reset-password[^"]*)"/', (string) $e->getHtmlBody(), $cocok);

            return isset($cocok[1]) ? html_entity_decode($cocok[1]) : null;
        })
        ->filter()
        ->values()
        ->all();
}

// ---- tiap jalur pengaturan password mematikan undangan --------------------------------------------------

test('(a) admin memakai Lupa Password: link undangan lama mati dan tidak bisa menimpa password', function () {
    Notification::fake();

    $this->actingAs($this->super)->post(route('admin.user.store'), [
        'name' => 'Admin Baru', 'email' => 'baru@example.test', 'role' => 'admin',
    ])->assertSessionHasNoErrors();
    $admin = User::where('email', 'baru@example.test')->firstOrFail();
    $undangan = undanganData(AdminInvitations::createUrl($admin)); // link yang bisa bocor (email diteruskan / salin link)

    // Admin mengabaikan undangan dan memakai Lupa Password
    auth()->forgetGuards();
    $this->post('/forgot-password', ['email' => $admin->email]);
    $this->post('/reset-password', [
        'token' => undanganTokenLupaPassword($admin), 'email' => $admin->email,
        'password' => SANDI_ADMIN, 'password_confirmation' => SANDI_ADMIN,
    ])->assertSessionHasNoErrors()->assertRedirect(route('login'));

    expect(undanganTokenAda($admin->email))->toBeFalse();
    expectUndanganDitolak(pakaiUndanganLama($undangan), $admin, SANDI_ADMIN);
});

test('(b) admin mengganti password di halaman profil: link undangan lama mati', function () {
    $admin = undanganAdminBelumAktif();
    $undangan = undanganData(AdminInvitations::createUrl($admin));
    expect(undanganTokenAda($admin->email))->toBeTrue();

    $this->actingAs($admin)->put('/password', [
        'current_password' => 'password',
        'password' => SANDI_ADMIN, 'password_confirmation' => SANDI_ADMIN,
    ])->assertSessionHasNoErrors();

    expect(undanganTokenAda($admin->email))->toBeFalse();
    expectUndanganDitolak(pakaiUndanganLama($undangan), $admin, SANDI_ADMIN);
});

test('(c) super-admin mengirim link reset dan admin memakainya: link undangan lama mati', function () {
    Notification::fake();
    $admin = undanganAdminBelumAktif();
    $undangan = undanganData(AdminInvitations::createUrl($admin));

    // Yang dilakukan "kirim link reset" super-admin: sendResetLink pada broker `users`
    expect(Password::sendResetLink(['email' => $admin->email]))->toBe(Password::RESET_LINK_SENT);

    auth()->forgetGuards();
    $this->post('/reset-password', [
        'token' => undanganTokenLupaPassword($admin), 'email' => $admin->email,
        'password' => SANDI_ADMIN, 'password_confirmation' => SANDI_ADMIN,
    ])->assertSessionHasNoErrors();

    expect(undanganTokenAda($admin->email))->toBeFalse();
    expectUndanganDitolak(pakaiUndanganLama($undangan), $admin, SANDI_ADMIN);
});

test('(d) password diubah langsung lewat model (tinker, command, controller lain): link undangan lama mati', function (Closure $ubah) {
    $admin = undanganAdminBelumAktif();
    $undangan = undanganData(AdminInvitations::createUrl($admin));

    $ubah($admin);

    expect(undanganTokenAda($admin->email))->toBeFalse()
        ->and($admin->fresh()->password_set_at)->not->toBeNull()
        ->and($admin->fresh()->isAwaitingActivation())->toBeFalse();
    expectUndanganDitolak(pakaiUndanganLama($undangan), $admin, SANDI_ADMIN);
})->with([
    'forceFill->save (tinker)' => [fn (User $u) => $u->forceFill(['password' => Hash::make(SANDI_ADMIN)])->save()],
    'update() (gaya ProfileController/AlumniController)' => [fn (User $u) => $u->update(['password' => Hash::make(SANDI_ADMIN)])],
    'password polos lewat cast hashed' => [function (User $u) {
        $u->password = SANDI_ADMIN;
        $u->save();
    }],
]);

test('(e) akun sudah aktif (password_set_at terisi) tetapi token undangan masih ada: ditolak dan halaman tidak menawarkan form', function () {
    $admin = undanganAdminBelumAktif();
    $undangan = undanganData($url = AdminInvitations::createUrl($admin));

    // Token masih ada padahal akun sudah aktif: mis. password_set_at diisi lewat SQL/tinker tanpa event model
    DB::table('users')->where('id', $admin->id)->update(['password_set_at' => now()]);
    expect(undanganTokenAda($admin->email))->toBeTrue();

    // Pembanding: balasan untuk token yang memang palsu
    $palsu = pakaiUndanganLama(['token' => 'palsu'] + $undangan);
    $galatPalsu = session('errors')->get('email');

    $respons = pakaiUndanganLama($undangan);
    expectUndanganDitolak($respons, $admin, 'password');
    expect(session('errors')->get('email'))->toBe($galatPalsu);

    // GET: tidak ada form untuk undangan yang sudah tidak berlaku
    auth()->forgetGuards();
    // Halaman ini sama untuk semua pengunjung (termasuk alumni/guest, yang tidak punya tombol "Kirim Ulang Undangan"),
    // jadi arahannya netral: hubungi administrator, bukan "minta super-admin mengirim ulang undangan".
    $this->get($url)->assertOk()
        ->assertSee('Link undangan ini sudah tidak berlaku')
        ->assertSee('hubungi administrator', false)
        ->assertDontSee('minta super-admin mengirim ulang undangan')
        ->assertDontSee('name="password"', false)
        ->assertDontSee('name="invite"', false);
});

test('halaman set password: undangan valid tetap menampilkan form', function () {
    $admin = undanganAdminBelumAktif();
    $url = AdminInvitations::createUrl($admin);

    $this->get($url)->assertOk()
        ->assertSee('name="password"', false)
        ->assertSee('name="invite"', false)
        ->assertDontSee('Link undangan ini sudah tidak berlaku');
});

test('halaman undangan tidak berlaku selalu sama: tidak membocorkan status akun', function () {
    $normalisasi = fn ($respons) => preg_replace('/((?:name="_token" value|csrf-token" content)=")[^"]+/', '$1', $respons->getContent());

    $aktif = undanganAdminBelumAktif();
    $urlAktif = AdminInvitations::createUrl($aktif);
    DB::table('users')->where('id', $aktif->id)->update(['password_set_at' => now()]);

    $suspend = undanganAdminBelumAktif();
    $urlSuspend = AdminInvitations::createUrl($suspend);
    $suspend->forceFill(['suspended_at' => now()])->saveQuietly();

    $belum = undanganAdminBelumAktif();
    $urlTokenPalsu = route('password.reset', ['token' => 'palsu', 'email' => $belum->email, 'invite' => 1]);
    $urlTanpaAkun = route('password.reset', ['token' => 'palsu', 'email' => 'tidak-ada@example.test', 'invite' => 1]);
    $urlTanpaEmail = route('password.reset', ['token' => 'palsu', 'invite' => 1]);

    $badan = [];
    foreach (['aktif' => $urlAktif, 'suspend' => $urlSuspend, 'token palsu' => $urlTokenPalsu, 'tanpa akun' => $urlTanpaAkun, 'tanpa email' => $urlTanpaEmail] as $nama => $url) {
        $respons = $this->get($url)->assertOk()->assertSee('Link undangan ini sudah tidak berlaku');
        $badan[$nama] = $normalisasi($respons);
    }

    expect(array_unique($badan))->toHaveCount(1);
});

test('token lupa-password lama juga mati setelah password diubah lewat profil atau model', function (Closure $ubah) {
    Notification::fake();
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $this->post('/forgot-password', ['email' => $admin->email]);
    $tokenReset = undanganTokenLupaPassword($admin);
    expect(DB::table('password_reset_tokens')->where('email', $admin->email)->exists())->toBeTrue();

    $ubah($this, $admin);

    expect(DB::table('password_reset_tokens')->where('email', $admin->email)->exists())->toBeFalse();

    auth()->forgetGuards();
    $this->post('/reset-password', ['token' => $tokenReset, 'email' => $admin->email,
        'password' => SANDI_PENYUSUP, 'password_confirmation' => SANDI_PENYUSUP])
        ->assertSessionHasErrors('email');
    expect(Hash::check(SANDI_PENYUSUP, $admin->fresh()->password))->toBeFalse()
        ->and(Hash::check(SANDI_ADMIN, $admin->fresh()->password))->toBeTrue();
})->with([
    'profil PUT /password' => [fn ($t, User $u) => $t->actingAs($u)->put('/password', [
        'current_password' => 'password', 'password' => SANDI_ADMIN, 'password_confirmation' => SANDI_ADMIN,
    ])->assertSessionHasNoErrors()],
    'model' => [fn ($t, User $u) => $u->forceFill(['password' => Hash::make(SANDI_ADMIN)])->save()],
]);

// ---- hook model: kapan mencabut, kapan tidak ------------------------------------------------------------

test('hook hanya jalan saat password benar-benar berubah: edit nama tidak mematikan undangan', function () {
    $admin = undanganAdminBelumAktif();
    AdminInvitations::createUrl($admin);

    $admin->update(['name' => 'Nama Baru']);
    $admin->forceFill(['remember_token' => 'abc'])->save();

    expect(undanganTokenAda($admin->email))->toBeTrue()
        ->and($admin->fresh()->password_set_at)->toBeNull();
});

test('hook tidak jalan saat user dibuat: akun undangan tetap belum aktivasi', function () {
    $baru = User::create(['name' => 'X', 'email' => 'x@example.test', 'password' => 'RahasiaAcak-1234', 'email_verified_at' => now()]);

    expect($baru->password_set_at)->toBeNull()
        ->and($baru->fresh()->password_set_at)->toBeNull();
});

test('password_set_at yang sudah terisi tidak ditimpa, dan password dikosongkan (Google) tidak dianggap aktivasi', function () {
    $sudah = User::factory()->create();
    $sudah->forceFill(['password_set_at' => '2026-01-01 08:00:00'])->saveQuietly();
    $sudah->forceFill(['password' => Hash::make(SANDI_ADMIN)])->save();
    expect($sudah->fresh()->password_set_at->toDateTimeString())->toBe('2026-01-01 08:00:00');

    $belum = undanganAdminBelumAktif();
    AdminInvitations::createUrl($belum);
    $belum->forceFill(['password' => null])->save(); // cabang anti pre-hijacking di SocialiteController

    expect($belum->fresh()->password_set_at)->toBeNull()
        ->and(undanganTokenAda($belum->email))->toBeFalse(); // password berubah -> link yang beredar tetap dicabut
});

test('ganti email mencabut undangan dan token reset atas email lama', function () {
    Notification::fake();
    $admin = undanganAdminBelumAktif();
    $emailLama = $admin->email;
    AdminInvitations::createUrl($admin);
    Password::sendResetLink(['email' => $emailLama]);

    $admin->update(['email' => 'pindah@example.test']);

    expect(undanganTokenAda($emailLama))->toBeFalse()
        ->and(DB::table('password_reset_tokens')->where('email', $emailLama)->exists())->toBeFalse();
});

test('super-admin mengganti email admin yang belum aktivasi: link lama mati, undangan baru untuk email baru', function () {
    Notification::fake();
    $admin = undanganAdminBelumAktif();
    $emailLama = $admin->email;
    $lama = undanganData(AdminInvitations::createUrl($admin));

    $this->actingAs($this->super)->put(route('admin.user.update', $admin), [
        'name' => $admin->name, 'email' => 'pindah@example.test',
    ])->assertSessionHasNoErrors();

    expect(undanganTokenAda($emailLama))->toBeFalse(); // tidak ada token yatim yang menunjuk email lama

    // Link lama menunjuk email lama yang sudah tidak ada: ditolak. Token yang sama dengan email baru juga tidak berlaku.
    pakaiUndanganLama($lama)->assertSessionHasErrors('email');
    expect(undanganTokenAda('pindah@example.test'))->toBeFalse();
    expectUndanganDitolak(pakaiUndanganLama(['email' => 'pindah@example.test'] + $lama), $admin, 'password');

    auth()->forgetGuards();
    $this->actingAs($this->super)->postJson(route('admin.user.resend-invitation', $admin->fresh()))->assertOk();
    Notification::assertSentTo($admin->fresh(), AdminInvitation::class, fn ($n) => str_contains(urldecode($n->url), 'pindah@example.test'));
});

test('hapus user mencabut tokennya', function () {
    Notification::fake();
    $admin = undanganAdminBelumAktif();
    AdminInvitations::createUrl($admin);
    Password::sendResetLink(['email' => $admin->email]);
    $email = $admin->email;

    $admin->delete();

    expect(undanganTokenAda($email))->toBeFalse()
        ->and(DB::table('password_reset_tokens')->where('email', $email)->exists())->toBeFalse();
});

test('suspend mencabut undangan: setelah diaktifkan lagi link lama tetap mati, super-admin kirim ulang', function () {
    Notification::fake();
    $admin = undanganAdminBelumAktif();
    $lama = undanganData(AdminInvitations::createUrl($admin));

    $this->actingAs($this->super)->postJson(route('admin.user.suspend', $admin))->assertOk();
    expect(undanganTokenAda($admin->email))->toBeFalse();

    $this->actingAs($this->super)->postJson(route('admin.user.activate', $admin))->assertOk();
    expectUndanganDitolak(pakaiUndanganLama($lama), $admin, 'password');

    $this->actingAs($this->super)->postJson(route('admin.user.resend-invitation', $admin))->assertOk();
    expect(undanganTokenAda($admin->email))->toBeTrue();
});

// ---- (iv) kirim ulang / salin link: hanya untuk yang belum aktivasi, selalu mengganti token lama -----------

test('createUrl menolak membuat token untuk akun yang sudah mengatur password', function () {
    $aktif = User::factory()->create();
    $aktif->forceFill(['password_set_at' => now()])->save();

    expect(fn () => AdminInvitations::createUrl($aktif))->toThrow(LogicException::class);
    expect(undanganTokenAda($aktif->email))->toBeFalse();
});

test('salin link dan kirim ulang untuk akun aktif ditolak dan tidak membuat token', function () {
    Notification::fake();
    $aktif = undanganAdminBelumAktif();
    $aktif->forceFill(['password' => Hash::make(SANDI_ADMIN)])->save(); // aktif lewat hook

    $this->actingAs($this->super)->postJson(route('admin.user.invitation-link', $aktif))->assertStatus(422);
    $this->actingAs($this->super)->postJson(route('admin.user.resend-invitation', $aktif))->assertStatus(422);

    expect(undanganTokenAda($aktif->email))->toBeFalse();
    Notification::assertNothingSent();
});

test('kirim ulang undangan membuat token baru yang menggantikan yang lama', function () {
    Notification::fake();
    $admin = undanganAdminBelumAktif();

    $this->actingAs($this->super)->postJson(route('admin.user.resend-invitation', $admin))->assertOk();
    $pertama = null;
    Notification::assertSentTo($admin, AdminInvitation::class, function ($n) use (&$pertama) {
        $pertama = $n->url;

        return true;
    });

    $this->actingAs($this->super)->postJson(route('admin.user.resend-invitation', $admin))->assertOk();
    $urls = [];
    Notification::assertSentTo($admin, AdminInvitation::class, function ($n) use (&$urls) {
        $urls[] = $n->url;

        return true;
    });
    $kedua = end($urls);

    expect(undanganData($pertama)['token'])->not->toBe(undanganData($kedua)['token'])
        ->and(DB::table('admin_invitation_tokens')->where('email', $admin->email)->count())->toBe(1);
    expectUndanganDitolak(pakaiUndanganLama(undanganData($pertama)), $admin, 'password');
});

// ---- housekeeping ---------------------------------------------------------------------------------------

test('token undangan kedaluwarsa dibersihkan, yang masih berlaku dibiarkan', function () {
    $lama = undanganAdminBelumAktif();
    AdminInvitations::createUrl($lama);

    $this->travel(25)->hours();

    $baru = undanganAdminBelumAktif();
    AdminInvitations::createUrl($baru);

    Artisan::call('auth:clear-resets', ['name' => AdminInvitations::BROKER]);

    expect(undanganTokenAda($lama->email))->toBeFalse()
        ->and(undanganTokenAda($baru->email))->toBeTrue();
});

test('pembersihan token undangan kedaluwarsa terdaftar di scheduler', function () {
    $perintah = collect(app(Schedule::class)->events())->map(fn ($e) => $e->command)->implode("\n");

    expect($perintah)->toContain('auth:clear-resets '.AdminInvitations::BROKER);
});

// ---- uji nyata end-to-end lewat HTTP -------------------------------------------------------------------

test('alur nyata: super-admin mengundang, admin memakai Lupa Password, link undangan lama ditolak', function () {
    // Email sungguhan dirender dan ditangkap transport `array` (bukan Notification::fake).
    $this->actingAs($this->super)->post(route('admin.user.store'), [
        'name' => 'Admin Baru', 'email' => 'baru@example.test', 'role' => 'admin',
    ])->assertSessionHasNoErrors()->assertSessionHas('success');

    $admin = User::where('email', 'baru@example.test')->firstOrFail();
    $emailUndangan = undanganEmailTerkirim($admin->email);
    expect($emailUndangan)->toHaveCount(1);
    $urlUndangan = $emailUndangan[0];
    expect($urlUndangan)->toContain('/reset-password/')->toContain('invite=1');

    // Link undangan valid: halaman set password menampilkan form
    auth()->forgetGuards();
    $this->get($urlUndangan)->assertOk()->assertSee('name="invite"', false);

    // Admin tidak memakai link itu; ia meminta Lupa Password dan menyelesaikannya dari email yang diterimanya
    $this->post('/forgot-password', ['email' => $admin->email])->assertSessionHasNoErrors();
    $emailReset = undanganEmailTerkirim($admin->email);
    expect($emailReset)->toHaveCount(2);
    $urlReset = $emailReset[1];
    expect($urlReset)->not->toContain('invite=1');

    $this->get($urlReset)->assertOk()->assertSee('name="password"', false);
    parse_str((string) parse_url($urlReset, PHP_URL_QUERY), $queryReset);
    $this->post('/reset-password', [
        'token' => basename((string) parse_url($urlReset, PHP_URL_PATH)), 'email' => $queryReset['email'] ?? $admin->email,
        'password' => SANDI_ADMIN, 'password_confirmation' => SANDI_ADMIN,
    ])->assertSessionHasNoErrors()->assertRedirect(route('login'));

    // Link undangan lama (mis. email yang diteruskan) sekarang mati: halaman tanpa form, POST ditolak
    $this->get($urlUndangan)->assertOk()
        ->assertSee('Link undangan ini sudah tidak berlaku')
        ->assertDontSee('name="password"', false);
    expectUndanganDitolak(pakaiUndanganLama(undanganData($urlUndangan)), $admin, SANDI_ADMIN);

    // Password admin tetap milik admin: login dengan password penyusup gagal, dengan password admin berhasil
    auth()->forgetGuards();
    $this->post('/login', ['email' => $admin->email, 'password' => SANDI_PENYUSUP]);
    $this->assertGuest();
    $this->post('/login', ['email' => $admin->email, 'password' => SANDI_ADMIN]);
    $this->assertAuthenticatedAs($admin);
});

// ---- token hanya boleh dipakai sekali, juga saat dua request berpapasan -----------------------------------

/** Siapkan token valid untuk jalur 'undangan' (broker invites) atau 'lupa' (broker users); kembalikan data form-nya. */
function undanganSiapkanToken(string $jalur, User $admin): array
{
    if ($jalur === 'undangan') {
        return undanganData(AdminInvitations::createUrl($admin));
    }

    Password::sendResetLink(['email' => $admin->email]);

    return ['token' => undanganTokenLupaPassword($admin), 'email' => $admin->email];
}

/**
 * Meniru dua request yang berpapasan dalam satu proses (SQLite in-memory tidak bisa menjalankan dua koneksi sekaligus):
 * request pertama sudah lolos pemeriksaan token tetapi belum menulis password, lalu request kedua dengan TOKEN YANG
 * SAMA masuk. Hook `saving` berjalan tepat di celah itu. Request kedua tidak boleh ikut berhasil.
 */
test('dua request berpapasan dengan token yang sama: hanya satu yang berhasil', function (string $jalur) {
    Notification::fake();
    $admin = undanganAdminBelumAktif();
    $data = undanganSiapkanToken($jalur, $admin);

    $kedua = null;
    User::saving(function (User $u) use (&$kedua, $admin, $data) {
        if ($kedua !== null || $u->getKey() !== $admin->getKey()) {
            return;
        }

        $kedua = false; // save milik request kedua memicu hook ini lagi; jangan berulang
        auth()->forgetGuards();
        $kedua = test()->post('/reset-password', $data + [
            'password' => SANDI_PENYUSUP, 'password_confirmation' => SANDI_PENYUSUP,
        ]);
    });

    auth()->forgetGuards();
    $pertama = $this->post('/reset-password', $data + [
        'password' => SANDI_ADMIN, 'password_confirmation' => SANDI_ADMIN,
    ]);

    expect($kedua)->not->toBeNull()->not->toBeFalse();
    // Yang gagal dikembalikan ke form (back()), yang berhasil dikirim ke halaman login.
    expect($pertama->headers->get('Location'))->toBe(route('login'))
        ->and($kedua->headers->get('Location'))->not->toBe(route('login'));

    expect(Hash::check(SANDI_ADMIN, $admin->fresh()->password))->toBeTrue()
        ->and(DB::table('admin_invitation_tokens')->where('email', $admin->email)->exists())->toBeFalse()
        ->and(DB::table('password_reset_tokens')->where('email', $admin->email)->exists())->toBeFalse();

    if ($jalur === 'undangan') {
        expect(Activity::where('event', 'undangan_diterima')->where('subject_id', $admin->id)->count())->toBe(1);
    }
})->with(['link undangan' => ['undangan'], 'link Lupa Password' => ['lupa']]);

/**
 * Celah yang lain: request kedua sudah lolos pemeriksaan token DAN request lain mengambil token itu tepat sebelum
 * DELETE klaim milik request ini. Dalam proses tunggal hal itu ditiru dengan menghapus baris token sendiri tepat
 * sebelum DELETE pertama pada tabel token dijalankan. DELETE yang tidak menghapus apa pun berarti token sudah
 * dipakai pihak lain, jadi password tidak boleh ditulis.
 */
test('token diambil request lain tepat sebelum klaim: password tidak boleh berubah', function (string $jalur, string $tabel) {
    Notification::fake();
    $admin = undanganAdminBelumAktif();
    $data = undanganSiapkanToken($jalur, $admin);

    $diambil = false;
    DB::beforeExecuting(function (string $sql) use (&$diambil, $admin, $tabel) {
        if ($diambil || ! str_starts_with($sql, 'delete from') || ! str_contains($sql, $tabel)) {
            return;
        }

        $diambil = true; // hapus yang kita lakukan di bawah juga melewati hook ini
        DB::table($tabel)->where('email', $admin->email)->delete();
    });

    auth()->forgetGuards();
    $respons = $this->post('/reset-password', $data + [
        'password' => SANDI_PENYUSUP, 'password_confirmation' => SANDI_PENYUSUP,
    ]);

    expect($diambil)->toBeTrue()
        ->and($respons->headers->get('Location'))->not->toBe(route('login'));

    $admin->refresh();
    expect(Hash::check('password', $admin->password))->toBeTrue() // password awal dari factory, tidak tertimpa
        ->and($admin->password_set_at)->toBeNull()
        ->and(Activity::where('event', 'undangan_diterima')->where('subject_id', $admin->id)->exists())->toBeFalse();
})->with([
    'link undangan' => ['undangan', 'admin_invitation_tokens'],
    'link Lupa Password' => ['lupa', 'password_reset_tokens'],
]);

// ---- akun yang mendaftar sendiri sudah punya password pilihannya ------------------------------------------

test('user yang mendaftar sendiri lalu dipromosikan jadi admin: bukan "Belum aktivasi" dan tidak bisa dibuatkan undangan', function () {
    $this->post('/register', [
        'name' => 'Pendaftar Mandiri', 'email' => 'mandiri@example.test',
        'password' => SANDI_ADMIN, 'password_confirmation' => SANDI_ADMIN,
    ])->assertSessionHasNoErrors();
    $user = User::where('email', 'mandiri@example.test')->firstOrFail();

    // Password pilihan pemiliknya sendiri, jadi dihitung sudah ditetapkan sejak mendaftar.
    expect($user->password_set_at)->not->toBeNull();

    // Pendaftaran tadi menulis hash password pendaftar ke sesi tes (listener Login). Ganti pengguna lewat actingAs
    // tidak memicu event Login, jadi sesi dikosongkan dulu supaya super-admin tidak dianggap berganti password.
    auth()->forgetGuards();
    $this->flushSession();
    $this->actingAs($this->super)->patchJson(route('admin.user.update-role', $user->id), ['role' => 'admin'])
        ->assertOk();

    expect($user->fresh()->isAwaitingActivation())->toBeFalse();

    // Tanpa ini super-admin bisa membuat link yang menimpa password yang sudah dipilih pemiliknya.
    $this->actingAs($this->super)->postJson(route('admin.user.invitation-link', $user->id))
        ->assertStatus(422);
    expect(undanganTokenAda($user->email))->toBeFalse();
});
