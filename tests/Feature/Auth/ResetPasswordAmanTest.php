<?php

use App\Models\User;
use App\Support\LeakedDefaultPasswords;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;

/**
 * PR-C: reset password aman (throttle, pesan generik, bahasa Indonesia, aturan password, kirim link oleh admin,
 * tanpa password di layar/log, putus sesi lama).
 */
beforeEach(function () {
    foreach (['super-admin', 'admin', 'alumni', 'guest'] as $role) {
        Role::findOrCreate($role);
    }

    $this->super = resetUser('super-admin', 'Super Satu');
    $this->admin = resetUser('admin', 'Admin Biasa');
    $this->alumni = resetUser('alumni', 'Alumni Satu');

    Activity::query()->delete();
});

function resetUser(string $role, string $name): User
{
    $user = User::factory()->create(['name' => $name, 'password_set_at' => now()]);
    $user->assignRole($role);

    return $user;
}

const PESAN_GENERIK = 'Jika email terdaftar, link reset sudah kami kirim.';
const SANDI_OK = 'Sandi-Aman-2026x';

function tokenReset(User $user): string
{
    $token = null;
    Notification::assertSentTo($user, ResetPassword::class, function ($n) use (&$token) {
        $token = $n->token;

        return true;
    });

    return $token;
}

// ---- 4.1 lupa password mandiri ---------------------------------------------------------------------------

test('POST forgot-password ke-6 dalam 1 menit dibalas 429', function () {
    Notification::fake();

    foreach (range(1, 5) as $i) {
        $this->post('/forgot-password', ['email' => 'nobody'.$i.'@example.test'])->assertRedirect();
    }

    $this->post('/forgot-password', ['email' => 'nobody6@example.test'])->assertStatus(429);
});

test('POST reset-password ke-6 dalam 1 menit dibalas 429, dengan counter terpisah dari forgot-password', function () {
    Notification::fake();

    // Menghabiskan jatah forgot-password tidak mengunci reset-password
    foreach (range(1, 5) as $i) {
        $this->post('/forgot-password', ['email' => 'nobody'.$i.'@example.test']);
    }
    $payload = ['token' => 'salah', 'email' => 'x@example.test', 'password' => SANDI_OK, 'password_confirmation' => SANDI_OK];
    foreach (range(1, 5) as $i) {
        $this->post('/reset-password', $payload)->assertStatus(302);
    }

    $this->post('/reset-password', $payload)->assertStatus(429);
});

test('email terdaftar dan tidak terdaftar mendapat respons yang identik', function () {
    Notification::fake();

    $terdaftar = $this->from('/forgot-password')->post('/forgot-password', ['email' => $this->alumni->email]);
    $statusTerdaftar = session('status');
    $errorTerdaftar = session('errors');

    $this->flushSession();

    $tidak = $this->from('/forgot-password')->post('/forgot-password', ['email' => 'tidak.ada@example.test']);

    expect($statusTerdaftar)->toBe(PESAN_GENERIK)
        ->and(session('status'))->toBe(PESAN_GENERIK)
        ->and($tidak->getStatusCode())->toBe($terdaftar->getStatusCode())
        ->and($tidak->headers->get('Location'))->toBe($terdaftar->headers->get('Location'))
        ->and($errorTerdaftar)->toBeNull()
        ->and(session('errors'))->toBeNull();

    // Email hanya dikirim ke akun yang ada
    Notification::assertSentTo($this->alumni, ResetPassword::class);
    Notification::assertCount(1);
});

test('pengiriman link reset hanya jalan sekali: request berikutnya pada instance aplikasi yang sama tidak mengirim ulang', function () {
    // Callback "setelah respons" didaftarkan ke container dan TIDAK dibuang setelah dijalankan. Di tes (satu instance
    // aplikasi untuk banyak request) callback lama ikut jalan lagi saat request berikutnya selesai, lalu membuat token
    // baru yang tidak diminta siapa pun. Itu persis yang merusak tes pencabutan token lupa-password saat password
    // diganti lewat profil (PUT /password) setelah tumpukan PR digabung.
    Notification::fake();

    $this->post('/forgot-password', ['email' => $this->alumni->email]);
    expect(DB::table('password_reset_tokens')->where('email', $this->alumni->email)->exists())->toBeTrue();

    // Token dicabut (mis. password diganti), lalu request lain dilayani pada instance aplikasi yang sama.
    DB::table('password_reset_tokens')->where('email', $this->alumni->email)->delete();
    $this->get('/login');

    expect(DB::table('password_reset_tokens')->where('email', $this->alumni->email)->exists())->toBeFalse();
    Notification::assertSentToTimes($this->alumni, ResetPassword::class, 1);
});

