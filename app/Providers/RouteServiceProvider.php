<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    public const PUBLIC_FORM_PER_MINUTE = 60;

    public const PUBLIC_FORM_PER_HOUR = 500;

    /**
     * Batas POST /login per IP. LoginRequest sudah membatasi 5 percobaan per kombinasi email + IP, tetapi itu
     * tidak menghentikan penyerang yang memutar email dari satu IP (tiap percobaan tetap memeriksa database dan
     * memicu penulisan log). Angkanya longgar karena banyak pengguna sah keluar lewat SATU IP publik (NAT kantor
     * atau kampus): puluhan orang login bersamaan tidak boleh terblokir.
     */
    public const LOGIN_PER_MINUTE = 30;

    public const LOGIN_PER_HOUR = 300;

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
     * Angka sengaja longgar karena banyak peserta sah keluar lewat SATU IP publik
     * (NAT): WiFi venue seminar, kantor klien in-house, kampus. Pendaftaran
     * rombongan tidak boleh terblokir, sedangkan bot yang menembak ratusan kali
     * per menit tetap tertahan.
     *
     * Catatan: tiap limit diberi key berbeda (m:/h:) dan tiap route punya counter
     * sendiri. Di Laravel 10, dua limit dengan key yang sama dalam satu limiter akan
     * menghitung hit dua kali per request.
     */
    protected function configureRateLimiting(): void
    {
        // Form publik yang menulis ke database: pendaftaran program & lead Meta Ads.
        // 60 per menit dan 500 per jam per IP (lihat catatan NAT di atas).
        RateLimiter::for('public-form', function (Request $request) {
            $key = $request->ip() . '|' . ($request->route()?->getName() ?? $request->path());

            return [
                Limit::perMinute(self::PUBLIC_FORM_PER_MINUTE)->by('m:' . $key)->response($this->tooManyRequests(...)),
                Limit::perHour(self::PUBLIC_FORM_PER_HOUR)->by('h:' . $key)->response($this->tooManyRequests(...)),
            ];
        });

        // POST /login: lihat catatan LOGIN_PER_MINUTE. Key m:/h: dibedakan karena alasan yang sama dengan public-form.
        RateLimiter::for('login', function (Request $request) {
            return [
                Limit::perMinute(self::LOGIN_PER_MINUTE)->by('login:m:' . $request->ip())->response($this->tooManyRequests(...)),
                Limit::perHour(self::LOGIN_PER_HOUR)->by('login:h:' . $request->ip())->response($this->tooManyRequests(...)),
            ];
        });

        // Cek kode promo/referral: lebih longgar karena peserta bisa mencoba beberapa
        // kode, tetapi cukup kecil untuk mencegah tebak-tebakan kode (brute force).
        RateLimiter::for('promo-check', function (Request $request) {
            return Limit::perMinute(10)->by('promo:' . $request->ip())->response($this->tooManyRequests(...));
        });

        // Pencarian sertifikat publik: cegah scraping data peserta.
        RateLimiter::for('sertifikat-search', function (Request $request) {
            return Limit::perMinute(30)->by('sertif:' . $request->ip())->response($this->tooManyRequests(...));
        });
    }

    /**
     * Respons 429 berbahasa Indonesia (bawaan Laravel: "Too Many Attempts.").
     * JSON/AJAX menerima {"message": ...} yang langsung ditampilkan form;
     * halaman biasa menerima halaman error 429 dengan pesan yang sama.
     */
    protected function tooManyRequests(Request $request, array $headers): never
    {
        $tunggu = (int) ($headers['Retry-After'] ?? 0);

        $pesan = 'Terlalu banyak permintaan dari jaringan Anda. '
            . ($tunggu > 0
                ? 'Mohon tunggu ' . ($tunggu >= 60 ? ceil($tunggu / 60) . ' menit' : $tunggu . ' detik') . ' lalu coba lagi.'
                : 'Mohon tunggu sebentar lalu coba lagi.');

        abort(429, $pesan, $headers);
    }
}
