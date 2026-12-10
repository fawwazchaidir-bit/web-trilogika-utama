<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Rute alur APL menjawab 404 selama modulnya dimatikan (lihat config/fitur.php). */
class ModulAplAktif
{
    /**
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('fitur.modul_apl'), 404);

        return $next($request);
    }
}
