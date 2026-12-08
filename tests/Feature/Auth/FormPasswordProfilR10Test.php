<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

/**
 * R10: form ganti password di profil dulu disembunyikan untuk semua akun yang terhubung
 * Google, walau akun itu sudah membuat password. Penentunya harus ada tidaknya password.
 */
beforeEach(function () {
    foreach (['super-admin', 'admin', 'guest', 'alumni'] as $nama) {
        Role::findOrCreate($nama);
    }
});

function r10Akun(bool $google, bool $punyaPassword, string $role = 'guest'): User
{
    $user = User::factory()->create($punyaPassword ? [] : ['password' => null]);
    $user->assignRole($role);

    if ($google) {
        $user->socialAccounts()->create(['provider_id' => 'g-'.$user->id, 'provider_name' => 'google']);
    }

    return $user;
}

const R10_ACTION_GANTI_PASSWORD = 'action="%s"';

test('R10: akun Google yang sudah punya password melihat form ganti password di profil', function () {
    $user = r10Akun(google: true, punyaPassword: true);

    $this->actingAs($user)->get(route('profile.edit'))
        ->assertOk()
        ->assertSee(sprintf(R10_ACTION_GANTI_PASSWORD, route('password.update')), false);
});

test('R10: akun Google tanpa password tidak melihat form ganti password di profil', function () {
    $user = r10Akun(google: true, punyaPassword: false);

    $this->actingAs($user)->get(route('profile.edit'))
        ->assertOk()
        ->assertDontSee(sprintf(R10_ACTION_GANTI_PASSWORD, route('password.update')), false);
});

test('R10: akun biasa ber-password tetap melihat form ganti password', function () {
    $user = r10Akun(google: false, punyaPassword: true);

    $this->actingAs($user)->get(route('profile.edit'))
        ->assertOk()
        ->assertSee(sprintf(R10_ACTION_GANTI_PASSWORD, route('password.update')), false);
});

test('R10: akun tanpa password dan tanpa Google tidak melihat form ganti password', function () {
    $user = r10Akun(google: false, punyaPassword: false);

    $this->actingAs($user)->get(route('profile.edit'))
        ->assertOk()
        ->assertDontSee(sprintf(R10_ACTION_GANTI_PASSWORD, route('password.update')), false);
});

test('R10: akun Google ber-password benar-benar bisa mengganti password lewat profil', function () {
    $user = r10Akun(google: true, punyaPassword: true);

    $this->actingAs($user)->from(route('profile.edit'))
        ->put(route('password.update'), [
            'current_password' => 'password',
            'password' => 'password-baru-123',
            'password_confirmation' => 'password-baru-123',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    expect(Hash::check('password-baru-123', $user->fresh()->password))->toBeTrue();
});

test('R10: alumni Google ber-password melihat form ubah password di pengaturan', function () {
    $user = r10Akun(google: true, punyaPassword: true, role: 'alumni');

    $this->actingAs($user)->get(route('alumni.settings'))
        ->assertOk()
        ->assertSee(sprintf(R10_ACTION_GANTI_PASSWORD, route('alumni.update-password')), false);
});

test('R10: alumni Google tanpa password diberi arahan, bukan form yang pasti gagal', function () {
    $user = r10Akun(google: true, punyaPassword: false, role: 'alumni');

    $this->actingAs($user)->get(route('alumni.settings'))
        ->assertOk()
        ->assertDontSee(sprintf(R10_ACTION_GANTI_PASSWORD, route('alumni.update-password')), false)
        ->assertSee('gunakan tautan lupa password di halaman login')
        ->assertDontSee('Lupa Password');
});

test('R10: petunjuk lupa password merujuk tautan yang memang ada di halaman login, tanpa bergantung pada labelnya', function () {
    $this->get('/login')
        ->assertOk()
        ->assertSee('href="'.route('password.request').'"', false);
});

test('R10: alumni tanpa password yang mengirim form ubah password ditolak dengan arahan jelas', function () {
    $user = r10Akun(google: true, punyaPassword: false, role: 'alumni');

    $this->actingAs($user)->from(route('alumni.settings'))
        ->put(route('alumni.update-password'), [
            'current_password' => 'apa-saja',
            'password' => 'password-baru-123',
            'password_confirmation' => 'password-baru-123',
        ])
        ->assertRedirect(route('alumni.settings'))
        ->assertSessionHasErrors('current_password');

    expect(session('errors')->first('current_password'))
        ->toContain('gunakan tautan lupa password di halaman login')
        ->not->toContain('Lupa Password');
    expect($user->fresh()->password)->toBeNull();
});

test('R10: alumni ber-password tetap bisa mengganti password', function () {
    $user = r10Akun(google: false, punyaPassword: true, role: 'alumni');

    $this->actingAs($user)->from(route('alumni.settings'))
        ->put(route('alumni.update-password'), [
            'current_password' => 'password',
            'password' => 'password-baru-123',
            'password_confirmation' => 'password-baru-123',
        ])
        ->assertSessionHasNoErrors();

    expect(Hash::check('password-baru-123', $user->fresh()->password))->toBeTrue();
});
