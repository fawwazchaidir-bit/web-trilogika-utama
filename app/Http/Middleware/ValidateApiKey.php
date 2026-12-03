<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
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

        if ($valid === '') {
            // Salah konfigurasi (bukan serangan): beri tahu operator tanpa
            // mencetak secret apa pun, dan tetap tolak request.
            Log::warning('API key server-to-server belum dikonfigurasi (PESERTA_API_KEY kosong); request ditolak', [
                'path' => $request->path(),
                'ip' => $request->ip(),
            ]);
        }

        if ($valid === '' || ! hash_equals($valid, $given)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        return $next($request);
    }
}
