<?php

namespace App\Http\Controllers;

/**
 * /robots.txt dinamis, supaya baris Sitemap selalu memakai domain kanonik dan staging
 * (SEO_ALLOW_INDEXING=false) otomatis menutup seluruh situs.
 *
 * Halaman transaksional (/daftar, /pay-program, /meta, login) SENGAJA tidak di-Disallow di sini:
 * mereka dilindungi noindex, dan crawler harus boleh membukanya agar noindex terbaca.
 * Disallow hanya untuk area yang memang tidak pernah untuk publik.
 */
class RobotsController extends Controller
{
    private const DISALLOW = [
        '/admin/',
        '/alumni/',
        '/api/',
        '/auth/',
        '/dashboard',
        '/profile',
        '/apl-01',
        '/from-app',
        '/form-app',
        '/bukti-persyaratan',
        '/daftar-sertifikasi',
        '/show-sertifikasi/',
    ];

    public function __invoke()
    {
        $lines = ['User-agent: *'];

        if (! config('seo.allow_indexing')) {
            $lines[] = 'Disallow: /';
        } else {
            foreach (self::DISALLOW as $path) {
                $lines[] = 'Disallow: '.$path;
            }
            $lines[] = '';
            $lines[] = 'Sitemap: '.seo()->absolute('/sitemap.xml');
        }

        return response(implode("\n", $lines)."\n", 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
