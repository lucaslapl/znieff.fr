<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\AireProtegee;
use App\Models\Commune;
use App\Models\NaturaSite;
use App\Models\Zonage;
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
        try {
            $stats = Cache::remember('portail:accueil:stats', 3600, function (): array {
                return [
                    'communes' => Commune::query()->count(),
                    'znieff' => Zonage::query()->count(),
                    'natura' => NaturaSite::query()->count(),
                    'aires' => AireProtegee::query()->count(),
                ];
            });
        } catch (\Throwable) {
            $stats = ['communes' => 0, 'znieff' => 0, 'natura' => 0, 'aires' => 0];
        }

        return $this->json($stats);
    }
}