test('email format salah tetap ditolak validasi tanpa membocorkan apa pun tentang akun', function () {
    $this->post('/forgot-password', ['email' => 'bukan-email'])->assertSessionHasErrors('email');
});

test('staf yang belum aktivasi tetap bisa memasang password lewat lupa password (undangan kedaluwarsa)', function () {
    // Undangan berlaku 24 jam; bila terlewat, jalur lupa password tetap berfungsi dan responsnya sama.
    Notification::fake();
    $belum = resetUser('admin', 'Belum');
    $belum->forceFill(['password_set_at' => null])->save();

    $this->post('/forgot-password', ['email' => $belum->email]);

    expect(session('status'))->toBe(PESAN_GENERIK);
    Notification::assertSentTo($belum, ResetPassword::class);
});

test('kegagalan mengirim email tidak menjadi 500 dan pesan tetap generik', function () {
    Event::listen(NotificationSending::class, fn () => throw new RuntimeException('smtp mati'));

    $this->post('/forgot-password', ['email' => $this->alumni->email])->assertRedirect();

    expect(session('status'))->toBe(PESAN_GENERIK);
});

test('link reset tidak berlaku setelah 61 menit dan pesan token generik, sama untuk email tak dikenal', function () {
    Notification::fake();
    $this->post('/forgot-password', ['email' => $this->alumni->email]);
    $token = tokenReset($this->alumni);

    $this->travel(61)->minutes();

    $kedaluwarsa = $this->post('/reset-password', ['token' => $token, 'email' => $this->alumni->email,
        'password' => SANDI_OK, 'password_confirmation' => SANDI_OK]);
    $pesanKedaluwarsa = session('errors')->first('email');
    $this->flushSession();

    $takDikenal = $this->post('/reset-password', ['token' => $token, 'email' => 'tidak.ada@example.test',
        'password' => SANDI_OK, 'password_confirmation' => SANDI_OK]);

    expect($pesanKedaluwarsa)->toBe('Link reset password tidak valid atau sudah kedaluwarsa. Silakan minta link baru.')
        ->and(session('errors')->first('email'))->toBe($pesanKedaluwarsa)
        ->and(Hash::check(SANDI_OK, $this->alumni->fresh()->password))->toBeFalse();
});

test('reset password berhasil: password_set_at terisi, remember_token dirotasi, tercatat password_direset', function () {
    Notification::fake();
    $this->admin->forceFill(['password_set_at' => null, 'remember_token' => 'token-lama'])->save();
    $this->post('/forgot-password', ['email' => $this->admin->email]);
    $token = tokenReset($this->admin);

    $this->post('/reset-password', ['token' => $token, 'email' => $this->admin->email,
        'password' => SANDI_OK, 'password_confirmation' => SANDI_OK])->assertRedirect(route('login'))->assertSessionHasNoErrors();

    $this->admin->refresh();
    expect(Hash::check(SANDI_OK, $this->admin->password))->toBeTrue()
        ->and($this->admin->password_set_at)->not->toBeNull()
        ->and($this->admin->remember_token)->not->toBe('token-lama')
        ->and(Activity::where('event', 'password_direset')->where('causer_id', $this->admin->id)->exists())->toBeTrue();

    // Token sekali pakai
    $this->post('/reset-password', ['token' => $token, 'email' => $this->admin->email,
        'password' => 'Sandi-Lain-2026y', 'password_confirmation' => 'Sandi-Lain-2026y'])->assertSessionHasErrors('email');
});

