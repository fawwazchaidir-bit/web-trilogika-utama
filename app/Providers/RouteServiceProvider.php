<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to your application's "home" route.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/dashboard';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     */
    public function boot(): void
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        $this->configureRateLimiting();

        $this->routes(function () {
            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));
        });
    }

    /**
     * Rate limit untuk endpoint publik (tanpa login).
     *
     * Angka sengaja tidak terlalu ketat karena kantor/kampus sering berbagi satu IP
     * publik (NAT): pendaftaran sah dari banyak peserta tidak boleh mudah terblokir,
     * tetapi bot yang menembak puluhan kali per menit tetap tertahan.
     *
     * Catatan: tiap limit diberi key berbeda (m:/h:) dan tiap route punya counter
     * sendiri. Di Laravel 10, dua limit dengan key yang sama dalam satu limiter akan
     * menghitung hit dua kali per request.
     */
    protected function configureRateLimiting(): void
    {
        // Form publik yang menulis ke database: pendaftaran program & lead Meta Ads.
        // 5 per menit (cukup untuk salah isi/ulang kirim) dan 60 per jam per IP.
        RateLimiter::for('public-form', function (Request $request) {
            $key = $request->ip() . '|' . ($request->route()?->getName() ?? $request->path());

            return [
                Limit::perMinute(5)->by('m:' . $key),
                Limit::perHour(60)->by('h:' . $key),
            ];
        });

        // Cek kode promo/referral: lebih longgar karena peserta bisa mencoba beberapa
        // kode, tetapi cukup kecil untuk mencegah tebak-tebakan kode (brute force).
        RateLimiter::for('promo-check', function (Request $request) {
            return Limit::perMinute(10)->by('promo:' . $request->ip());
        });

        // Pencarian sertifikat publik: cegah scraping data peserta.
        RateLimiter::for('sertifikat-search', function (Request $request) {
            return Limit::perMinute(30)->by('sertif:' . $request->ip());
        });
    }
}
