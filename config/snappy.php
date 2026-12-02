<?php

return [

    // 'pdf' => [
    //     'enabled' => true,
    //     'binary'  => env('WKHTML_PDF_BIN'),
    //     'timeout' => 180,
    //     'options' => [
    //         'enable-local-file-access' => true,
    //         'dpi' => 300,
    //     ],
    // ],

    'pdf' => [
    'enabled' => true,
    'binary'  => env('WKHTML_PDF_BIN'),
    'timeout' => false,   // ← PENTING
    'options' => [
        'enable-local-file-access' => true,
        // 'no-stop-slow-scripts' => true,
        'javascript-delay' => 300,
        // 'ignore-load-errors' => true,
        // 'disable-smart-shrinking' => false,
        'dpi' => 300,      // turunkan, agar lebih cepat
        ],
    ],

    'image' => [
        'enabled' => true,
        'binary'  => env('WKHTML_IMG_BIN'),
        'timeout' => 180,
        'options' => [],
    ],

];
