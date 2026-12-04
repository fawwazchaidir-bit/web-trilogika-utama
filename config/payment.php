<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Payment Channels Configuration
    |--------------------------------------------------------------------------
    |
    | Konfigurasi metode pembayaran dan biaya admin masing-masing.
    | type:
    |  - 'flat'          = nominal tetap (fee).
    |  - 'percent_gross' = persen dari TOTAL bayar (harga + biaya layanan), karena
    |                      Midtrans memotong MDR dari total. MDR dan PPN-nya diisi dari
    |                      env sesuai kontrak; perhitungan ada di
    |                      App\Services\Payment\AdminFeeCalculator.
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
            'type' => 'percent_gross',
            'mdr' => (float) env('PAYMENT_QRIS_MDR', 0.007), // tarif Midtrans sesuai kontrak
            'vat' => (float) env('PAYMENT_VAT_RATE', 0.11), // PPN atas MDR; 0 bila tidak dikenai
            // QRIS murni: satu tarif untuk semua aplikasi (bukan GoPay/ShopeePay yang tarifnya beda)
            'enabled_payments' => ['other_qris'],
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