// ---- aturan password ------------------------------------------------------------------------------------------

dataset('password_ditolak', [
    'password123 (umum)' => ['password123'],
    'Password123 (beda kapital)' => ['Password123'],
    'password bawaan lama' => ['Superpasswd3logi'],
    'bawaan lama lain' => ['passwd3logi'],
    'tanpa angka' => ['sandiaman'],
    'tanpa huruf' => ['2026202620'],
    'terlalu pendek' => ['Ab1'],
    'nama lembaga' => ['trilogika123'],
]);

test('password lemah atau bocor ditolak saat reset', function (string $lemah) {
    Notification::fake();
    $this->post('/forgot-password', ['email' => $this->alumni->email]);
    $token = tokenReset($this->alumni);

    $this->post('/reset-password', ['token' => $token, 'email' => $this->alumni->email,
        'password' => $lemah, 'password_confirmation' => $lemah])->assertSessionHasErrors('password');

    expect(Hash::check($lemah, $this->alumni->fresh()->password))->toBeFalse();
})->with('password_ditolak');

test('password kuat diterima dan pesan galat password berbahasa Indonesia', function () {
    Notification::fake();
    $this->post('/forgot-password', ['email' => $this->alumni->email]);
    $token = tokenReset($this->alumni);

    $this->post('/reset-password', ['token' => $token, 'email' => $this->alumni->email,
        'password' => 'password123', 'password_confirmation' => 'password123']);
    // Kalimat lengkapnya (alasan + arahan) dikunci di PesanPasswordUmumTest; di sini cukup sumbernya benar dan Indonesia.
    expect(session('errors')->first('password'))->toBe(__('validation.password.leaked'))->toContain('terlalu umum');

    $this->post('/reset-password', ['token' => $token, 'email' => $this->alumni->email,
        'password' => 'sandiaman', 'password_confirmation' => 'sandiaman']);
    expect(session('errors')->first('password'))->toContain('angka');

    $this->post('/reset-password', ['token' => $token, 'email' => $this->alumni->email,
        'password' => SANDI_OK, 'password_confirmation' => SANDI_OK])->assertSessionHasNoErrors();
});

test('aturan yang sama berlaku saat ganti password lewat profil dan saat mendaftar', function () {
    $this->actingAs($this->alumni)->from('/profile')->put('/password', [
        'current_password' => 'password', 'password' => 'password123', 'password_confirmation' => 'password123',
    ])->assertSessionHasErrorsIn('updatePassword', 'password');

    auth()->forgetGuards();
    $this->post('/register', [
        'name' => 'Baru', 'email' => 'baru@example.test', 'password' => 'password123', 'password_confirmation' => 'password123',
    ])->assertSessionHasErrors('password');
    expect(User::where('email', 'baru@example.test')->exists())->toBeFalse();
});

test('LeakedDefaultPasswords::isLeaked tidak membedakan kapital dan tidak menolak password acak', function () {
    expect(LeakedDefaultPasswords::isLeaked('SUPERPASSWD3LOGI'))->toBeTrue()
        ->and(LeakedDefaultPasswords::isLeaked('PASSWORD123'))->toBeTrue()
        ->and(LeakedDefaultPasswords::isLeaked(SANDI_OK))->toBeFalse()
        ->and(LeakedDefaultPasswords::isLeaked(''))->toBeFalse()
        ->and(LeakedDefaultPasswords::isLeaked(null))->toBeFalse();
});

// ---- bahasa Indonesia ---------------------------------------------------------------------------------------------

test('email reset password berbahasa Indonesia, berlogo, dan memakai nama Trilogika Edutama', function () {
    Notification::fake();
    $this->post('/forgot-password', ['email' => $this->alumni->email]);

    Notification::assertSentTo($this->alumni, ResetPassword::class, function ($n) {
        $mail = $n->toMail($this->alumni);
        $html = (string) $mail->render();

        expect($mail->subject)->toBe('Reset Password Trilogika Edutama')
            ->and($mail->actionText)->toBe('Reset Password')
            ->and($html)->toContain('Halo, Alumni Satu!')
            ->and($html)->toContain('berlaku 60 menit')
            ->and($html)->toContain('Salam,')
            ->and($html)->toContain('Hak cipta dilindungi')
            ->and($html)->toContain('te-logo-1.png')
            ->and($html)->toContain('Jika tombol "Reset Password" tidak berfungsi')
            ->and($html)->not->toContain('Regards')
            ->and($html)->not->toContain('All rights reserved');

        return true;
    });
});

