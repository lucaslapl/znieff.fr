<?php

use App\Http\Controllers\Api\V1\AiresController;
use App\Http\Controllers\Api\V1\CommunesController;
use App\Http\Controllers\Api\V1\DocController;
use App\Http\Controllers\Api\V1\EspecesController;
use App\Http\Controllers\Api\V1\HabitatsController;
use App\Http\Controllers\Api\V1\NaturaController;
use App\Http\Controllers\Api\V1\StatsController;
use App\Http\Controllers\Api\V1\ZonagesController;
use App\Http\Middleware\CacheApiResponse;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API publique v1 (lecture seule, /api/v1/*)
|--------------------------------------------------------------------------
|
| Réutilisation ouverte par des tiers : sites, collectivités, recherche —
| même pattern que l'Observatoire des ABC, même hébergement mutualisé.
| Hors groupe « web » : pas de session ni de cookies. Toutes les réponses
| GET sont mises en cache (CacheApiResponse, ETag + 304) et throttlées par
| IP (limiter « api-v1 », 60 req/min). CORS ouvert (config/cors.php).
|
| Mêmes faits bruts et mêmes règles que le site : attribution INPN/MNHN +
| versions des référentiels sur chaque réponse, JAMAIS présenté comme
| Licence Ouverte 2.0 ; espèces confidentielles/sensibles jamais servies
| (filtre posé côté requête dans App\Support\Especes) ; attributs seuls,
| jamais de géométrie calculée côté serveur (les contours sont les
| GeoJSON statiques précalculés de /geo/, référencés par les champs
| « geojson »). Pagination serveur sur toutes les listes.
|
| Les contraintes de route doivent rester compatibles JavaScript (Ziggy
| les compile côté client et SSR) : classes de caractères, jamais de
| drapeau PCRE inline « (?i) ».
*/
Route::prefix('v1')
    ->name('api.v1.')
    ->middleware(['throttle:api-v1', CacheApiResponse::class])
    ->group(function () {
        Route::get('/stats', [StatsController::class, 'index'])->name('stats');

        Route::get('/communes', [CommunesController::class, 'index'])->name('communes.index');
        Route::get('/communes/{insee}', [CommunesController::class, 'show'])
            // M2 : codes INSEE corses 2Axxx / 2Bxxx (ex. Ajaccio 2A004) —
            // la classe [0-9]{2} en tête les excluait tous (404
            // systématique). Alternance compatible regex JavaScript
            // (Ziggy/SSR) : pas de drapeau inline.
            ->where('insee', '[0-9]{2}[0-9A-B]{3}|2[AB][0-9]{3}')
            ->name('communes.show');

        Route::get('/znieff', [ZonagesController::class, 'index'])->name('znieff.index');
        Route::get('/znieff/{id}', [ZonagesController::class, 'show'])
            ->where('id', '[0-9A-Za-z]{4,12}')
            ->name('znieff.show');

        Route::get('/natura', [NaturaController::class, 'index'])->name('natura.index');
        Route::get('/natura/{code}', [NaturaController::class, 'show'])
            ->where('code', '[Ff][Rr][0-9a-zA-Z]{6,10}')
            ->name('natura.show');

        Route::get('/ap', [AiresController::class, 'index'])->name('ap.index');
        Route::get('/ap/{id}', [AiresController::class, 'show'])
            ->where('id', '[Ff][Rr][0-9a-zA-Z]{6,12}')
            ->name('ap.show');

        Route::get('/especes', [EspecesController::class, 'index'])->name('especes.index');
        Route::get('/especes/{cd_ref}', [EspecesController::class, 'show'])
            ->where('cd_ref', '[0-9]{1,10}')
            ->name('especes.show');

        Route::get('/habitats', [HabitatsController::class, 'index'])->name('habitats.index');
        Route::get('/habitats/{cd_hab}', [HabitatsController::class, 'show'])
            ->where('cd_hab', '[0-9]{1,8}')
            ->name('habitats.show');
    });

// Documentation (HTML + spécification OpenAPI), hors throttling : pages
// statiques servies par DocController depuis public/docs.
Route::get('/doc', [DocController::class, 'show'])->name('api.doc');
Route::get('/doc/openapi.yaml', [DocController::class, 'spec'])->name('api.doc.openapi');
