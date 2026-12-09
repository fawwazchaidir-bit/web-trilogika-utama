<?php

use App\Exceptions\JejakAktivitasTidakTerbacaException;
use App\Models\User;
use App\Notifications\AdminInvitation;
use App\Support\AuditLog;
use App\Support\DataTerkaitAkun;
use App\Support\PasswordResetLinks;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;

/**
 * PR-B: super-admin mengelola akun lewat undangan, suspend, dan pengaman (UserPolicy).
 */
beforeEach(function () {
    foreach (['super-admin', 'admin', 'alumni', 'guest'] as $role) {
        Role::findOrCreate($role);
    }

    $this->super = userDenganRole('super-admin', 'Super Satu');
    $this->admin = userDenganRole('admin', 'Admin Biasa');
    $this->alumni = userDenganRole('alumni', 'Alumni Satu');

    Activity::query()->delete();
});

function userDenganRole(string $role, ?string $name = null, array $attrs = []): User
{
    $user = User::factory()->create(array_filter(['name' => $name]) + $attrs);
    $user->assignRole($role);

    return $user;
}

/** User staf yang diundang tetapi belum aktivasi (password acak, password_set_at null). */
function staffBelumAktivasi(string $role = 'admin'): User
{
    $user = userDenganRole($role);
    $user->forceFill(['password_set_at' => null])->save();

    return $user->fresh();
}

function urlUndangan(User $user): string
{
    $url = null;
    Notification::assertSentTo($user, AdminInvitation::class, function ($n) use (&$url) {
        $url = $n->url;

        return true;
    });

    return $url;
}

/** Pecah URL set-password menjadi data form (token, email, invite). */
function dataDariUrl(string $url): array
{
    $path = parse_url($url, PHP_URL_PATH);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return [
        'token' => basename($path),
        'email' => $query['email'] ?? null,
        'invite' => $query['invite'] ?? null,
    ];
}

const SANDI_BARU = 'Sandi-Baru-9921xZ';

// ---- tambah user lewat undangan ----------------------------------------------------------------------

test('super-admin menambah admin lewat undangan tanpa mengetik password', function () {
    Notification::fake();

    $this->actingAs($this->super)->post(route('admin.user.store'), [
        'name' => 'Admin Baru', 'email' => 'baru@example.test', 'role' => 'admin',
    ])->assertRedirect(route('admin.user.index'))->assertSessionHasNoErrors()->assertSessionHas('success');

    $baru = User::where('email', 'baru@example.test')->firstOrFail();
    expect($baru->hasRole('admin'))->toBeTrue()
        ->and($baru->email_verified_at)->not->toBeNull()
        ->and($baru->password_set_at)->toBeNull()
        ->and($baru->isAwaitingActivation())->toBeTrue()
        ->and(strlen((string) $baru->password))->toBeGreaterThan(40); // hash dari password acak

    Notification::assertSentTo($baru, AdminInvitation::class, fn ($n) => str_contains($n->url, '/reset-password/')
        && $n->expireMinutes === 1440);

    expect(Activity::where('event', 'user_dibuat')->where('subject_id', $baru->id)->where('causer_id', $this->super->id)->exists())->toBeTrue()
        ->and(Activity::where('event', 'undangan_dikirim')->where('subject_id', $baru->id)->exists())->toBeTrue();
});

test('field password pada request tambah user diabaikan', function () {
    Notification::fake();

    $this->actingAs($this->super)->post(route('admin.user.store'), [
        'name' => 'Admin Baru', 'email' => 'baru@example.test', 'role' => 'admin',
        'password' => 'SandiKiriman123', 'password_confirmation' => 'SandiKiriman123',
    ])->assertSessionHasNoErrors();

    $baru = User::where('email', 'baru@example.test')->firstOrFail();
    expect(Hash::check('SandiKiriman123', $baru->password))->toBeFalse();
});

test('admin biasa dan alumni tidak bisa menambah user', function () {
    Notification::fake();

    $this->actingAs($this->admin)->post(route('admin.user.store'), [
        'name' => 'X', 'email' => 'x@example.test', 'role' => 'admin',
    ])->assertForbidden();

    $this->actingAs($this->alumni)->post(route('admin.user.store'), [
        'name' => 'Y', 'email' => 'y@example.test', 'role' => 'admin',
    ])->assertForbidden();

    expect(User::whereIn('email', ['x@example.test', 'y@example.test'])->exists())->toBeFalse();
    Notification::assertNothingSent();
});

test('token undangan dan token reset berbeda: tidak ada token undangan di log', function () {
    Notification::fake();

    $this->actingAs($this->super)->post(route('admin.user.store'), [
        'name' => 'Admin Baru', 'email' => 'baru@example.test', 'role' => 'admin',
    ]);

    $baru = User::where('email', 'baru@example.test')->firstOrFail();
    $data = dataDariUrl(urlUndangan($baru));

    $semuaLog = DB::table('activity_log')->pluck('properties')->implode(' ');
    expect($semuaLog)->not->toContain($data['token'])
        ->and(DB::table('admin_invitation_tokens')->where('email', 'baru@example.test')->exists())->toBeTrue()
        ->and(DB::table('password_reset_tokens')->where('email', 'baru@example.test')->exists())->toBeFalse();
});

