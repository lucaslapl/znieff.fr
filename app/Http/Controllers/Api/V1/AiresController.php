<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\AireProtegee;
use App\Support\Croisements;
use App\Support\Especes;
use App\Support\Recherche;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Aires protégées : liste paginée (?q= identifiant ou nom, ?dept=,
 * ?type= code de désignation APPB/RNR/…) et fiche par identifiant MNHN
 * (?page_communes=, ?page_zonages=, ?page_habitats=, ?page_natura=).
 *
 * @group Aires protégées
 */
class AiresController extends Controller
{
    /**
     * Liste paginée des aires protégées.
     *
     * @queryParam q string Identifiant MNHN ou nom. Example: FR3800583
     * @queryParam dept string Code département (via les communes croisées). Example: 27
     * @queryParam type string Code de désignation (APPB, RNR, RNN…). Example: APPB
     * @queryParam page int Page demandée. Example: 1
     */
    public function index(Request $request): JsonResponse
    {
        $dept = Recherche::dept($request->query('dept'));
        $q = Recherche::terme($request->query('q'));
        $type = Recherche::terme($request->query('type'));
        $type = $type !== '' ? strtoupper($type) : null;

        /** @var LengthAwarePaginator<AireProtegee> $pages */
        $pages = $this->paginateBornee(
            $this->requete($q, $dept, $type),
            self::PAR_PAGE,
            array_filter(['q' => $q, 'dept' => $dept, 'type' => $type], fn ($v) => $v !== null && $v !== '')
        );

        return $this->json([
            'items' => array_map(fn (AireProtegee $a) => $this->ligne($a), $pages->items()),
            'pagination' => $this->pagination($pages),
        ]);
    }

    /**
     * Fiche d'une aire protégée : attributs, communes, zonages ZNIEFF,
     * habitats et sites Natura 2000 recoupant l'aire (paginés).
     *
     * @urlParam id string required Identifiant MNHN de l'aire (ex. FR9300001). Example: FR3800583
     *
     * @queryParam page_communes int Page des communes. Example: 1
     * @queryParam page_zonages int Page des zonages recoupant l'aire. Example: 1
     * @queryParam page_habitats int Page des habitats. Example: 1
     * @queryParam page_natura int Page des sites Natura 2000 recoupant l'aire. Example: 1
     */
    public function show(Request $request, string $id): JsonResponse
    {
        $id = strtoupper($id);
        /** @var AireProtegee|null $aire */
        $aire = AireProtegee::query()->find($id);
        if ($aire === null) {
            abort(404);
        }

        $communes = Croisements::communesAirePagine($aire->id, $this->page($request, 'page_communes'), self::PAR_PAGE);
        $zonages = Croisements::zonagesAirePagine($aire->id, $this->page($request, 'page_zonages'), self::PAR_PAGE);
        $habitats = Croisements::habitatsAirePagine($aire->id, $this->page($request, 'page_habitats'), self::PAR_PAGE);
        $natura = Croisements::naturaAirePagine($aire->id, $this->page($request, 'page_natura'), self::PAR_PAGE);
        $docobVis = Especes::docobSitesNatura(array_column($natura['items'], 'code'));

        return $this->json([
            'aire' => [
                'id' => $aire->id,
                'type_code' => $aire->type_code,
                'type_nom' => $aire->type_nom,
                'nom' => $aire->nom,
                'superficie_ha' => $aire->superficie_ha,
                'superficie_ref_ha' => $aire->superficie_ref_ha,
                'acte' => $aire->acte,
                'gestionnaire' => $aire->gestionnaire,
                'doc_gestion' => (bool) $aire->doc_gestion,
                'date_crea_sign' => $aire->date_crea_sign?->toDateString(),
                'date_modif_geo' => $aire->date_modif_geo?->toDateString(),
                'url_inpn' => $aire->url_inpn,
                'url' => route('ap.show', $aire->id),
                'geojson' => '/geo/ap/'.$aire->id.'.geojson',
            ],
            'communes' => [
                'items' => $communes['items'],
                'pagination' => $this->blocPagination($communes),
            ],
            'zonages' => [
                'items' => array_map(fn (array $z) => $z + ['url' => route('znieff.show', $z['id'])], $zonages['items']),
                'pagination' => $this->blocPagination($zonages),
            ],
            'habitats' => [
                'items' => $habitats['items'],
                'pagination' => $this->blocPagination($habitats),
            ],
            'natura' => [
                'items' => array_map(fn (array $s) => $s + [
                    'url' => route('natura.show', $s['code']),
                    'docob' => ($docobVis[$s['code']] ?? false) ? route('natura.docob', $s['code']) : null,
                ], $natura['items']),
                'pagination' => $this->blocPagination($natura),
            ],
        ]);
    }

    /**
     * @return EloquentBuilder<AireProtegee>
     */
    private function requete(string $q, ?string $dept, ?string $type): EloquentBuilder
    {
        return AireProtegee::query()
            ->withCount('communes as nb_communes')
            ->when($dept !== null, fn (EloquentBuilder $query) => $query->whereHas('communes', fn (EloquentBuilder $c) => $c->where('dept', $dept)))
            ->when($q !== '', function (EloquentBuilder $query) use ($q) {
                $query->where(function (EloquentBuilder $w) use ($q) {
                    if (Recherche::estCodeInpn($q)) {
                        $w->where('id', strtoupper($q));
                    }
                    Recherche::nomContient($w, 'nom', $q);
                });
            })
            ->when($type !== null, fn (EloquentBuilder $query) => $query->where('type_code', $type))
            ->orderByDesc('superficie_ha');
    }

    /**
     * @return array{id: string, type_code: string, type_nom: string, nom: string, superficie_ha: ?float, superficie_ref_ha: ?float, nb_communes: int, date_crea_sign: ?string, date_modif_geo: ?string, url_inpn: ?string, url: string, geojson: string}
     */
    private function ligne(AireProtegee $a): array
    {
        return [
            'id' => $a->id,
            'type_code' => (string) $a->type_code,
            'type_nom' => (string) $a->type_nom,
            'nom' => $a->nom,
            'superficie_ha' => $a->superficie_ha,
            'superficie_ref_ha' => $a->superficie_ref_ha,
            'nb_communes' => (int) $a->nb_communes,
            'date_crea_sign' => $a->date_crea_sign?->toDateString(),
            'date_modif_geo' => $a->date_modif_geo?->toDateString(),
            'url_inpn' => $a->url_inpn,
            'url' => route('ap.show', $a->id),
            'geojson' => '/geo/ap/'.$a->id.'.geojson',
        ];
    }

    /**
     * @param  array{total: int, page: int, derniere: int}  $p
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
