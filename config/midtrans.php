<?php

/*
|--------------------------------------------------------------------------
| Midtrans
|--------------------------------------------------------------------------
|
| Semua akses ke kredensial Midtrans WAJIB lewat config('midtrans.*'),
| bukan env(). Setelah `php artisan config:cache`, env() di luar folder
| config/ mengembalikan null sehingga server key kosong dan sinkronisasi
| status pembayaran gagal diam-diam.
|
*/

return [
    'server_key' => env('MIDTRANS_SERVER_KEY'),
    'client_key' => env('MIDTRANS_CLIENT_KEY'),
    'is_production' => filter_var(env('MIDTRANS_IS_PRODUCTION', false), FILTER_VALIDATE_BOOLEAN),
    'is_sanitized' => filter_var(env('MIDTRANS_IS_SANITIZED', true), FILTER_VALIDATE_BOOLEAN),
    'is_3ds' => filter_var(env('MIDTRANS_IS_3DS', true), FILTER_VALIDATE_BOOLEAN),

    // URL script Snap.js (sandbox / production)
    'snap_url' => env(
        'MIDTRANS_URI',
        filter_var(env('MIDTRANS_IS_PRODUCTION', false), FILTER_VALIDATE_BOOLEAN)
            ? 'https://app.midtrans.com/snap/snap.js'
            : 'https://app.sandbox.midtrans.com/snap/snap.js'
    ),

    /*
    | Rekonsiliasi otomatis (command payments:sync-pending)
    | Pesanan berstatus process_* yang lebih muda dari batas ini akan dicek
    | ulang statusnya ke Midtrans secara berkala.
    */
    'reconcile_lookback_hours' => (int) env('MIDTRANS_RECONCILE_LOOKBACK_HOURS', 72),
];