test('email undangan gagal terkirim: user tetap dibuat, ada peringatan, dan tercatat', function () {
    Event::listen(NotificationSending::class, fn () => throw new RuntimeException('smtp mati'));

    $this->actingAs($this->super)->post(route('admin.user.store'), [
        'name' => 'Admin Baru', 'email' => 'baru@example.test', 'role' => 'admin',
    ])->assertRedirect(route('admin.user.index'))->assertSessionHas('error');

    $baru = User::where('email', 'baru@example.test')->firstOrFail();
    expect(Activity::where('event', 'undangan_gagal_dikirim')->where('subject_id', $baru->id)->exists())->toBeTrue();
});

// Tombol di baris daftar user mengikuti role: staf (admin/super-admin) yang belum aktivasi punya "Kirim Ulang Undangan"
// dan "Salin Link Undangan"; alumni/guest tidak punya keduanya (UserController::tolakUndangan menolak non-staf), tetapi
// punya "Salin Link Reset" karena isAwaitingActivation() hanya berlaku untuk staf. Pesan gagal-email harus menunjuk
// tombol yang benar-benar ada di baris akun itu. Untuk alumni/guest itu "Salin Link Reset": tidak butuh SMTP, sedangkan
// "Lupa Password" butuh SMTP yang sama dengan yang baru saja gagal, jadi hanya ditawarkan sebagai jalur kedua.
test('email undangan gagal terkirim: pesan menunjuk tombol yang sesuai role akun baru', function (string $role, array $harusAda, array $tidakBoleh) {
    Event::listen(NotificationSending::class, fn () => throw new RuntimeException('smtp mati'));

    $this->actingAs($this->super)->post(route('admin.user.store'), [
        'name' => 'Akun Baru', 'email' => 'baru-'.$role.'@example.test', 'role' => $role,
    ])->assertRedirect(route('admin.user.index'))->assertSessionHas('error');

    $pesan = session('error');
    expect($pesan)->toContain('GAGAL terkirim');

    foreach ($harusAda as $teks) {
        expect($pesan)->toContain($teks);
    }
    foreach ($tidakBoleh as $teks) {
        expect($pesan)->not->toContain($teks);
    }

    // Akunnya tetap dibuat dan kegagalan tercatat apa pun rolenya.
    $baru = User::where('email', 'baru-'.$role.'@example.test')->firstOrFail();
    expect($baru->hasRole($role))->toBeTrue()
        ->and(Activity::where('event', 'undangan_gagal_dikirim')->where('subject_id', $baru->id)->exists())->toBeTrue();
})->with([
    'admin' => ['admin', ['"Salin Link Undangan"', '"Kirim Ulang Undangan"'], ['Salin Link Reset']],
    'super-admin' => ['super-admin', ['"Salin Link Undangan"', '"Kirim Ulang Undangan"'], ['Salin Link Reset']],
    'alumni' => ['alumni', ['"Salin Link Reset"', '"Lupa Password"', 'SMTP'], ['Salin Link Undangan', 'Kirim Ulang Undangan']],
    'guest' => ['guest', ['"Salin Link Reset"', '"Lupa Password"', 'SMTP'], ['Salin Link Undangan', 'Kirim Ulang Undangan']],
]);

test('email undangan alumni/guest gagal terkirim: tombol yang ditunjuk pesan ada di baris akun itu dan berfungsi saat SMTP mati', function (string $role) {
    Event::listen(NotificationSending::class, fn () => throw new RuntimeException('smtp mati'));

    $this->actingAs($this->super)->post(route('admin.user.store'), [
        'name' => 'Akun Baru', 'email' => 'tombol-'.$role.'@example.test', 'role' => $role,
    ])->assertRedirect(route('admin.user.index'))->assertSessionHas('error');
    $pesan = session('error');
    $baru = User::where('email', 'tombol-'.$role.'@example.test')->firstOrFail();

    // Setiap nama tombol yang dikutip pesan harus berupa title tombol di baris akun baru itu. "Lupa Password" bukan tombol,
    // melainkan halaman login, jadi dikecualikan; selain itu pesan tidak boleh menjanjikan tombol yang tidak ada.
    $aksi = dtUser($this)[$baru->email]['action'];
    preg_match_all('/"([^"]+)"/', $pesan, $dikutip);
    $tombol = array_values(array_diff($dikutip[1], ['Lupa Password']));

    expect($tombol)->toBe(['Salin Link Reset']);
    foreach ($tombol as $nama) {
        expect($aksi)->toContain('title="'.$nama.'"');
    }

    // Jalur yang ditunjuk memang jalan walau SMTP masih mati: link dibuat tanpa mengirim email.
    $this->postJson(route('admin.user.copy-reset-link', $baru))
        ->assertOk()->assertJsonPath('success', true)->assertJsonStructure(['url', 'expires_in_minutes']);
    expect($pesan)->toContain((string) PasswordResetLinks::expireMinutes().' menit');
})->with(['alumni', 'guest']);

