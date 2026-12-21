<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\AireProtegee;
use App\Models\Commune;
use App\Models\NaturaSite;
use App\Models\Zonage;
use App\Support\ApiCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/**
 * Compteurs du référentiel courant (mêmes compteurs que la page d'accueil).
 *
 * @group Général
 */
class StatsController extends Controller
{
    /**
     * Compteurs du référentiel courant : communes, ZNIEFF, sites Natura 2000, aires protégées.
     */
    public function index(): JsonResponse
    {
        // M3 : jamais de faux zéros — une erreur SQL (base indisponible,
        // table manquante) remonte en 500 JSON au lieu d'être masquée par
        // des compteurs à 0 que le middleware figerait 1 h en cache.
        // Cache::remember ne stocke rien si la closure lève une exception,
        // et CacheApiResponse ne stocke pas les réponses non 2xx : l'erreur
        // n'est jamais figée. Après `migrate`, les tables existent même
        // vides : les zéros alors servis sont de vraies mesures.
        $stats = Cache::remember(ApiCache::STATS_KEY, 3600, function (): array {
            return [
                'communes' => Commune::query()->count(),
                'znieff' => Zonage::query()->count(),
                'natura' => NaturaSite::query()->count(),
                'aires' => AireProtegee::query()->count(),
            ];
        });

        return $this->json($stats);
    }
}
