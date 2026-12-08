<?php

namespace App\Listeners;

use Illuminate\Auth\Events\Login;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\Auth;

/**
 * Catat hash password akun ke sesi pada saat login, bukan menunggu request terproteksi pertama.
 *
 * Mengapa: middleware auth.session (AuthenticateSession) baru menulis kunci password_hash_<guard> pada request
 * pertama yang melewatinya. Perangkat yang sudah login tetapi belum membuka halaman terproteksi (mis. tab
 * login dibiarkan, atau peramban lain yang belum sempat memuat dashboard) belum punya hash di sesinya. Bila
 * pemilik akun mengganti password di perangkat lain pada jeda itu, request pertama perangkat tersebut mencatat
 * hash BARU sebagai miliknya, jadi sesi yang dibuat dengan password lama lolos dan tetap hidup. Dengan hash
 * tercatat sejak login, hash itu sudah tidak cocok dan auth.session memutusnya.
 *
 * Semua jalur login (form, daftar, Google, cookie "remember") melewati SessionGuard::login() sehingga memicu
 * event ini. Akun tanpa password (login Google yang belum pernah mengatur password) dilewati: auth.session
 * sendiri tidak punya hash untuk dibandingkan pada akun seperti itu.
 */
class CatatHashPasswordDiSesi
{
    public function handle(Login $event): void
    {
        $guard = Auth::guard($event->guard);
        $hash = $event->user->getAuthPassword();

        if (! $guard instanceof SessionGuard || ! is_string($hash) || $hash === '') {
            return;
        }

        $guard->getSession()->put('password_hash_'.$event->guard, $hash);
    }
}
