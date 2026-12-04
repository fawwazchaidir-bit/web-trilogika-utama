<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Meta Pixel Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for Meta (Facebook) Pixel tracking.
    | Enable this to track user behavior across your website.
    |
    */
    'meta_pixel' => [
        // Saklar utama: mematikan SEMUA pixel (global, per program, per iklan), termasuk <noscript>.
        'enabled' => filter_var(env('META_PIXEL_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'pixel_id' => env('META_PIXEL_ID'),
        // Pixel hanya menyala bila APP_ENV=production, supaya lokal/staging tidak mencemari dataset produksi.
        // Isi true hanya untuk menguji dengan dataset uji khusus.
        'allow_non_production' => filter_var(env('META_PIXEL_ALLOW_NON_PRODUCTION', false), FILTER_VALIDATE_BOOLEAN),
    ],

    /*
    |--------------------------------------------------------------------------
    | Google Analytics Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for Google Analytics tracking.
    | You can add your GA tracking ID here for future use.
    |
    */
    'google_analytics' => [
        'enabled' => env('GA_ENABLED', false),
        'tracking_id' => env('GA_TRACKING_ID', ''),
    ],

    /*
    |--------------------------------------------------------------------------
    | Google Tag Manager Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for Google Tag Manager.
    | You can add your GTM container ID here for future use.
    |
    */
    'google_tag_manager' => [
        'enabled' => env('GTM_ENABLED', false),
        'container_id' => env('GTM_CONTAINER_ID', ''),
    ],
];