test('fallback alumni/guest yang undangannya gagal terkirim benar-benar jalan: Lupa Password mengirim link reset ke akun itu', function (string $role) {
    // Pesan gagal-email menjanjikan jalur ini; buktikan jalurnya hidup untuk akun yang baru dibuat (password acak,
    // password_set_at null), bukan hanya teks pesannya yang cocok.
    Event::listen(NotificationSending::class, fn () => throw new RuntimeException('smtp mati'));

    $this->actingAs($this->super)->post(route('admin.user.store'), [
        'name' => 'Akun Baru', 'email' => 'fallback-'.$role.'@example.test', 'role' => $role,
    ])->assertRedirect(route('admin.user.index'))->assertSessionHas('error');
    $baru = User::where('email', 'fallback-'.$role.'@example.test')->firstOrFail();

    // SMTP pulih; pemilik akun (belum login) membuka halaman yang disebut pesan.
    Event::forget(NotificationSending::class);
    Notification::fake();
    auth()->forgetGuards();

    $this->get(route('password.request'))->assertOk();
    $this->post(route('password.email'), ['email' => $baru->email])->assertSessionHas('status');

    Notification::assertSentTo($baru, ResetPassword::class);
})->with(['alumni', 'guest']);

test('kirim ulang undangan yang gagal terkirim untuk staf menunjuk Salin Link Undangan', function () {
    Event::listen(NotificationSending::class, fn () => throw new RuntimeException('smtp mati'));
    $target = staffBelumAktivasi();

    $this->actingAs($this->super)->postJson(route('admin.user.resend-invitation', $target))
        ->assertStatus(422)
        ->assertJsonPath('message', fn ($m) => str_contains($m, '"Salin Link Undangan"') && ! str_contains($m, 'Link Reset'));
});

test('kirim ulang dan salin link undangan tidak berlaku untuk alumni/guest (pesan khusus staf tidak pernah sampai ke mereka)', function (string $role) {
    Notification::fake();
    $target = userDenganRole($role);
    $target->forceFill(['password_set_at' => null])->save();

    $this->actingAs($this->super)->postJson(route('admin.user.resend-invitation', $target))->assertStatus(422);
    $this->actingAs($this->super)->postJson(route('admin.user.invitation-link', $target))->assertStatus(422);

    Notification::assertNothingSent();
})->with(['alumni', 'guest']);

test('pesan flash yang memuat tanda kutip tampil utuh di toast daftar user, bukan sebagai &quot; mentah', function () {
    // Pesan gagal-email memuat nama tombol bertanda kutip. Disisipkan ke string JavaScript lewat {{ }} kutipnya
    // menjadi &quot; dan tampil apa adanya di toast; @json menulisnya sebagai literal JavaScript yang aman.
    $pesan = 'Gunakan tombol "Salin Link Undangan" pada baris user tersebut.';

    $html = $this->actingAs($this->super)->withSession(['error' => $pesan, 'success' => 'Berhasil "ok"'])
        ->get(route('admin.user.index'))->assertOk()->getContent();

    expect($html)->not->toContain('&quot;Salin Link Undangan&quot;')
        ->and($html)->toContain('\u0022Salin Link Undangan\u0022')
        ->and($html)->toContain('Berhasil \u0022ok\u0022');
});

// ---- link undangan: 24 jam ---------------------------------------------------------------------------

test('link undangan valid dalam 24 jam, ditolak setelah 25 jam', function () {
    Notification::fake();

    $this->actingAs($this->super)->post(route('admin.user.store'), [
        'name' => 'Admin Baru', 'email' => 'baru@example.test', 'role' => 'admin',
    ]);
    $baru = User::where('email', 'baru@example.test')->firstOrFail();
    $url = urlUndangan($baru);
    $data = dataDariUrl($url);

    // Halaman set password terbuka (untuk tamu) dan membawa penanda undangan
    auth()->forgetGuards();
    $this->get($url)->assertOk()->assertSee('name="invite"', false);

    // 23 jam kemudian masih berlaku
    $this->travel(23)->hours();
    $this->post('/reset-password', $data + ['password' => SANDI_BARU, 'password_confirmation' => SANDI_BARU])
        ->assertSessionHasNoErrors()->assertRedirect(route('login'));

    $baru->refresh();
    expect($baru->password_set_at)->not->toBeNull()
        ->and($baru->isAwaitingActivation())->toBeFalse()
        ->and(Activity::where('event', 'undangan_diterima')->where('subject_id', $baru->id)->exists())->toBeTrue();

    // Setelah itu ia langsung bisa login dengan password barunya
    $this->post('/login', ['email' => 'baru@example.test', 'password' => SANDI_BARU]);
    $this->assertAuthenticatedAs($baru);
});

test('link undangan ditolak setelah 25 jam', function () {
    Notification::fake();

    $this->actingAs($this->super)->post(route('admin.user.store'), [
        'name' => 'Admin Baru', 'email' => 'baru@example.test', 'role' => 'admin',
    ]);
    $baru = User::where('email', 'baru@example.test')->firstOrFail();
    $data = dataDariUrl(urlUndangan($baru));
    auth()->forgetGuards();

    $this->travel(25)->hours();
    $this->post('/reset-password', $data + ['password' => SANDI_BARU, 'password_confirmation' => SANDI_BARU])
        ->assertSessionHasErrors('email');

    expect($baru->fresh()->password_set_at)->toBeNull();
});

