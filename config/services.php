<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */
    'github' => [
        'client_id' => env('GITHUB_CLIENT_ID'),
        'client_secret' => env('GITHUB_CLIENT_SECRET'),
        'redirect' => env('GITHUB_CLIENT_REDIRECT'),
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_CLIENT_REDIRECT'),
        'ads_id' => env('GOOGLE_ADS_AW_ID'),
        'ads_conversion_label' => env('GOOGLE_ADS_CONVERSION_LABEL'),
    ],

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    /*
    | API key yang wajib dikirim di header X-API-Key. Satu kunci per klien
    | (lihat ValidateApiKey), tanpa nilai default: bila kosong, ditolak.
    | - apl.api_key           : aplikasi LSP, hanya /api/peserta/*
    | - lms.incoming_api_key  : LMS, hanya /api/lms/*
    */
    'apl' => [
        'api_key' => env('APL_API_KEY'),
    ],

    /*
    | Integrasi LMS.
    | - url / api_key   : dipakai web utama saat memanggil API LMS.
    | - login_url       : alamat halaman login peserta LMS (opsional). Kosong =
    |                     {asal LMS_API_URL}/login, lihat LmsService::loginUrl().
    | - webhook_secret  : kunci HMAC-SHA256 untuk memverifikasi webhook
    |                     yang dikirim LMS ke /api/webhooks/lms/course-update.
    | - webhook_tolerance: selisih maksimum (detik) X-LMS-Timestamp vs jam
    |                     server, untuk menolak replay.
    */
    'lms' => [
        'url' => env('LMS_API_URL'),
        'api_key' => env('LMS_API_KEY'),
        'login_url' => env('LMS_LOGIN_URL'),
        'incoming_api_key' => env('PESERTA_API_KEY'),
        'webhook_secret' => env('LMS_WEBHOOK_SECRET'),
        'webhook_tolerance' => (int) env('LMS_WEBHOOK_TOLERANCE', 300),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

];
