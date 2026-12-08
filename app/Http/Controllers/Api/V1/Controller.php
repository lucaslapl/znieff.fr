<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\Referentiels;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Base des contrôleurs de l'API publique v1 (lecture seule, /api/v1/*).
 *
 * Enveloppe commune de toutes les réponses :
 *  - data  : la ressource demandée (ou {items, pagination} pour une liste) ;
 *  - meta  : attribution INPN/MNHN, conditions de réutilisation (jamais
 *    Licence Ouverte 2.0 pour les données naturalistes), versions des
 *    référentiels et lien vers la documentation.
 *
 * RÈGLE ABSOLUE : les espèces confidentielles ou sensibles (SINP v18) ne
 * sont JAMAIS servies — tous les accès passent par App\Support\Especes
 * (filtre `confidentielle = false` posé côté requête, listes et compteurs).
 */
abstract class Controller extends \App\Http\Controllers\Controller
{
    protected const PAR_PAGE = 25;

    protected function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json([
            'data' => $data,
            'meta' => $this->meta(),
        ], $status);
    }

    /**
     * @return array{api: string, documentation: string, source: string, licence: string, versions: array<string, mixed>, genere_le: string}
     */
    private function meta(): array
    {
        return [
            'api' => 'Portail ZNIEFF — API publique v1 (lecture seule)',
            'documentation' => url('/api/doc'),
            'source' => 'INPN · MNHN',
            'licence' => 'Données naturalistes rediffusées sous les conditions de réutilisation de l’INPN/MNHN (https://inpn.mnhn.fr/legal) — jamais Licence Ouverte 2.0.',
            'versions' => Referentiels::versions(),
            'genere_le' => now()->toIso8601String(),
        ];
    }

    /**
     * Paramètre de page courante (?page= ou ?page_<sous-liste>=), borné à ≥ 1.
     */
    protected function page(Request $request, string $cle = 'page'): int
    {
        return max(1, (int) $request->query($cle, '1'));
    }

    /**
     * Bloc de pagination d'une liste (liens relatifs à /api/v1/…).
     *
     * @param  LengthAwarePaginator<covariant \Illuminate\Database\Eloquent\Model>  $pages
     * @return array{total: int, page: int, par_page: int, derniere: int, url_precedente: ?string, url_suivante: ?string}
     */
    protected function pagination(LengthAwarePaginator $pages): array
    {
        return [
            'total' => $pages->total(),
            'page' => $pages->currentPage(),
            'par_page' => $pages->perPage(),
            'derniere' => max(1, $pages->lastPage()),
            'url_precedente' => $pages->previousPageUrl(),
            'url_suivante' => $pages->nextPageUrl(),
        ];
    }
}