test('token undangan hanya berlaku untuk undangan, token reset tetap 60 menit meski invite=1 dipalsukan', function () {
    Notification::fake();

    $this->post('/forgot-password', ['email' => $this->admin->email]);
    $token = null;
    Notification::assertSentTo($this->admin, ResetPassword::class, function ($n) use (&$token) {
        $token = $n->token;

        return true;
    });

    $this->travel(2)->hours();

    // Tanpa flag: kedaluwarsa (60 menit)
    $this->post('/reset-password', ['token' => $token, 'email' => $this->admin->email,
        'password' => SANDI_BARU, 'password_confirmation' => SANDI_BARU])->assertSessionHasErrors('email');

    // Dengan invite=1 palsu: tetap ditolak (flag hanya memilih tabel token undangan, tidak memperpanjang umur)
    $this->post('/reset-password', ['token' => $token, 'email' => $this->admin->email, 'invite' => 1,
        'password' => SANDI_BARU, 'password_confirmation' => SANDI_BARU])->assertSessionHasErrors('email');

    expect(Hash::check(SANDI_BARU, $this->admin->fresh()->password))->toBeFalse();
});

// ---- kirim ulang undangan & salin link -----------------------------------------------------------------

test('super-admin mengirim ulang undangan untuk staf yang belum aktivasi', function () {
    Notification::fake();
    $target = staffBelumAktivasi();

    $this->actingAs($this->super)->postJson(route('admin.user.resend-invitation', $target))
        ->assertOk()->assertJson(['success' => true]);

    Notification::assertSentTo($target, AdminInvitation::class);
    expect(Activity::where('event', 'undangan_dikirim')->where('subject_id', $target->id)->exists())->toBeTrue();
});

test('kirim ulang ditolak untuk akun aktif, ter-suspend, dan oleh admin biasa', function () {
    Notification::fake();
    $aktif = $this->admin; // password_set_at terisi lewat backfill/fixture di bawah
    $aktif->forceFill(['password_set_at' => now()])->save();
    $suspended = staffBelumAktivasi();
    $suspended->forceFill(['suspended_at' => now()])->save();
    $belum = staffBelumAktivasi();

    $this->actingAs($this->super)->postJson(route('admin.user.resend-invitation', $aktif))->assertStatus(422);
    $this->actingAs($this->super)->postJson(route('admin.user.resend-invitation', $suspended))->assertStatus(422);
    $this->actingAs($this->admin)->postJson(route('admin.user.resend-invitation', $belum))->assertForbidden();

    Notification::assertNothingSent();
});

test('salin link undangan: link baru mencabut link lama, tercatat tanpa token', function () {
    Notification::fake();
    $target = staffBelumAktivasi();

    $lama = $this->actingAs($this->super)->postJson(route('admin.user.invitation-link', $target))
        ->assertOk()->json('url');
    $baru = $this->actingAs($this->super)->postJson(route('admin.user.invitation-link', $target))
        ->assertOk()->json('url');

    expect(dataDariUrl($lama)['token'])->not->toBe(dataDariUrl($baru)['token']);

    // Token lama sudah tidak berlaku
    auth()->forgetGuards();
    $this->post('/reset-password', dataDariUrl($lama) + ['password' => SANDI_BARU, 'password_confirmation' => SANDI_BARU])
        ->assertSessionHasErrors('email');
    // Token baru berlaku
    $this->post('/reset-password', dataDariUrl($baru) + ['password' => SANDI_BARU, 'password_confirmation' => SANDI_BARU])
        ->assertSessionHasNoErrors();

    $log = DB::table('activity_log')->where('event', 'undangan_link_disalin')->pluck('properties')->implode(' ');
    expect(Activity::where('event', 'undangan_link_disalin')->count())->toBe(2)
        ->and($log)->not->toContain(dataDariUrl($lama)['token'])
        ->and($log)->not->toContain(dataDariUrl($baru)['token']);

    // Admin biasa tidak boleh meminta link
    $this->actingAs($this->admin)->postJson(route('admin.user.invitation-link', $target))->assertForbidden();
});

// ---- UserPolicy: admin biasa ------------------------------------------------------------------------------

test('admin biasa tidak bisa mengubah email atau password admin lain, tetapi bisa mengubah alumni', function () {
    $adminLain = userDenganRole('admin', 'Admin Lain');
    $emailAsli = $adminLain->email;
    $hashAsli = $adminLain->password;

    $this->actingAs($this->admin)->put(route('admin.user.update', $adminLain), [
        'name' => 'Diambil Alih', 'email' => 'maling@example.test',
        'password' => 'PasswordMaling99', 'password_confirmation' => 'PasswordMaling99',
    ])->assertForbidden();
    $this->actingAs($this->admin)->getJson(route('admin.user.edit', $adminLain))->assertForbidden();

    $adminLain->refresh();
    expect($adminLain->email)->toBe($emailAsli)->and($adminLain->password)->toBe($hashAsli);

    // Bahkan dirinya sendiri lewat endpoint ini (profil sendiri punya halaman lain)
    $this->actingAs($this->admin)->put(route('admin.user.update', $this->admin), [
        'name' => 'Baru', 'email' => 'sendiri@example.test',
    ])->assertForbidden();

    // Alumni boleh
    $this->actingAs($this->admin)->put(route('admin.user.update', $this->alumni), [
        'name' => 'Alumni Edit', 'email' => $this->alumni->email,
    ])->assertRedirect(route('admin.user.index'));
    expect($this->alumni->fresh()->name)->toBe('Alumni Edit');
});

