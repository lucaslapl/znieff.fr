<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\Habitats;
use App\Support\Recherche;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Habitats (HABREF v7.0, MNHN) : liste paginée (?q=, ?type= cd_typo) et
 * fiche par cd_hab (?page_taxons=, ?page_sites=) — mêmes unités et mêmes
 * filtres que le site (taxons caractéristiques hors espèces sensibles).
 *
 * @group Habitats
 */
class HabitatsController extends Controller
{
    /**
     * Liste paginée des habitats du référentiel HABREF v7.0 (MNHN).
     *
     * @queryParam q string Libellé FR ou code. Example: Hêtraie
     * @queryParam type int Typologie (cd_typo). Example: 8
     * @queryParam page int Page demandée. Example: 1
     */
    public function index(Request $request): JsonResponse
    {
        $q = Recherche::terme($request->query('q'));
        $typoBrut = $request->query('type');
        $typo = is_string($typoBrut) && isset(Habitats::TYPO_LABEL[(int) $typoBrut]) ? (int) $typoBrut : null;

        /** @var LengthAwarePaginator<object> $pages */
        $pages = $this->paginateBornee(
            Habitats::requeteIndex($q !== '' ? $q : null, $typo),
            self::PAR_PAGE,
            array_filter(['q' => $q, 'type' => $typo], fn ($v) => $v !== null && $v !== '')
        );

        return $this->json([
            'items' => array_map(fn (object $h): array => Habitats::ligneIndex($h) + [
                'url' => route('habitat.show', (int) $h->cd_hab),
            ], $pages->items()),
            'pagination' => $this->pagination($pages),
        ]);
    }

    /**
     * Fiche d'une unité HABREF : libellés, hiérarchie, correspondances,
     * taxons caractéristiques (visibles) et sites Natura 2000 la citant.
     *
     * @urlParam cd_hab int required Code habitat HABREF. Example: 2682
     *
     * @queryParam page_taxons int Page des taxons caractéristiques. Example: 1
     * @queryParam page_sites int Page des sites Natura 2000. Example: 1
     */
    public function show(Request $request, int $cdHab): JsonResponse
    {
        $habitat = Habitats::habitat($cdHab);
        if ($habitat === null) {
            abort(404);
        }

        $taxons = Habitats::taxonsHabitatPagine($cdHab, $this->page($request, 'page_taxons'), self::PAR_PAGE);
        $sites = Habitats::sitesHabitatPagine($cdHab, $this->page($request, 'page_sites'), self::PAR_PAGE);

        return $this->json([
            'habitat' => $habitat + ['url' => route('habitat.show', $cdHab)],
            'taxons' => [
                'items' => $taxons['items'],
                'pagination' => $this->bloc($taxons),
            ],
            'sites' => [
                'items' => array_map(fn (array $s) => $s + ['url' => route('natura.show', $s['code'])], $sites['items']),
                'pagination' => $this->bloc($sites),
            ],
        ]);
    }

    /**
     * @param  array{total: int, page: int, derniere: int}  $p
     * @return array{total: int, page: int, par_page: int, derniere: int}
     */
    private function bloc(array $p): array
    {
        return [
            'total' => $p['total'],
            'page' => $p['page'],
            'par_page' => self::PAR_PAGE,
            'derniere' => $p['derniere'],
        ];
    }
}
