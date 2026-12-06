<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tandai halaman sebagai tidak boleh diindeks mesin pencari.
 *
 * Dipasang pada halaman transaksional/privat (pendaftaran, pembayaran, landing iklan,
 * login/registrasi, validasi sertifikat). Dua lapis: meta robots di HTML
 * (lewat seo()->noindex(), dicetak layout) dan header X-Robots-Tag, supaya tetap
 * berlaku untuk respons non-HTML (JSON/PDF) dan halaman yang tidak memakai layout depan.
 *
 * Penting: jangan juga memblokir path ini di robots.txt. Bila crawler dilarang
 * membuka halaman, ia tidak pernah melihat noindex dan URL bisa tetap muncul di hasil.
 */
class NoIndex
{
    public function handle(Request $request, Closure $next): Response
    {
        seo()->noindex();

        $response = $next($request);
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
