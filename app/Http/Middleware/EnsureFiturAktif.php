<?php

namespace App\Http\Middleware;

use App\Support\FiturModul;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Penjaga tombol ON/OFF modul: alias "fitur" di App\Http\Kernel.
 *
 *  - fitur:surat        modul nonaktif = tolak semua orang, termasuk super-admin (rute yang mengubah data);
 *  - fitur:surat,arsip  modul nonaktif = hanya super-admin yang lolos, baca-saja (arsip). Request ditandai
 *                       $request->attributes 'mode_arsip' = true supaya view menyembunyikan tombol ubah.
 *
 * Modul yang tidak ada di FiturModul::DAFTAR, atau mode selain "arsip", melempar InvalidArgumentException pada SETIAP
 * request (bukan hanya saat nonaktif): salah konfigurasi developer harus terlihat, bukan diam-diam meloloskan atau
 * menolak.
 *
 * Penolakan terjadi SEBELUM pengikatan model route ({surat}) karena Kernel menaruh middleware ini di depan
 * SubstituteBindings pada $middlewarePriority: admin tidak bisa membedakan surat ada atau tidak lewat 404 versus redirect.
 */
class EnsureFiturAktif
{
    public const MODE_ARSIP = 'arsip';

    /** Nama atribut request yang menandai halaman arsip baca-saja (view: request()->attributes->get('mode_arsip')). */
    public const ATRIBUT_MODE_ARSIP = 'mode_arsip';

    public function handle(Request $request, Closure $next, string $modul, ?string $mode = null): Response
    {
        if ($mode !== null && $mode !== self::MODE_ARSIP) {
            throw new InvalidArgumentException("Mode middleware fitur tidak dikenal: \"{$mode}\" (yang ada hanya \"".self::MODE_ARSIP.'").');
        }

        if (FiturModul::aktif($modul)) {
            return $next($request);
        }

        if ($mode === self::MODE_ARSIP && $request->user()?->hasRole('super-admin')) {
            $request->attributes->set(self::ATRIBUT_MODE_ARSIP, true);

            return $next($request);
        }

        return $this->tolak($request, $modul);
    }

    private function tolak(Request $request, string $modul): Response
    {
        if ($request->expectsJson() || $request->ajax()) {
            return new JsonResponse(['message' => FiturModul::pesanNonaktif($modul)], 403);
        }

        return redirect()->route('dashboard')->with('warning', FiturModul::pesanNonaktifHalaman($modul));
    }
}
