<?php

namespace App\Support\Seo;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * URL lama yang sudah tidak punya route: bila ada di peta config('seo.redirects'),
 * dialihkan 301 ke tujuan barunya (menyelamatkan peringkat/tautan lama); selain itu 404 biasa.
 *
 * Dipanggil dari Exceptions\Handler hanya saat route tidak ditemukan, jadi 404 tidak membuat
 * sesi baru untuk setiap bot dan metode non-GET tidak berubah menjadi 405.
 */
class LegacyRedirects
{
    public static function for(Request $request): ?RedirectResponse
    {
        if (! $request->isMethod('GET') && ! $request->isMethod('HEAD')) {
            return null;
        }

        $map = (array) config('seo.redirects', []);
        $target = $map['/'.ltrim($request->path(), '/')] ?? null;

        if (! is_string($target) || $target === '') {
            return null;
        }

        $query = $request->getQueryString();

        return redirect()->to($target.($query ? (str_contains($target, '?') ? '&' : '?').$query : ''), 301);
    }
}
