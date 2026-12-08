<?php

use App\Models\User;
use App\Providers\RouteServiceProvider;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;

/**
 * Pembatas sisi PERMINTAAN untuk POST /login. (Pembatas sisi tulis log ada di ActivityLogBanjirTest.)
 */
beforeEach(function () {
    Role::findOrCreate('alumni');
    Activity::query()->delete();
});

test('POST login dibatasi per IP: lewat batas mendapat 429 berbahasa Indonesia, IP lain tidak terganggu', function () {
    $ip = ['REMOTE_ADDR' => '203.0.113.77'];

    // Email bukan format email: ditolak validasi (302) tanpa memeriksa akun, tetapi tetap dihitung oleh throttle.
    foreach (range(1, RouteServiceProvider::LOGIN_PER_MINUTE) as $i) {
        $this->withServerVariables($ip)
            ->post('/login', ['email' => "acak-{$i}", 'password' => 'x'])
            ->assertStatus(302);
    }

    $this->withServerVariables($ip)
        ->post('/login', ['email' => 'acak-x@example.test', 'password' => 'x'])
        ->assertStatus(429)
        ->assertSee('Terlalu banyak permintaan')
        ->assertDontSee('Too Many Attempts');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.78'])
        ->post('/login', ['email' => 'acak-y', 'password' => 'x'])
        ->assertStatus(302);
});

test('batas login cukup longgar untuk banyak pengguna sah di belakang satu NAT kantor', function () {
    expect(RouteServiceProvider::LOGIN_PER_MINUTE)->toBeGreaterThanOrEqual(20)
        ->and(RouteServiceProvider::LOGIN_PER_HOUR)->toBeGreaterThanOrEqual(200);

    foreach (range(1, 15) as $i) {
        $user = User::factory()->create(['email' => "staf-{$i}@example.test"]);
        $user->assignRole('alumni');

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.90'])
            ->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect();
        $this->assertAuthenticatedAs($user);

        $this->post('/logout');
    }
});

test('login dengan email di atas 255 karakter ditolak validasi dan tidak masuk log', function () {
    $panjang = str_repeat('a', 300).'@example.test';

    $this->post('/login', ['email' => $panjang, 'password' => 'x'])->assertSessionHasErrors('email');

    expect(Activity::count())->toBe(0);
});

// ---- jalur tulis oleh pihak tanpa login -----------------------------------------------------------------
