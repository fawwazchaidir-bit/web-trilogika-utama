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

    // Legacy flat fee (untuk backward compatibility)
    'admin_fee' => env('PAYMENT_ADMIN_FEE', 4440),
];