test('halaman lupa password dan reset berbahasa Indonesia', function () {
    $this->get('/forgot-password')->assertOk()
        ->assertSee('Lupa password?')->assertSee('Kirim Link Reset Password');

    $this->get('/reset-password/abc?email=a@example.test')->assertOk()
        ->assertSee('Konfirmasi Password')->assertSee('Simpan Password Baru')->assertSee('Minimal 8 karakter');
});

// ---- 4.2 reset oleh admin -------------------------------------------------------------------------------------------

test('super-admin mengirim link reset ke admin: notifikasi terkirim, tidak ada password di respons maupun log', function () {
    Notification::fake();
    $hashLama = $this->admin->password;

    $res = $this->actingAs($this->super)->postJson(route('admin.user.send-reset-link', $this->admin))
        ->assertOk()->assertJson(['success' => true]);

    Notification::assertSentTo($this->admin, ResetPassword::class);
    $token = tokenReset($this->admin);

    $log = Activity::where('event', 'reset_password_dikirim')->where('subject_id', $this->admin->id)->firstOrFail();
    $semuaLog = DB::table('activity_log')->get()->map(fn ($r) => json_encode($r))->implode('');

    expect($res->json())->not->toHaveKey('password')
        ->and($res->getContent())->not->toContain($token)
        ->and($log->causer_id)->toBe($this->super->id)
        ->and($semuaLog)->not->toContain($token)
        ->and($semuaLog)->not->toContain('/reset-password/')
        ->and($this->admin->fresh()->password)->toBe($hashLama); // password tidak diubah admin

    // Pemilik akun menyelesaikan sendiri lewat link itu
    auth()->forgetGuards();
    $this->post('/reset-password', ['token' => $token, 'email' => $this->admin->email,
        'password' => SANDI_OK, 'password_confirmation' => SANDI_OK])->assertSessionHasNoErrors();
    expect(Hash::check(SANDI_OK, $this->admin->fresh()->password))->toBeTrue();
});

test('admin biasa: kirim link reset ke admin lain 403, ke super-admin 403, ke alumni sukses', function () {
    Notification::fake();
    $adminLain = resetUser('admin', 'Admin Lain');

    $this->actingAs($this->admin)->postJson(route('admin.user.send-reset-link', $adminLain))->assertForbidden();
    $this->actingAs($this->admin)->postJson(route('admin.user.send-reset-link', $this->super))->assertForbidden();
    $this->actingAs($this->admin)->postJson(route('admin.user.copy-reset-link', $adminLain))->assertForbidden();
    Notification::assertNothingSent();

    $this->actingAs($this->admin)->postJson(route('admin.user.send-reset-link', $this->alumni))->assertOk();
    Notification::assertSentTo($this->alumni, ResetPassword::class);
});

test('alumni dan tamu tidak bisa mengirim link reset', function () {
    Notification::fake();

    $this->actingAs($this->alumni)->postJson(route('admin.user.send-reset-link', $this->admin))->assertForbidden();
    auth()->forgetGuards();
    $this->postJson(route('admin.user.send-reset-link', $this->admin))->assertUnauthorized();

    Notification::assertNothingSent();
});

test('link reset ditolak untuk akun ter-suspend dan akun yang belum aktivasi', function () {
    Notification::fake();
    $suspended = resetUser('alumni', 'Suspended');
    $suspended->forceFill(['suspended_at' => now()])->save();
    $belum = resetUser('admin', 'Belum');
    $belum->forceFill(['password_set_at' => null])->save();

    $this->actingAs($this->super)->postJson(route('admin.user.send-reset-link', $suspended))->assertStatus(422);
    $this->actingAs($this->super)->postJson(route('admin.user.send-reset-link', $belum))
        ->assertStatus(422)->assertJsonPath('error', fn ($e) => str_contains($e, 'Kirim Ulang Undangan'));
    $this->actingAs($this->super)->postJson(route('admin.user.copy-reset-link', $suspended))->assertStatus(422);

    Notification::assertNothingSent();
});

