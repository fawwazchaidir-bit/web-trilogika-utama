<?php

use App\Providers\RouteServiceProvider;
use Spatie\Permission\Models\Role;

test('registration screen can be rendered', function () {
    $response = $this->get('/register');

    $response->assertStatus(200);
});

test('new users can register', function () {
    // Di production role di-seed; di DB test harus dibuat dulu.
    Role::findOrCreate('guest');

    $response = $this->post('/register', [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'Sandi-Uji-2026',
        'password_confirmation' => 'Sandi-Uji-2026',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(RouteServiceProvider::HOME);
});
