<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ValidateApiKey
{
    /**
     * Validasi header X-API-Key untuk endpoint server-to-server (APL & LMS).
     *
     * Jika PESERTA_API_KEY belum diisi, semua request ditolak (fail-closed),
     * bukan menerima nilai default.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $valid = (string) config('services.apl.api_key');
        $given = (string) $request->header('X-API-Key');

        if ($valid === '' || ! hash_equals($valid, $given)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        return $next($request);
    }
}