test('email reset gagal terkirim: pesan jelas dan tercatat gagal', function () {
    Event::listen(NotificationSending::class, fn () => throw new RuntimeException('smtp mati'));

    $this->actingAs($this->super)->postJson(route('admin.user.send-reset-link', $this->alumni))
        ->assertStatus(422)->assertJsonPath('error', fn ($e) => str_contains($e, 'Salin Link Reset'));

    expect(Activity::where('event', 'reset_password_gagal_dikirim')->where('subject_id', $this->alumni->id)->exists())->toBeTrue();
});

test('salin link reset: tampil sekali, berlaku 60 menit, mencabut link lama, tercatat tanpa token', function () {
    $lama = $this->actingAs($this->super)->postJson(route('admin.user.copy-reset-link', $this->alumni))
        ->assertOk()->assertJsonPath('expires_in_minutes', 60)->json('url');
    $baru = $this->actingAs($this->super)->postJson(route('admin.user.copy-reset-link', $this->alumni))->json('url');

    $tokenDari = fn (string $url) => basename(parse_url($url, PHP_URL_PATH));
    expect($tokenDari($lama))->not->toBe($tokenDari($baru));

    auth()->forgetGuards();
    // Link lama sudah dicabut
    $this->post('/reset-password', ['token' => $tokenDari($lama), 'email' => $this->alumni->email,
        'password' => SANDI_OK, 'password_confirmation' => SANDI_OK])->assertSessionHasErrors('email');

    $log = DB::table('activity_log')->where('event', 'reset_password_link_disalin')->pluck('properties')->implode(' ');
    expect(Activity::where('event', 'reset_password_link_disalin')->count())->toBe(2)
        ->and($log)->not->toContain($tokenDari($baru));

    // Link baru: berlaku sebelum 60 menit, mati sesudahnya
    $this->travel(61)->minutes();
    $this->post('/reset-password', ['token' => $tokenDari($baru), 'email' => $this->alumni->email,
        'password' => SANDI_OK, 'password_confirmation' => SANDI_OK])->assertSessionHasErrors('email');
});

test('tombol reset di tabel user: super-admin untuk semua, admin biasa hanya alumni/guest', function () {
    $dt = function () {
        $param = [
            'draw' => 1, 'start' => 0, 'length' => 50, 'search' => ['value' => ''],
            'order' => [['column' => 0, 'dir' => 'desc']],
            'columns' => [['data' => 'DT_RowIndex'], ['data' => 'name'], ['data' => 'email'],
                ['data' => 'role', 'orderable' => 'false'], ['data' => 'status', 'orderable' => 'false'], ['data' => 'action', 'orderable' => 'false']],
        ];

        return collect($this->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
            ->get(route('admin.user.index').'?'.http_build_query($param))->assertOk()->json('data'))->keyBy('email');
    };

    $this->actingAs($this->super);
    $rows = $dt();
    expect($rows[$this->admin->email]['action'])->toContain('btn-send-reset')->toContain('btn-reset-link')
        ->and($rows[$this->alumni->email]['action'])->toContain('btn-send-reset');

    $this->actingAs($this->admin);
    $rows = $dt();
    expect($rows[$this->alumni->email]['action'])->toContain('btn-send-reset')
        ->and($rows[$this->super->email]['action'])->not->toContain('btn-send-reset');
});

// ---- 4.3 reset alumni -----------------------------------------------------------------------------------------------

test('resetAlumniPassword tidak lagi membuat atau mengembalikan password', function () {
    Notification::fake();
    $hashLama = $this->alumni->password;

    $res = $this->actingAs($this->admin)->postJson(route('admin.alumni.reset-password', $this->alumni->id))->assertOk();

    expect($res->json())->not->toHaveKey('password')
        ->and($res->json('success'))->toBeTrue()
        ->and($this->alumni->fresh()->password)->toBe($hashLama);
    Notification::assertSentTo($this->alumni, ResetPassword::class);
});