test('admin biasa tidak bisa suspend, mengaktifkan, mengubah role, atau menghapus', function () {
    $target = userDenganRole('alumni');

    $this->actingAs($this->admin)->postJson(route('admin.user.suspend', $target))->assertForbidden();
    $this->actingAs($this->admin)->postJson(route('admin.user.activate', $target))->assertForbidden();
    $this->actingAs($this->admin)->patchJson(route('admin.user.update-role', $target->id), ['role' => 'admin'])->assertForbidden();
    $this->actingAs($this->admin)->deleteJson(route('admin.user.destroy', $target))->assertForbidden();

    $target->refresh();
    expect($target->isSuspended())->toBeFalse()->and($target->hasRole('alumni'))->toBeTrue();
});

test('admin biasa tidak bisa menghapus akun admin lain maupun super-admin (keputusan pemilik): 403 dan akun utuh', function () {
    $adminLain = userDenganRole('admin', 'Admin Lain');
    Activity::query()->delete();

    // Admin biasa -> admin biasa lain, lewat JSON dan lewat form biasa.
    $this->actingAs($this->admin)->deleteJson(route('admin.user.destroy', $adminLain))->assertForbidden();
    $this->actingAs($this->admin)->from('/admin/user')->delete(route('admin.user.destroy', $adminLain))->assertForbidden();

    // Admin biasa -> super-admin.
    $this->actingAs($this->admin)->deleteJson(route('admin.user.destroy', $this->super))->assertForbidden();

    // Admin biasa -> dirinya sendiri.
    $this->actingAs($this->admin)->deleteJson(route('admin.user.destroy', $this->admin))->assertForbidden();

    expect(User::find($adminLain->id))->not->toBeNull()
        ->and($adminLain->fresh()->hasRole('admin'))->toBeTrue()
        ->and(User::find($this->super->id))->not->toBeNull()
        ->and(User::find($this->admin->id))->not->toBeNull()
        ->and(Activity::where('event', 'user_dihapus')->count())->toBe(0);

    // Pembanding: super-admin tetap boleh menghapus akun admin yang bersih.
    $this->actingAs($this->super)->deleteJson(route('admin.user.destroy', $adminLain))->assertOk();
    expect(User::find($adminLain->id))->toBeNull();
});

// ---- suspend -----------------------------------------------------------------------------------------------

test('suspend memblokir login, mencatat log, dan pesan salah-password tidak membocorkan status', function () {
    $this->actingAs($this->super)->postJson(route('admin.user.suspend', $this->admin))
        ->assertOk()->assertJson(['success' => true]);

    $this->admin->refresh();
    expect($this->admin->isSuspended())->toBeTrue()
        ->and($this->admin->suspended_by)->toBe($this->super->id)
        ->and(Activity::where('event', 'akun_disuspend')->where('subject_id', $this->admin->id)->where('causer_id', $this->super->id)->exists())->toBeTrue();

    auth()->forgetGuards();

    // Password benar: ditolak dengan pesan dinonaktifkan, tidak ada sesi
    $this->post('/login', ['email' => $this->admin->email, 'password' => 'password'])
        ->assertSessionHasErrors(['email' => 'Akun Anda dinonaktifkan. Hubungi super-admin.']);
    $this->assertGuest();
    expect(Activity::where('event', 'login_ditolak_suspend')->where('subject_id', $this->admin->id)->exists())->toBeTrue();

    // Password salah: pesan generik biasa (status suspend tidak bocor)
    $salah = $this->from('/login')->post('/login', ['email' => $this->admin->email, 'password' => 'bukan-password']);
    $salah->assertSessionHasErrors('email');
    expect(session('errors')->first('email'))->not->toContain('dinonaktifkan');
});

test('sesi yang sedang berjalan terlempar pada request berikutnya setelah suspend', function () {
    $this->actingAs($this->super)->postJson(route('admin.user.suspend', $this->admin))->assertOk();

    $this->actingAs($this->admin->fresh())->get(route('admin.user.index'))
        ->assertRedirect(route('login'));
    $this->assertGuest();
});

test('sesi ter-suspend yang memakai ajax mendapat 401 JSON', function () {
    $this->actingAs($this->super)->postJson(route('admin.user.suspend', $this->admin))->assertOk();

    $this->actingAs($this->admin->fresh())->getJson(route('admin.user.index'))
        ->assertStatus(401)->assertJson(['message' => 'Akun Anda dinonaktifkan. Hubungi super-admin.']);
});

test('alumni ter-suspend juga terlempar', function () {
    $this->actingAs($this->super)->postJson(route('admin.user.suspend', $this->alumni))->assertOk();

    $this->actingAs($this->alumni->fresh())->get(route('alumni.dashboard'))->assertRedirect(route('login'));
    $this->assertGuest();
});

test('suspend mencabut token API dan merotasi remember_token', function () {
    $tokenLama = $this->admin->remember_token;
    $this->admin->createToken('uji');

    $this->actingAs($this->super)->postJson(route('admin.user.suspend', $this->admin))->assertOk();

    $this->admin->refresh();
    expect($this->admin->tokens()->count())->toBe(0)
        ->and($this->admin->remember_token)->not->toBe($tokenLama);
});

