<?php

namespace App\Http\Controllers;

use App\Models\AireProtegee;
use App\Models\Commune;
use App\Models\NaturaSite;
use App\Models\Zonage;
use App\Support\ApiCache;
use App\Support\Chapeaux;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Accueil (itération d) : la searchbar mène à la recherche transverse.
 *
 * Les compteurs du Stat-grid sont des faits bruts de la base (au
 * périmètre du référentiel importé — cf. versions en pied de page),
 * jamais des indicateurs composites. Cache 1 heure : la page ne
 * compte les tables qu'une fois par heure sur l'hébergement mutualisé.
 */
class HomeController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Home', [
            'meta' => [
                'title' => 'Portail ZNIEFF — le patrimoine naturel des communes de France',
                'description' => Chapeaux::meta(
                    'Inventaire ZNIEFF, sites Natura 2000, aires protégées et patrimoine géologique réorganisés par commune sur toute la France : cherchez votre commune et retrouvez son patrimoine naturel, les périmètres qui la concernent, les espèces et habitats recensés. Données INPN · MNHN.'
                ),
                'canonical' => route('home'),
            ],
            'stats' => $this->stats(),
        ]);
    }

    /**
     * Compteurs du référentiel courant (cache 1 h).
     *
     * M3 : pas de repli à zéro sur erreur SQL — des zéros présentés comme
     * des mesures seraient mensongers (et resteraient 1 h en cache) ; une
     * base indisponible doit se voir (page d'erreur), pas se masquer.
     * Après `migrate`, les tables existent même vides : les zéros alors
     * affichés sont de vraies mesures (base vide), pas un repli.
     *
     * @return array{communes: int, znieff: int, natura: int, aires: int}
     */
    private function stats(): array
    {
        return Cache::remember(ApiCache::STATS_KEY, 3600, function (): array {
            return [
                'communes' => Commune::query()->count(),
                'znieff' => Zonage::query()->count(),
                'natura' => NaturaSite::query()->count(),
                'aires' => AireProtegee::query()->count(),
            ];
        });
    }
}