test('view daftar referral tidak lagi menampilkan modal password baru', function () {
    $html = $this->actingAs($this->admin)->get(route('admin.referral-code.index'))->assertOk()->getContent();

    expect($html)->not->toContain('pwdToCopy')->not->toContain('Password Baru')->not->toContain('credentialsModal');
});

// ---- 4.4 LMS ---------------------------------------------------------------------------------------------------------

test('reset password LMS tercatat tanpa credentials dari respons LMS', function () {
    config(['services.lms.url' => 'https://lms.example.test/api', 'services.lms.api_key' => 'kunci-uji']);
    Http::fake([
        'lms.example.test/*' => Http::response(['credentials' => ['email' => 'peserta@example.test', 'password' => 'RahasiaLms-7788']]),
    ]);

    $this->actingAs($this->super)->post(route('admin.enrollment.reset-password'), ['email' => 'peserta@example.test'])
        ->assertRedirect();

    $log = Activity::where('event', 'reset_password_lms')->firstOrFail();
    $semua = DB::table('activity_log')->get()->map(fn ($r) => json_encode($r))->implode('');

    expect($log->properties['email'])->toBe('peserta@example.test')
        ->and($log->properties['berhasil'])->toBeTrue()
        ->and($semua)->not->toContain('RahasiaLms-7788')
        ->and($semua)->not->toContain('credentials');
});

// ---- 4.5 putus sesi ---------------------------------------------------------------------------------------------------

test('sesi lama ditolak setelah password berubah lewat reset, sesi dengan password yang sama tetap jalan', function () {
    Notification::fake();
    $hashSesiLama = $this->admin->password;

    // Kontrol: sesi yang menyimpan hash password saat ini tetap diterima
    $this->actingAs($this->admin->fresh())->withSession(['password_hash_web' => $hashSesiLama])
        ->get(route('admin.user.index'))->assertOk();

    // Password berubah lewat reset oleh pemiliknya
    auth()->forgetGuards();
    $this->post('/forgot-password', ['email' => $this->admin->email]);
    $this->post('/reset-password', ['token' => tokenReset($this->admin), 'email' => $this->admin->email,
        'password' => SANDI_OK, 'password_confirmation' => SANDI_OK])->assertSessionHasNoErrors();
    auth()->forgetGuards();
    $this->flushSession();

    // Sesi lama (menyimpan hash lama) ditolak pada request berikutnya
    $this->actingAs($this->admin->fresh())->withSession(['password_hash_web' => $hashSesiLama])
        ->get(route('admin.user.index'))->assertRedirect(route('login'));
    $this->assertGuest();
});

test('sesi lama alumni juga ditolak setelah password berubah', function () {
    $hashLama = $this->alumni->password;
    $this->alumni->forceFill(['password' => Hash::make(SANDI_OK)])->save();

    $this->actingAs($this->alumni->fresh())->withSession(['password_hash_web' => $hashLama])
        ->get(route('alumni.dashboard'))->assertRedirect(route('login'));
});

test('ganti password lewat profil memutus sesi lain tetapi tidak sesi ini', function () {
    $hashLama = $this->admin->password;

    $this->actingAs($this->admin)->withSession(['password_hash_web' => $hashLama])
        ->from('/profile')->put('/password', [
            'current_password' => 'password', 'password' => SANDI_OK, 'password_confirmation' => SANDI_OK,
        ])->assertSessionHasNoErrors()->assertRedirect('/profile');

    $this->admin->refresh();
    expect(Hash::check(SANDI_OK, $this->admin->password))->toBeTrue()
        ->and($this->admin->password)->not->toBe($hashLama)
        ->and($this->admin->password_set_at)->not->toBeNull();

    // Perangkat lain yang masih memegang hash lama ditolak
    auth()->forgetGuards();
    $this->flushSession();
    $this->actingAs($this->admin->fresh())->withSession(['password_hash_web' => $hashLama])
        ->get(route('admin.user.index'))->assertRedirect(route('login'));
});