test('lupa password akun ter-suspend: tidak ada email, respons identik dengan akun biasa', function () {
    Notification::fake();

    $normal = $this->from('/forgot-password')->post('/forgot-password', ['email' => $this->alumni->email]);
    $statusNormal = session('status');
    Notification::assertSentTo($this->alumni, ResetPassword::class);

    $this->actingAs($this->super)->postJson(route('admin.user.suspend', $this->admin))->assertOk();
    auth()->forgetGuards();
    $this->flushSession();
    Notification::fake();

    $suspended = $this->from('/forgot-password')->post('/forgot-password', ['email' => $this->admin->email]);

    Notification::assertNothingSent();
    expect(session('status'))->toBe($statusNormal)
        ->and($statusNormal)->not->toBeNull()
        ->and($suspended->status())->toBe($normal->status());
});

test('akun ter-suspend tidak bisa memakai token reset lama', function () {
    Notification::fake();
    $this->post('/forgot-password', ['email' => $this->admin->email]);
    $token = null;
    Notification::assertSentTo($this->admin, ResetPassword::class, function ($n) use (&$token) {
        $token = $n->token;

        return true;
    });

    $this->actingAs($this->super)->postJson(route('admin.user.suspend', $this->admin))->assertOk();
    auth()->forgetGuards();

    $this->post('/reset-password', ['token' => $token, 'email' => $this->admin->email,
        'password' => SANDI_BARU, 'password_confirmation' => SANDI_BARU])->assertSessionHasErrors('email');
    expect(Hash::check(SANDI_BARU, $this->admin->fresh()->password))->toBeFalse();
});

test('aktifkan kembali: bisa login lagi dan tercatat', function () {
    $this->actingAs($this->super)->postJson(route('admin.user.suspend', $this->admin))->assertOk();
    $this->actingAs($this->super)->postJson(route('admin.user.activate', $this->admin))->assertOk();
    auth()->forgetGuards();

    $this->admin->refresh();
    expect($this->admin->isSuspended())->toBeFalse()->and($this->admin->suspended_by)->toBeNull()
        ->and(Activity::where('event', 'akun_diaktifkan')->where('subject_id', $this->admin->id)->exists())->toBeTrue();

    $this->post('/login', ['email' => $this->admin->email, 'password' => 'password']);
    $this->assertAuthenticatedAs($this->admin);
});

test('akun yang sudah ter-suspend tidak bisa disuspend dua kali, akun aktif tidak bisa diaktifkan', function () {
    $this->actingAs($this->super)->postJson(route('admin.user.suspend', $this->admin))->assertOk();
    $this->actingAs($this->super)->postJson(route('admin.user.suspend', $this->admin))->assertStatus(422);
    $this->actingAs($this->super)->postJson(route('admin.user.activate', $this->alumni))->assertStatus(422);
});

// ---- pengaman -----------------------------------------------------------------------------------------------

test('super-admin tidak bisa suspend, menurunkan, atau menghapus dirinya sendiri', function () {
    $this->actingAs($this->super)->postJson(route('admin.user.suspend', $this->super))->assertForbidden();
    $this->actingAs($this->super)->patchJson(route('admin.user.update-role', $this->super->id), ['role' => 'admin'])->assertForbidden();
    $this->actingAs($this->super)->deleteJson(route('admin.user.destroy', $this->super))->assertForbidden();

    $this->super->refresh();
    expect($this->super->isSuspended())->toBeFalse()->and($this->super->hasRole('super-admin'))->toBeTrue();
});

test('super-admin aktif terakhir tidak bisa disuspend, diturunkan, atau dihapus (diuji lewat aktor ter-suspend)', function () {
    // Satu super-admin lain, ter-suspend, lalu mencoba menyerang super-admin terakhir
    $penyerang = userDenganRole('super-admin', 'Penyerang');
    $penyerang->forceFill(['suspended_at' => now()])->save();

    expect(User::activeSuperAdminCount())->toBe(1)
        ->and($this->super->isLastActiveSuperAdmin())->toBeTrue();

    $gate = Gate::forUser($penyerang);
    expect($gate->denies('suspend', $this->super))->toBeTrue()
        ->and($gate->denies('changeRole', $this->super))->toBeTrue()
        ->and($gate->denies('delete', $this->super))->toBeTrue();

    // Begitu ada super-admin aktif kedua, aksi terhadap salah satunya diizinkan
    $kedua = userDenganRole('super-admin', 'Kedua');
    expect(User::activeSuperAdminCount())->toBe(2)
        ->and($gate->allows('suspend', $this->super))->toBeTrue();
});

test('super-admin ter-suspend tidak dihitung sebagai super-admin aktif', function () {
    $lain = userDenganRole('super-admin', 'Lain');
    expect(User::activeSuperAdminCount())->toBe(2);

    $this->actingAs($this->super)->postJson(route('admin.user.suspend', $lain))->assertOk();

    expect(User::activeSuperAdminCount())->toBe(1);
});

