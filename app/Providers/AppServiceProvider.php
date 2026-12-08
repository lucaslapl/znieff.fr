<?php

namespace App\Providers;

use App\Support\BoundedSsrGateway;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Inertia\Ssr\Gateway;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Gateway SSR à timeouts bornés (enregistrement après les
        // packages : notre binding l'emporte sur celui d'Inertia) —
        // si le service SSR tombe, repli immédiat sur le rendu client.
        $this->app->bind(Gateway::class, BoundedSsrGateway::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // API publique v1 : accès ouvert sans clé, 60 requêtes/min par IP
        // (même limite que l'Observatoire des ABC, même hébergement
        // mutualisé — le cache applicatif CacheApiResponse absorbe les
        // lectures répétées).
        RateLimiter::for('api-v1', fn (Request $request) => [
            Limit::perMinute((int) config('portail.api.throttle_per_minute', 60))->by($request->ip()),
        ]);
    }
}
