<?php

namespace App\Providers;

use App\Services\Contracts\WhatsAppServiceInterface;
use App\Services\FonnteService;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Bind WhatsApp service interface secara dinamis (Meta Cloud API / Fonnte).
        $this->app->singleton(WhatsAppServiceInterface::class, function ($app) {
            $driver = config('services.whatsapp.driver', env('WHATSAPP_DRIVER', 'meta'));
            if ($driver === 'meta') {
                return $app->make(\App\Services\WhatsAppCloudApiService::class);
            }
            return $app->make(FonnteService::class);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
