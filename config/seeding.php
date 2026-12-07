<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Password Akun Bawaan Seeder
    |--------------------------------------------------------------------------
    |
    | Dipakai UserSeeder untuk akun bawaan yang BELUM ada. Jangan pernah menulis
    | nilai password di repo; isi lewat environment (lihat .env.example).
    | Bila kosong: di production seeder berhenti, di non-production dibuat
    | password acak yang dicetak sekali ke konsol.
    |
    | Disimpan di config (bukan env() di seeder) supaya tetap terbaca ketika
    | config di-cache (php artisan config:cache).
    |
    */

    'passwords' => [
        'super_admin' => env('SEED_SUPERADMIN_PASSWORD'),
        'admin' => env('SEED_ADMIN_PASSWORD'),
        'guest' => env('SEED_GUEST_PASSWORD'),
    ],
];
