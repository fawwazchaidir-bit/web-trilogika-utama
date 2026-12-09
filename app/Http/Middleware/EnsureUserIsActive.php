<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Akun ter-suspend langsung terlempar pada request berikutnya, apa pun cara loginnya
 * (password, Google, remember-me). Dipasang di grup `web` agar mencakup admin maupun alumni.
 */
class EnsureUserIsActive
{
    public const PESAN = 'Akun Anda dinonaktifkan. Hubungi super-admin.';

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('web')->user();

        if ($user && $user->isSuspended()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            if ($request->expectsJson()) {
                return response()->json(['message' => self::PESAN], 401);
            }

            return redirect()->route('login')->withErrors(['email' => self::PESAN]);
        }

        return $next($request);
    }
}
