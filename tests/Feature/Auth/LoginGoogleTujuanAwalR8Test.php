<?php

use App\Models\User;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Spatie\Permission\Models\Role;

/**
 * R8: login Google mengabaikan halaman tujuan awal (selalu ke dashboard),
 * padahal login email+password sudah memakai redirect()->intended().
 */
beforeEach(function () {
    foreach (['super-admin', 'admin', 'guest', 'alumni'] as $nama) {
        Role::findOrCreate($nama);
    }
});

function r8SiapkanGoogle(string $email = 'peserta@example.test'): void
{
    $user = (new SocialiteUser)->map(['id' => 'g-r8', 'name' => 'Peserta Google', 'email' => $email]);
    $user->user = ['email' => $email, 'verified_email' => true];

    $driver = Mockery::mock();
    $driver->shouldReceive('user')->once()->andReturn($user);
    Socialite::shouldReceive('driver')->with('google')->once()->andReturn($driver);
}

test('R8: login Google kembali ke halaman tujuan awal', function () {
    r8SiapkanGoogle();

    $this->withSession(['url.intended' => url('/profile')])
        ->get('/auth/google/callback')
        ->assertRedirect(url('/profile'));

    $this->assertAuthenticated();
});

test('R8: alur nyata, halaman terlindungi lalu login Google, kembali ke halaman itu', function () {
    $this->get('/profile')->assertRedirect(route('login'));

    r8SiapkanGoogle();

    $this->get('/auth/google/callback')->assertRedirect(url('/profile'));
});

test('R8: tanpa tujuan awal, login Google tetap ke dashboard', function () {
    r8SiapkanGoogle();

    $this->get('/auth/google/callback')->assertRedirect(route('dashboard'));

    expect(User::where('email', 'peserta@example.test')->exists())->toBeTrue();
});
