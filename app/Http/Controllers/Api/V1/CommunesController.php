<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Commune;
use App\Support\Croisements;
use App\Support\Especes;
use App\Support\Inpg;
use App\Support\Recherche;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Communes : liste paginée (?q= nom/INSEE/code postal, ?dept=) et fiche
 * par code INSEE — mêmes faits bruts que la fiche web (pivots
 * précalculés, aucun calcul spatial).
 *
 * @group Communes
 */
class CommunesController extends Controller
{
    /**
     * Liste paginée des communes.
     *
     * @queryParam q string Recherche par nom, code INSEE ou code postal. Example: Louviers
     * @queryParam dept string Code département (ex. 27). Example: 27
     * @queryParam page int Page demandée. Example: 1
     */
    public function index(Request $request): JsonResponse
    {
        $dept = Recherche::dept($request->query('dept'));
        $q = Recherche::terme($request->query('q'));

        /** @var LengthAwarePaginator<Commune> $pages */
        $pages = $this->paginateBornee(
            $this->requete($q, $dept),
            self::PAR_PAGE,
            array_filter(['q' => $q, 'dept' => $dept], fn ($v) => $v !== null && $v !== '')
        );

        return $this->json([
            'items' => array_map(fn (Commune $c) => $this->ligne($c), $pages->items()),
            'pagination' => $this->pagination($pages),
        ]);
    }

    /**
     * Fiche d'une commune : zonages ZNIEFF, sites Natura 2000 et aires
     * protégées la touchant (surfaces et parts précalculées), compteurs
     * d'espèces déterminantes visibles.
     *
     * M8 : chaque liste est paginée (?page_zonages=, ?page_natura=,
     * ?page_aires=) — jamais la liste complète dans la réponse JSON.
     *
     * @urlParam insee string required Code INSEE de la commune. Example: 27375
     *
     * @queryParam page_zonages int Page des zonages ZNIEFF. Example: 1
     * @queryParam page_natura int Page des sites Natura 2000. Example: 1
     * @queryParam page_aires int Page des aires protégées. Example: 1
     */
    public function show(Request $request, string $insee): JsonResponse
    {
        /** @var Commune|null $commune */
        $commune = Commune::query()->where('insee', $insee)->first();
        if ($commune === null) {
            abort(404);
        }

        $compteurs = Especes::compteursCommune($commune->insee);
        $parPage = self::PAR_PAGE;

        $zonages = Croisements::zonagesCommunePagine($commune->insee, $this->page($request, 'page_zonages'), $parPage);
        $natura = Croisements::naturaCommunePagine($commune->insee, $this->page($request, 'page_natura'), $parPage);
        $aires = Croisements::airesCommunePagine($commune->insee, $this->page($request, 'page_aires'), $parPage);

        return $this->json([
            'commune' => [
                'insee' => $commune->insee,
                'slug' => $commune->slug,
                'nom' => $commune->nom,
                'dept' => $commune->dept,
                'dept_nom' => $commune->dept_nom,
                'reg_code' => $commune->reg_code,
                'reg_nom' => $commune->reg_nom,
                'population' => $commune->population,
                'superficie_ha' => $commune->superficie_ha,
                'codes_postaux' => $commune->codes_postaux,
                'has_abc' => (bool) $commune->has_abc,
                'url' => route('commune.show', $commune->slug),
                'url_inpn' => config('portail.urls.commune_inpn').$commune->insee,
                'geojson' => '/geo/communes/'.$commune->insee.'.geojson',
            ],
            'zonages' => [
                'items' => array_map(fn (array $z) => $z + [
                    'nb_especes' => (int) ($compteurs['znieff'][$z['id']] ?? 0),
                    'url' => route('znieff.show', $z['id']),
                ], $zonages['items']),
                'pagination' => $this->blocPagination($zonages),
            ],
            'natura' => [
                'items' => array_map(fn (array $s) => $s + [
                    'nb_especes' => (int) ($compteurs['natura_especes'][$s['code']] ?? 0),
                    'nb_habitats' => (int) ($compteurs['natura_habitats'][$s['code']] ?? 0),
                    'url' => route('natura.show', $s['code']),
                ], $natura['items']),
                'pagination' => $this->blocPagination($natura),
            ],
            'aires' => [
                'items' => array_map(fn (array $a) => $a + [
                    'url' => route('ap.show', $a['id']),
                ], $aires['items']),
                'pagination' => $this->blocPagination($aires),
            ],
            'nb_sites_geologie' => Inpg::compteurCommune($commune->insee),
        ]);
    }

    /**
     * @return EloquentBuilder<Commune>
     */
    private function requete(string $q, ?string $dept): EloquentBuilder
    {
        return Commune::query()
            ->withCount([
                'zonages as nb_zonages',
                'naturaSites as nb_natura',
                'airesProtegees as nb_ap',
            ])
            ->when($dept !== null, fn (EloquentBuilder $query) => $query->where('dept', $dept))
            ->when($q !== '', function (EloquentBuilder $query) use ($q) {
                $slug = Recherche::slug($q);
                $insee = str_replace(' ', '', $q);

                $query->where(function (EloquentBuilder $w) use ($q, $slug, $insee) {
                    $w->where('nom', 'like', '%'.$q.'%')
                        ->orWhere('slug', 'like', '%'.$slug.'%')
                        ->orWhere('insee', 'like', $insee.'%')
                        ->orWhere('codes_postaux', 'like', $insee.'%')
                        ->orWhere('codes_postaux', 'like', '%,'.$insee.'%');
                });
            })
            ->orderBy('nom');
    }

    /**
     * @return array{insee: string, slug: string, nom: string, dept: string, dept_nom: ?string, reg_nom: ?string, population: ?int, superficie_ha: ?float, nb_zonages: int, nb_natura: int, nb_ap: int, has_abc: bool, url: string}
     */
    private function ligne(Commune $c): array
    {
        return [
            'insee' => $c->insee,
            'slug' => $c->slug,
            'nom' => $c->nom,
            'dept' => $c->dept,
            'dept_nom' => $c->dept_nom,
            'reg_nom' => $c->reg_nom,
            'population' => $c->population,
            'superficie_ha' => $c->superficie_ha,
            'nb_zonages' => (int) $c->nb_zonages,
            'nb_natura' => (int) $c->nb_natura,
            'nb_ap' => (int) $c->nb_ap,
            'has_abc' => (bool) $c->has_abc,
            'url' => route('commune.show', $c->slug),
        ];
    }

    /**
     * Bloc de pagination d'une sous-liste de fiche (contrat total/page/derniere).
     *
     * @param  array{total: int, page: int, derniere: int, items: array<int, mixed>}  $p
     * @return array{total: int, page: int, par_page: int, derniere: int}
     */
    private function blocPagination(array $p): array
    {
        return [
            'total' => $p['total'],
            'page' => $p['page'],
            'par_page' => self::PAR_PAGE,
            'derniere' => $p['derniere'],
        ];
    }
}
