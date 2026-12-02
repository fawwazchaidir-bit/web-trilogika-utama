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
        'enabled' => env('META_PIXEL_ENABLED', false),
        'pixel_id' => env('META_PIXEL_ID'),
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
