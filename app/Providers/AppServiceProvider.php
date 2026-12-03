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
        Paginator::useBootstrapFive();

        MidtransPaymentService::configure();

        PesanProgram::observe(PesanProgramObserver::class);
    }
}
