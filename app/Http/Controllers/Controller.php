<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

abstract class Controller
{
    /**
     * Pagination d'une liste interne à une fiche (communes d'un zonage,
     * espèces déterminantes, habitats Natura…) : paginée côté serveur,
     * liens GET vers la même fiche avec ?page=N (crawlables, et réutilisés
     * par les rechargements partiels Inertia). Zéro si la liste est vide —
     * le pager ne s'affiche pas.
     *
     * Plusieurs listes paginées sur une même fiche : $paramQuery distingue
     * les paramètres de query (ex. 'page', 'page_especes', 'page_habitats').
     *
     * M9 : les autres paramètres de la query string courante (filtres,
     * autres paginations) sont préservés dans les liens générés — seul le
     * paramètre de page concerné est remplacé.
     *
     * @param  array<string, mixed>  $params  paramètres de route de la fiche
     * @return array{total: int, page: int, derniere: int, url_precedente: ?string, url_suivante: ?string}
     */
    protected function paginationFiche(string $route, array $params, int $page, int $parPage, int $total, string $paramQuery = 'page'): array
    {
        $derniere = max(1, (int) ceil($total / $parPage));
        $page = min(max(1, $page), $derniere);

        // M9 : conserver les autres params de la query string courante.
        $query = request()->query();
        unset($query[$paramQuery]);

        $url = fn (int $p): ?string => $p >= 1 && $p <= $derniere
            ? route($route, array_merge($params, $query, [$paramQuery => $p]))
            : null;

        return [
            'total' => $total,
            'page' => $page,
            'derniere' => $derniere,
            'url_precedente' => $page > 1 ? $url($page - 1) : null,
            'url_suivante' => $page < $derniere ? $url($page + 1) : null,
        ];
    }

    /**
     * M17 : pagination d'un index avec page bornée — la page demandée est
     * clampée vers la dernière page si elle dépasse le total (jamais de
     * « Page 999 sur 2 » avec liste vide).
     *
     * @param  Builder|\Illuminate\Database\Query\Builder  $query
     * @param  array<string, mixed>  $appends
     */
    protected function paginateBornee($query, int $parPage, array $appends = []): LengthAwarePaginator
    {
        $total = (int) (clone $query)->count();
        $derniere = max(1, (int) ceil($total / $parPage));
        $page = min(max(1, (int) request()->query('page', 1)), $derniere);

        return $query->paginate($parPage, ['*'], 'page', $page)->appends($appends);
    }
}
