<?php

namespace App\Providers;

use App\Services\Cloudflare\CloudflareClient;
use App\Services\LicenseSigner;
use Laravel\Sanctum\Sanctum;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(LicenseSigner::class, fn () => LicenseSigner::fromConfig());
        $this->app->bind(CloudflareClient::class, fn () => CloudflareClient::fromConfig());

        // Sanctum is installed but unused: do not add its tokens table to the database.
        Sanctum::ignoreMigrations();
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
