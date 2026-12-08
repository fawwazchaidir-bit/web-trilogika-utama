<?php

namespace App\Providers;

use App\Models\PesanProgram;
use App\Observers\PesanProgramObserver;
use App\Services\Payment\MidtransPaymentService;
use App\Support\ActivityLoggerAman;
use App\View\Composers\SidebarComposer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Spatie\Activitylog\ActivityLogger;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Config yang wajib terisi di production (lihat docs/TUGAS-DEVELOPER.md).
     *
     * Hanya yang membuat pembayaran tidak bisa jalan sama sekali. Secret
     * integrasi (APL api key, LMS webhook secret) sengaja TIDAK di sini:
     * kalau kosong, endpoint terkait menjawab 401 + warning log, tetapi
     * seluruh website tetap hidup.
     */
    public const REQUIRED_PRODUCTION_CONFIG = [
        'midtrans.server_key',
    ];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(MidtransPaymentService::class);

        // Log aktivitas ditulis dari dalam aksi bisnis (termasuk di dalam DB::transaction): kegagalannya harus
        // dilaporkan, bukan membatalkan aksi. Lihat ActivityLoggerAman.
        $this->app->bind(ActivityLogger::class, ActivityLoggerAman::class);

        $this->isiConfigActivitylogBilaHilang();
    }

    /**
     * Cadangan untuk config ter-cache yang lebih tua daripada kode: saat config:cache aktif, paket melewati
     * mergeConfigFrom(), sehingga cache buatan SEBELUM rilis log aktivitas tidak punya bagian 'activitylog' dan
     * constructor CauserResolver/ActivityLogger paket melempar ErrorException pada setiap penulisan log (di luar
     * jangkauan ActivityLoggerAman, karena terjadi saat objeknya dibuat). Bagian yang hilang diisi dari berkas
     * config/activitylog.php, jadi jendela antara "kode baru aktif" dan "php artisan config:clear" tidak lagi membuat
     * webhook pembayaran atau aksi admin gagal. config:clear tetap dianjurkan (lihat docs/CHECKLIST-DEPLOY-...).
     */
    private function isiConfigActivitylogBilaHilang(): void
    {
        if (! is_array(config('activitylog'))) {
            config(['activitylog' => require config_path('activitylog.php')]);
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->ensureRequiredSecrets();

        // Lazy loading (N+1) dilarang di lokal & test: setiap N+1 langsung jadi error
        // supaya ketahuan sebelum rilis. Produksi tidak terdampak.
        Model::preventLazyLoading(! $this->app->isProduction());

        Paginator::useBootstrapFive();

        View::composer('layouts.admin.sidebar', SidebarComposer::class);

        MidtransPaymentService::configure();

        PesanProgram::observe(PesanProgramObserver::class);
    }

    /**
     * Fail-fast di production: aplikasi tidak boleh jalan tanpa secret wajib.
     * Lebih baik deploy gagal terang-terangan daripada pembayaran diam-diam
     * rusak (Snap/verifikasi webhook Midtrans memakai server key ini).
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
