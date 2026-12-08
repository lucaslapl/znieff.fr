<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\Especes;
use App\Support\Recherche;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Espèces : liste paginée (?q=) et fiche par cd_ref TAXREF
 * (?page_zonages=, ?page_communes=).
 *
 * RÈGLE ABSOLUE : seules les espèces ayant une fiche publique sont servies
 * (jamais de taxon sensible SINP v18 ni confidentiel — filtre posé côté
 * requête dans App\Support\Especes) ; la fiche d'une espèce sensible
 * renvoie 404, comme sur le site.
 *
 * @group Espèces
 */
class EspecesController extends Controller
{
    /**
     * Liste paginée des espèces à fiche publique (TAXREF v18) — jamais
     * les espèces sensibles (SINP v18) ni confidentielles.
     *
     * @queryParam q string Nom scientifique ou vernaculaire. Example: Pluvialis
     * @queryParam page int Page demandée. Example: 1
     */
    public function index(Request $request): JsonResponse
    {
        $q = Recherche::terme($request->query('q'));

        $especes = Especes::especesPagine($q, $this->page($request), self::PAR_PAGE);

        return $this->json([
            'items' => array_map(fn (array $e) => $e + [
                'url' => route('espece.show', $e['cd_ref']),
            ], $especes['items']),
            'pagination' => [
                'total' => $especes['total'],
                'page' => $especes['page'],
                'par_page' => self::PAR_PAGE,
                'derniere' => $especes['derniere'],
            ],
        ]);
    }

    /**
     * Fiche espèce : taxonomie TAXREF v18, statuts BDC v18, ZNIEFF où le
     * taxon est déterminant et communes de présence (paginés).
     * 404 si le taxon est sensible (SINP v18) ou confidentiel.
     *
     * @urlParam cd_ref int required Code TAXREF (cd_ref). Example: 3161
     *
     * @queryParam page_zonages int Page des zonages. Example: 1
     * @queryParam page_communes int Page des communes. Example: 1
     */
    public function show(Request $request, string $cdRef): JsonResponse
    {
        $cdRef = (int) $cdRef;
        if ($cdRef <= 0 || ! Especes::especeVisible($cdRef)) {
            abort(404);
        }

        $taxon = Especes::taxonRef($cdRef);
        $nomZnieff = Especes::nomDepuisZnieff($cdRef);

        $nom = $taxon['nom_valide'] ?? null;
        if ($nom === null || $nom === '') {
            $nom = $nomZnieff['nom'] ?? null;
        }
        if ($nom === null) {
            abort(404);
        }

        $zonages = Especes::zonagesEspecePagine($cdRef, $this->page($request, 'page_zonages'), self::PAR_PAGE);
        $communes = Especes::communesEspecePagine($cdRef, $this->page($request, 'page_communes'), self::PAR_PAGE);

        return $this->json([
            'espece' => [
                'cd_ref' => $cdRef,
                'nom' => $nom,
                'vern' => $nomZnieff['vern'] ?? null,
                'groupe' => $taxon['groupe2'] ?? $taxon['groupe1'] ?? $nomZnieff['groupe'] ?? null,
                'habitat' => $taxon['habitat'] ?? null,
                'presence_fr' => $taxon['presence_fr'] ?? null,
                'present_om' => $taxon['present_om'] ?? false,
                'url_inpn' => $taxon['url_inpn'] ?? null,
                'url' => route('espece.show', $cdRef),
            ],
            'statuts' => Especes::statutsEspece($cdRef),
            'zonages' => [
                'items' => array_map(fn (array $z) => $z + ['url' => route('znieff.show', $z['id'])], $zonages['items']),
                'pagination' => $this->bloc($zonages),
            ],
            'communes' => [
                'items' => array_map(fn (array $c) => $c + ['url' => route('commune.show', $c['slug'])], $communes['items']),
                'pagination' => $this->bloc($communes),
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
