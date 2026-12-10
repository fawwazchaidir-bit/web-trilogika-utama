<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class ValidateApiKey
{
    /** Satu kunci per klien, supaya bocornya satu kunci tidak membuka endpoint klien lain. */
    private const KLIEN = [
        'apl' => ['config' => 'services.apl.api_key', 'env' => 'APL_API_KEY'],
        'lms' => ['config' => 'services.lms.incoming_api_key', 'env' => 'PESERTA_API_KEY'],
    ];

    /**
     * Validasi header X-API-Key untuk endpoint server-to-server.
     *
     * Jika kunci klien itu belum diisi, semua request ditolak (fail-closed),
     * bukan menerima nilai default.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     * @param  string  $klien  'apl' (aplikasi LSP) atau 'lms'
     */
    public function handle(Request $request, Closure $next, string $klien = 'apl'): Response
    {
        ['config' => $config, 'env' => $env] = self::KLIEN[$klien];

        $valid = (string) config($config);
        $given = (string) $request->header('X-API-Key');

        if ($valid === '') {
            // Salah konfigurasi (bukan serangan): beri tahu operator tanpa
            // mencetak secret apa pun, dan tetap tolak request.
            Log::warning("API key server-to-server belum dikonfigurasi ({$env} kosong); request ditolak", [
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
