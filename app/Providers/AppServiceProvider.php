<?php

namespace App\Providers;

use App\Models\PesanProgram;
use App\Observers\PesanProgramObserver;
use App\Services\Payment\MidtransPaymentService;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Config yang wajib terisi di production (lihat docs/TUGAS-DEVELOPER.md).
     */
    public const REQUIRED_PRODUCTION_CONFIG = [
        'midtrans.server_key',
        'services.apl.api_key',
        'services.lms.webhook_secret',
    ];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(MidtransPaymentService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->ensureRequiredSecrets();

        Paginator::useBootstrapFive();

        MidtransPaymentService::configure();

        PesanProgram::observe(PesanProgramObserver::class);
    }

    /**
     * Fail-fast di production: aplikasi tidak boleh jalan tanpa secret wajib.
     * Lebih baik deploy gagal terang-terangan daripada endpoint pembayaran /
     * webhook diam-diam menerima request tanpa verifikasi.
     */
    protected function ensureRequiredSecrets(): void
    {
        if (! $this->app->isProduction()) {
            return;
        }

        foreach (self::REQUIRED_PRODUCTION_CONFIG as $key) {
            throw_if(blank(config($key)), \RuntimeException::class, "Config {$key} wajib diisi di .env production");
        }
    }
}
