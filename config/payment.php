<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Payment Channels Configuration
    |--------------------------------------------------------------------------
    |
    | Konfigurasi metode pembayaran dan biaya admin masing-masing.
    | type: 'flat' = nominal tetap, 'percent' = persentase dari harga
    |
    */

    'channels' => [
        'bank_transfer' => [
            'label' => 'Transfer Bank',
            'fee' => 4440,
            'type' => 'flat',
            // 'enabled_payments' => ['bca_va', 'bni_va', 'bri_va', 'echannel', 'permata_va'],
            'enabled_payments' => ['bank_transfer'],
        ],
        'qris' => [
            'label' => 'QRIS',
            'fee' => 0.007, // 0.7%
            'type' => 'percent',
            'enabled_payments' => ['gopay', 'shopeepay'],
            // 'enabled_payments' => ['qris'],
        ],
    ],

    /*
    | Kuota kode promo/referral dihitung saat pembayaran LUNAS, bukan saat
    | pendaftaran. Supaya kuota tidak "jebol" oleh banyak orang yang
    | mendaftar bersamaan, pesanan yang belum dibayar dan masih lebih muda
    | dari batas ini dianggap "memesan" (reserve) satu slot kuota.
    | Samakan dengan masa berlaku pembayaran Midtrans (default 24 jam).
    */
    'promo_reservation_hours' => (int) env('PROMO_RESERVATION_HOURS', 24),

    // Legacy flat fee (untuk backward compatibility)
    'admin_fee' => env('PAYMENT_ADMIN_FEE', 4440),
];
