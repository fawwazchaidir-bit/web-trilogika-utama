<?php

namespace App\Providers;

use App\Models\PesanProgram;
use App\Observers\PesanProgramObserver;
use App\Rules\NotLeakedPassword;
use App\Services\Fms\FmsClient;
use App\Services\Payment\MidtransPaymentService;
use App\Support\ActivityLoggerAman;
use App\View\Composers\SidebarComposer;
use App\View\Composers\SuratArsipComposer;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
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

        // Klien FMS dibuat saat dibutuhkan (bukan singleton): config dibaca saat itu, dan melempar FmsTidakDikonfigurasi bila
        // konfigurasi belum lengkap, jadi hanya jalur yang sudah memeriksa FmsKonfigurasi::aktif() yang boleh memintanya.
        $this->app->bind(FmsClient::class, fn () => FmsClient::dariKonfigurasi());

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

        // Aturan password tunggal untuk daftar, reset, dan ganti password: minimal 8 karakter,
        // mengandung huruf dan angka, dan bukan password bocor/umum (password123, password bawaan lama, dll.).
        Password::defaults(fn () => Password::min(8)->letters()->numbers()->rules([new NotLeakedPassword]));

        // Email reset password berbahasa Indonesia (logo di header: resources/views/vendor/mail/html/header.blade.php).
        ResetPassword::toMailUsing(function ($notifiable, string $token) {
            $url = url(route('password.reset', [
                'token' => $token,
                'email' => $notifiable->getEmailForPasswordReset(),
            ], false));
            $menit = (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire');

            return (new MailMessage)
                ->subject('Reset Password Trilogika Edutama')
                ->greeting('Halo, '.($notifiable->name ?? '').'!')
                ->line('Kami menerima permintaan untuk mengatur ulang password akun Anda.')
                ->action('Reset Password', $url)
                ->line('Link ini berlaku '.$menit.' menit dan hanya bisa dipakai sekali.')
                ->line('Jika Anda tidak merasa meminta reset password, abaikan email ini. Password Anda tidak berubah.')
                ->salutation('Salam, Trilogika Edutama');
        });

        View::composer('layouts.admin.sidebar', SidebarComposer::class);
        View::composer(['surat.index', 'surat.show', 'surat.partials.actions', SuratArsipComposer::VIEW_BANNER], SuratArsipComposer::class);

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