test('super-admin boleh menurunkan super-admin lain selama masih ada yang aktif', function () {
    $lain = userDenganRole('super-admin', 'Lain');

    $this->actingAs($this->super)->patchJson(route('admin.user.update-role', $lain->id), ['role' => 'admin'])
        ->assertOk();

    expect($lain->fresh()->hasRole('admin'))->toBeTrue()
        ->and(Activity::where('event', 'role_diubah')->where('subject_id', $lain->id)->exists())->toBeTrue();
});

// ---- hapus permanen --------------------------------------------------------------------------------------

test('hapus permanen ditolak untuk akun yang punya riwayat data, dengan arahan Suspend', function () {
    $pembuat = userDenganRole('admin', 'Pembuat Promo');
    DB::table('promo_codes')->insert([
        'code' => 'HEMAT', 'name' => 'Hemat', 'value' => 10, 'is_percentage' => true,
        'created_by' => $pembuat->id, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->actingAs($this->super)->deleteJson(route('admin.user.destroy', $pembuat))
        ->assertStatus(409)->assertExactJson(['message' => DataTerkaitAkun::PESAN]);

    $this->assertModelExists($pembuat);
    expect(DB::table('promo_codes')->where('code', 'HEMAT')->exists())->toBeTrue();

    // Versi non-ajax: kembali dengan pesan error, bukan 5xx
    $this->actingAs($this->super)->from('/admin/user')->delete(route('admin.user.destroy', $pembuat))
        ->assertRedirect('/admin/user')->assertSessionHas('error');
});

test('akun yang pernah melakukan aksi admin tidak bisa dihapus, tetapi riwayat login saja tidak menghalangi', function () {
    $pernahAksi = userDenganRole('admin', 'Pernah Aksi');
    AuditLog::record('export_data', null, ['jumlah' => 3], 'admin', $pernahAksi);
    $hanyaLogin = userDenganRole('admin', 'Hanya Login');
    AuditLog::record('login', $hanyaLogin, [], 'auth', $hanyaLogin);

    $this->actingAs($this->super)->deleteJson(route('admin.user.destroy', $pernahAksi))
        ->assertStatus(409)->assertExactJson(['message' => DataTerkaitAkun::PESAN]);
    $this->actingAs($this->super)->deleteJson(route('admin.user.destroy', $hanyaLogin))->assertOk();

    $this->assertModelExists($pernahAksi);
    $this->assertModelMissing($hanyaLogin);
});

test('tabel log yang tidak bisa dibaca: hapus permanen ditolak 503 (fail-closed), kegagalan dilaporkan, akun tetap ada', function () {
    // Menulis log tidak boleh menggagalkan aksi bisnis (kontrak PR-A), tetapi hapus permanen tidak bisa dibatalkan dan
    // pengamannya justru membaca log: log yang tidak terbaca berarti jejak audit akun TIDAK bisa dipastikan kosong,
    // jadi hapus ditolak (bukan dianggap aman, yang membuat causer_id di log menjadi yatim). Kegagalannya tetap dilaporkan.
    $kosong = staffBelumAktivasi();
    $penangkap = new class(app()) extends \Illuminate\Foundation\Exceptions\Handler
    {
        public array $laporan = [];

        public function report(Throwable $e): void
        {
            $this->laporan[] = $e;
        }
    };
    app()->instance(\Illuminate\Contracts\Debug\ExceptionHandler::class, $penangkap);
    config(['activitylog.table_name' => 'activity_log_tidak_ada']);

    expect(fn () => $kosong->hasTransactionalData())->toThrow(JejakAktivitasTidakTerbacaException::class);
    expect($penangkap->laporan)->not->toBe([]);

    $pesan = 'Riwayat aktivitas akun tidak bisa diperiksa saat ini, jadi hapus permanen ditolak demi keamanan. Gunakan Suspend, atau coba lagi setelah log aktivitas pulih.';
    $this->actingAs($this->super)->deleteJson(route('admin.user.destroy', $kosong))
        ->assertStatus(503)->assertExactJson(['message' => $pesan]);
    $this->actingAs($this->super)->from('/admin/user')->delete(route('admin.user.destroy', $kosong))
        ->assertRedirect('/admin/user')->assertSessionHas('error', $pesan);

    $this->assertModelExists($kosong);
});

test('tabel log yang tidak bisa dibaca tidak membuka penghapusan akun yang punya data terkait', function () {
    // Penolakan lewat kode promo (FK) tidak bergantung pada log, jadi tetap 409 walau log rusak.
    $pembuat = userDenganRole('admin', 'Pembuat Promo Log Rusak');
    DB::table('promo_codes')->insert([
        'code' => 'LOGRUSAK', 'name' => 'Log Rusak', 'value' => 10, 'is_percentage' => true,
        'created_by' => $pembuat->id, 'created_at' => now(), 'updated_at' => now(),
    ]);
    config(['activitylog.table_name' => 'activity_log_tidak_ada']);

    $this->actingAs($this->super)->deleteJson(route('admin.user.destroy', $pembuat))
        ->assertStatus(409)->assertExactJson(['message' => DataTerkaitAkun::PESAN]);

    $this->assertModelExists($pembuat);
});

test('hapus akun tanpa riwayat berhasil dan tercatat', function () {
    $kosong = staffBelumAktivasi();

    $this->actingAs($this->super)->deleteJson(route('admin.user.destroy', $kosong))->assertOk();

    $this->assertModelMissing($kosong);
    expect(Activity::where('event', 'user_dihapus')->where('subject_id', $kosong->id)->exists())->toBeTrue();
});

// ---- tabel user ---------------------------------------------------------------------------------------------

function dtUser($test): array
{
    $param = [
        'draw' => 1, 'start' => 0, 'length' => 50,
        'search' => ['value' => '', 'regex' => 'false'],
        'order' => [['column' => 0, 'dir' => 'desc']],
        'columns' => [
            ['data' => 'DT_RowIndex'], ['data' => 'name'], ['data' => 'email'],
            ['data' => 'role', 'orderable' => 'false', 'searchable' => 'false'],
            ['data' => 'status', 'orderable' => 'false', 'searchable' => 'false'],
            ['data' => 'action', 'orderable' => 'false', 'searchable' => 'false'],
        ],
    ];

    return collect($test->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
        ->get(route('admin.user.index').'?'.http_build_query($param))->assertOk()->json('data'))->keyBy('email')->all();
}

test('tabel user: badge status dan tombol sesuai peran pengguna', function () {
    $belum = staffBelumAktivasi();
    $suspended = userDenganRole('admin', 'Suspended');
    $suspended->forceFill(['suspended_at' => now(), 'password_set_at' => now()])->save();
    $this->admin->forceFill(['password_set_at' => now()])->save();

    // Super-admin
    $this->actingAs($this->super);
    $rows = dtUser($this);
    expect($rows[$belum->email]['status'])->toContain('Belum aktivasi')
        ->and($rows[$belum->email]['action'])->toContain('btn-resend-invitation')->toContain('btn-invitation-link')
        ->and($rows[$suspended->email]['status'])->toContain('Ter-suspend')
        ->and($rows[$suspended->email]['action'])->toContain('btn-activate-user')->not->toContain('btn-suspend-user')
        ->and($rows[$this->admin->email]['status'])->toContain('Aktif')
        ->and($rows[$this->admin->email]['action'])->toContain('btn-suspend-user')->toContain('btn-edit-role')
        ->and($rows[$this->super->email]['action'])->not->toContain('btn-suspend-user')->not->toContain('deleteUser')
        ->and($rows[$this->super->email]['action'])->not->toContain('btn-edit-role');

    // Admin biasa: hanya tombol edit untuk alumni/guest; tidak ada suspend/role/hapus/undangan sama sekali
    $this->actingAs($this->admin);
    $rows = dtUser($this);
    expect($rows[$this->alumni->email]['action'])->toContain('btn-edit')
        ->and($rows[$this->super->email]['action'])->toBe('')
        ->and($rows[$belum->email]['action'])->toBe('');
    foreach ($rows as $row) {
        expect($row['action'])->not->toContain('btn-suspend-user')->not->toContain('btn-edit-role')
            ->not->toContain('deleteUser')->not->toContain('btn-resend-invitation')->not->toContain('btn-invitation-link');
    }
});

test('halaman user tidak lagi punya field password dan super-admin melihat modal tambah undangan', function () {
    $html = $this->actingAs($this->super)->get(route('admin.user.index'))->assertOk()->getContent();

    expect($html)->not->toContain('name="password"')
        ->and($html)->toContain('modal-action-link')
        ->and($html)->toContain('Simpan &amp; Kirim Undangan');

    // Admin biasa: tanpa form tambah user dan tanpa handler undangan/suspend/hapus
    $htmlAdmin = $this->actingAs($this->admin)->get(route('admin.user.index'))->assertOk()->getContent();
    expect($htmlAdmin)->not->toContain('Tambah User')
        ->and($htmlAdmin)->not->toContain('btn-suspend-user')
        ->and($htmlAdmin)->not->toContain('/resend-invitation')
        ->and($htmlAdmin)->not->toContain('window.deleteUser');
});

test('get-user hanya mengembalikan user ber-role admin', function () {
    $res = $this->actingAs($this->super)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
        ->get(route('admin.user.data').'?'.http_build_query([
            'draw' => 1, 'start' => 0, 'length' => 50, 'search' => ['value' => ''],
            'order' => [['column' => 0, 'dir' => 'asc']],
            'columns' => [['data' => 'DT_RowIndex'], ['data' => 'name'], ['data' => 'email'], ['data' => 'action']],
        ]))->assertOk();

    expect(collect($res->json('data'))->pluck('email')->all())->toBe([$this->admin->email]);
});

// ---- migrasi -------------------------------------------------------------------------------------------------

test('backfill: akun lama yang sudah punya password dianggap aktif, bukan belum aktivasi', function () {
    $lama = userDenganRole('admin', 'Admin Lama');
    DB::table('users')->where('id', $lama->id)->update(['password_set_at' => null, 'updated_at' => '2026-01-02 03:04:05']);

    // Jalankan ulang bagian backfill migrasi
    DB::table('users')
        ->whereNotNull('password')->where('password', '!=', '')
        ->update(['password_set_at' => DB::raw('COALESCE(updated_at, created_at)')]);

    $lama = $lama->fresh();
    expect($lama->password_set_at)->not->toBeNull()
        ->and($lama->password_set_at->format('Y-m-d'))->toBe('2026-01-02')
        ->and($lama->isAwaitingActivation())->toBeFalse();
});
