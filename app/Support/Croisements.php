<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Lecture des croisements précalculés pour les fiches (uniquement les
 * pivots par code INSEE — jamais de calcul spatial en ligne).
 *
 * Toutes les valeurs sont re-mappées en tableaux PHP typés : les fiches
 * Inertia ne reçoivent jamais de modèles ni d'objets dynamiques.
 */
final class Croisements
{
    /**
     * Zonages ZNIEFF rattachés à une commune par le référentiel officiel
     * INPN (REF_COM.csv — même source que l'Observatoire des ABC) : triés
     * par type (ZNIEFF I avant II) puis par nom. Aucune surface
     * d'intersection ni part : le pivot ne contient que les clés.
     *
     * @return array<int, array{id: string, famille: string, nom: string, num_regional: ?string, superficie_ha: ?float}>
     */
    public static function zonagesCommune(string $insee): array
    {
        return self::zonagesCommuneQuery($insee)
            ->get(['z.id', 'z.famille', 'z.nom', 'z.num_regional', 'z.superficie_ha'])
            ->map(fn ($r) => self::ligneZonageCommune($r))
            ->all();
    }

    /**
     * M8 : version paginée de {@see zonagesCommune()} (fiche commune web
     * et API) — la liste complète n'est jamais envoyée dans les props.
     *
     * @return array{total: int, page: int, derniere: int, items: array<int, array{id: string, famille: string, nom: string, num_regional: ?string, superficie_ha: ?float}>}
     */
    public static function zonagesCommunePagine(string $insee, int $page, int $parPage): array
    {
        $total = (int) DB::table('zonage_communes')->where('insee', $insee)->count();
        $derniere = max(1, (int) ceil($total / $parPage));
        $page = min(max(1, $page), $derniere);

        $items = self::zonagesCommuneQuery($insee)
            ->forPage($page, $parPage)
            ->get(['z.id', 'z.famille', 'z.nom', 'z.num_regional', 'z.superficie_ha'])
            ->map(fn ($r) => self::ligneZonageCommune($r))
            ->all();

        return ['total' => $total, 'page' => $page, 'derniere' => $derniere, 'items' => $items];
    }

    /**
     * Sites Natura 2000 touchant une commune.
     *
     * @return array<int, array{code: string, type: string, nom: string, superficie_ha: ?float, surface_ha: float, part_zonage: float, part_commune: float}>
     */
    public static function naturaCommune(string $insee): array
    {
        return self::naturaCommuneQuery($insee)
            ->get()
            ->map(fn ($r) => self::ligneNaturaCommune($r))
            ->all();
    }

    /**
     * M8 : version paginée de {@see naturaCommune()}.
     *
     * @return array{total: int, page: int, derniere: int, items: array<int, array{code: string, type: string, nom: string, superficie_ha: ?float, surface_ha: float, part_zonage: float, part_commune: float}>}
     */
    public static function naturaCommunePagine(string $insee, int $page, int $parPage): array
    {
        $total = (int) DB::table('natura_communes')->where('insee', $insee)->count();
        $derniere = max(1, (int) ceil($total / $parPage));
        $page = min(max(1, $page), $derniere);

        $items = self::naturaCommuneQuery($insee)
            ->forPage($page, $parPage)
            ->get()
            ->map(fn ($r) => self::ligneNaturaCommune($r))
            ->all();

        return ['total' => $total, 'page' => $page, 'derniere' => $derniere, 'items' => $items];
    }

    /**
     * Aires protégées touchant une commune.
     *
     * @return array<int, array{id: string, type_code: string, type_nom: ?string, nom: string, superficie_ha: ?float, surface_ha: float, part_zonage: float, part_commune: float}>
     */
    public static function airesCommune(string $insee): array
    {
        return self::airesCommuneQuery($insee)
            ->get()
            ->map(fn ($r) => self::ligneAireCommune($r))
            ->all();
    }

    /**
     * M8 : version paginée de {@see airesCommune()}.
     *
     * @return array{total: int, page: int, derniere: int, items: array<int, array{id: string, type_code: string, type_nom: ?string, nom: string, superficie_ha: ?float, surface_ha: float, part_zonage: float, part_commune: float}>}
     */
    public static function airesCommunePagine(string $insee, int $page, int $parPage): array
    {
        $total = (int) DB::table('ap_communes')->where('insee', $insee)->count();
        $derniere = max(1, (int) ceil($total / $parPage));
        $page = min(max(1, $page), $derniere);

        $items = self::airesCommuneQuery($insee)
            ->forPage($page, $parPage)
            ->get()
            ->map(fn ($r) => self::ligneAireCommune($r))
            ->all();

        return ['total' => $total, 'page' => $page, 'derniere' => $derniere, 'items' => $items];
    }

    /**
     * Communes d'un zonage ZNIEFF (référentiel INPN REF_COM.csv), triées
     * par nom — aucune surface d'intersection dans le pivot.
     *
     * @return array<int, array{insee: string, slug: string, nom: string, dept: string}>
     */
    public static function communesZonage(string $zonageId): array
    {
        return self::communesZonageQuery($zonageId)
            ->get(['c.insee', 'c.slug', 'c.nom', 'c.dept'])
            ->map(fn ($r) => [
                'insee' => (string) $r->insee,
                'slug' => (string) $r->slug,
                'nom' => (string) $r->nom,
                'dept' => (string) $r->dept,
            ])
            ->all();
    }

    /** Communes d'un site Natura 2000. */
    public static function communesNatura(string $code): array
    {
        return self::communes('natura_communes', 'site_code', $code);
    }

    /** Communes d'une aire protégée. */
    public static function communesAire(string $id): array
    {
        return self::communes('ap_communes', 'ap_id', $id);
    }

    /**
     * Communes d'un zonage ZNIEFF, paginées : la liste complète n'est
     * jamais envoyée dans les props d'une fiche (convention « pagination
     * serveur », AGENTS.md). Le chapeau n'a besoin que du total.
     *
     * @return array{total: int, page: int, derniere: int, items: array<int, array{insee: string, slug: string, nom: string, dept: string}>}
     */
    public static function communesZonagePagine(string $zonageId, int $page, int $parPage): array
    {
        $total = (int) DB::table('zonage_communes')->where('zonage_id', $zonageId)->count();
        $derniere = max(1, (int) ceil($total / $parPage));
        $page = min(max(1, $page), $derniere);

        $items = self::communesZonageQuery($zonageId)
            ->forPage($page, $parPage)
            ->get(['c.insee', 'c.slug', 'c.nom', 'c.dept'])
            ->map(fn ($r) => [
                'insee' => (string) $r->insee,
                'slug' => (string) $r->slug,
                'nom' => (string) $r->nom,
                'dept' => (string) $r->dept,
            ])
            ->all();

        return ['total' => $total, 'page' => $page, 'derniere' => $derniere, 'items' => $items];
    }

    /** Communes d'un site Natura 2000, paginées (même contrat). */
    public static function communesNaturaPagine(string $code, int $page, int $parPage): array
    {
        return self::communesPaginees('natura_communes', 'site_code', $code, $page, $parPage);
    }

    /** Communes d'une aire protégée, paginées (même contrat). */
    public static function communesAirePagine(string $id, int $page, int $parPage): array
    {
        return self::communesPaginees('ap_communes', 'ap_id', $id, $page, $parPage);
    }

    /**
     * Zonages ZNIEFF recoupant une aire protégée, paginés, triés par
     * surface d'intersection décroissante (fiche AP).
     *
     * @return array{total: int, page: int, derniere: int, items: array<int, array{id: string, famille: string, nom: string, superficie_ha: ?float, surface_ha: float, part_ap: float, part_zonage: float}>}
     */
    public static function zonagesAirePagine(string $apId, int $page, int $parPage): array
    {
        $query = DB::table('ap_zonages as p')
            ->join('zonages as z', 'z.id', '=', 'p.zonage_id')
            ->where('p.ap_id', $apId)
            ->orderByDesc('p.surface_ha')
            ->orderBy('z.id');

        $total = (int) (clone $query)->count();
        $derniere = max(1, (int) ceil($total / $parPage));
        $page = min(max(1, $page), $derniere);

        $items = (clone $query)
            ->forPage($page, $parPage)
            ->get(['z.id', 'z.famille', 'z.nom', 'z.superficie_ha', 'p.surface_ha', 'p.part_ap', 'p.part_zonage'])
            ->map(fn ($r) => [
                'id' => (string) $r->id,
                'famille' => (string) $r->famille,
                'nom' => (string) $r->nom,
                'superficie_ha' => $r->superficie_ha !== null ? (float) $r->superficie_ha : null,
                'surface_ha' => (float) $r->surface_ha,
                'part_ap' => (float) $r->part_ap,
                'part_zonage' => (float) $r->part_zonage,
            ])
            ->all();

        return ['total' => $total, 'page' => $page, 'derniere' => $derniere, 'items' => $items];
    }

    /**
     * Sites Natura 2000 recoupant une aire protégée, paginés (fiche AP).
     *
     * @return array{total: int, page: int, derniere: int, items: array<int, array{code: string, type: string, nom: string, superficie_ha: ?float, surface_ha: float, part_ap: float, part_zonage: float}>}
     */
    public static function naturaAirePagine(string $apId, int $page, int $parPage): array
    {
        $query = DB::table('ap_natura as p')
            ->join('natura_sites as n', 'n.code', '=', 'p.site_code')
            ->where('p.ap_id', $apId)
            ->orderByDesc('p.surface_ha')
            ->orderBy('n.code');

        $total = (int) (clone $query)->count();
        $derniere = max(1, (int) ceil($total / $parPage));
        $page = min(max(1, $page), $derniere);

        $items = (clone $query)
            ->forPage($page, $parPage)
            ->get(['n.code', 'n.type', 'n.nom', 'n.superficie_ha', 'p.surface_ha', 'p.part_ap', 'p.part_zonage'])
            ->map(fn ($r) => [
                'code' => (string) $r->code,
                'type' => (string) $r->type,
                'nom' => (string) $r->nom,
                'superficie_ha' => $r->superficie_ha !== null ? (float) $r->superficie_ha : null,
                'surface_ha' => (float) $r->surface_ha,
                'part_ap' => (float) $r->part_ap,
                'part_zonage' => (float) $r->part_zonage,
            ])
            ->all();

        return ['total' => $total, 'page' => $page, 'derniere' => $derniere, 'items' => $items];
    }

    /**
     * Habitats d'intérêt communautaire (FSD) recensés sur les sites
     * Natura 2000 recoupant une aire protégée, paginés, triés par code
     * EUR — un habitat par code, avec le nombre de sites concernés.
     *
     * @return array{total: int, page: int, derniere: int, items: array<int, array{cd_ue: string, nom: ?string, prioritaire: bool, cd_hab: ?string, nb_sites: int}>}
     */
    public static function habitatsAirePagine(string $apId, int $page, int $parPage): array
    {
        $base = DB::table('natura_habitats as h')
            ->join('ap_natura as p', 'p.site_code', '=', 'h.site_code')
            ->where('p.ap_id', $apId);

        // m6 : le total compte les mêmes groupes que les items
        // (cd_ue + nom + prioritaire) — un même code EUR avec deux
        // libellés différents compte pour 2, pas 1.
        $total = (int) DB::query()->fromSub(
            (clone $base)->groupBy('h.cd_ue', 'h.nom', 'h.prioritaire')->select('h.cd_ue'),
            'sub'
        )->count();
        $derniere = max(1, (int) ceil($total / $parPage));
        $page = min(max(1, $page), $derniere);

        $items = (clone $base)
            ->groupBy('h.cd_ue', 'h.nom', 'h.prioritaire')
            ->select('h.cd_ue', 'h.nom', 'h.prioritaire', DB::raw('MAX(h.cd_hab) as cd_hab'), DB::raw('COUNT(DISTINCT h.site_code) as nb_sites'))
            ->orderBy('h.cd_ue')
            ->orderBy('h.nom')
            ->orderBy('h.prioritaire')
            ->forPage($page, $parPage)
            ->get()
            ->map(fn ($r) => [
                'cd_ue' => (string) $r->cd_ue,
                'nom' => $r->nom !== null && $r->nom !== '' ? (string) $r->nom : null,
                'prioritaire' => (bool) $r->prioritaire,
                'cd_hab' => $r->cd_hab !== null && $r->cd_hab !== '' ? (string) $r->cd_hab : null,
                'nb_sites' => (int) $r->nb_sites,
            ])
            ->all();

        return ['total' => $total, 'page' => $page, 'derniere' => $derniere, 'items' => $items];
    }

    // ------------------------------------------------------------------
    // Interne
    // ------------------------------------------------------------------

    /** Requête des zonages ZNIEFF d'une commune (base des variantes simple et paginée). */
    private static function zonagesCommuneQuery(string $insee): Builder
    {
        return DB::table('zonage_communes as p')
            ->join('zonages as z', 'z.id', '=', 'p.zonage_id')
            ->where('p.insee', $insee)
            ->orderBy('z.famille')
            ->orderBy('z.nom')
            ->orderBy('z.id');
    }

    /** @return array{id: string, famille: string, nom: string, num_regional: ?string, superficie_ha: ?float} */
    private static function ligneZonageCommune(\stdClass $r): array
    {
        return [
            'id' => (string) $r->id,
            'famille' => (string) $r->famille,
            'nom' => (string) $r->nom,
            'num_regional' => $r->num_regional !== null ? (string) $r->num_regional : null,
            'superficie_ha' => $r->superficie_ha !== null ? (float) $r->superficie_ha : null,
        ];
    }

    /** Requête des sites Natura 2000 d'une commune (base des variantes simple et paginée). */
    private static function naturaCommuneQuery(string $insee): Builder
    {
        return DB::table('natura_communes as p')
            ->join('natura_sites as z', 'z.code', '=', 'p.site_code')
            ->where('p.insee', $insee)
            ->orderByDesc('p.part_commune')
            ->orderBy('z.code')
            ->select([
                'z.code', 'z.type', 'z.nom', 'z.superficie_ha',
                DB::raw('p.surface_ha as p_surface_ha'),
                'p.part_zonage',
                'p.part_commune',
            ]);
    }

    /** @return array{code: string, type: string, nom: string, superficie_ha: ?float, surface_ha: float, part_zonage: float, part_commune: float} */
    private static function ligneNaturaCommune(\stdClass $r): array
    {
        return [
            'code' => (string) $r->code,
            'type' => (string) $r->type,
            'nom' => (string) $r->nom,
            'superficie_ha' => $r->superficie_ha !== null ? (float) $r->superficie_ha : null,
            'surface_ha' => (float) $r->p_surface_ha,
            'part_zonage' => (float) $r->part_zonage,
            'part_commune' => (float) $r->part_commune,
        ];
    }

    /** Requête des aires protégées d'une commune (base des variantes simple et paginée). */
    private static function airesCommuneQuery(string $insee): Builder
    {
        return DB::table('ap_communes as p')
            ->join('aires_protegees as z', 'z.id', '=', 'p.ap_id')
            ->where('p.insee', $insee)
            ->orderByDesc('p.part_commune')
            ->orderBy('z.id')
            ->select([
                'z.id', 'z.type_code', 'z.type_nom', 'z.nom', 'z.superficie_ha',
                DB::raw('p.surface_ha as p_surface_ha'),
                'p.part_zonage',
                'p.part_commune',
            ]);
    }

    /** @return array{id: string, type_code: string, type_nom: ?string, nom: string, superficie_ha: ?float, surface_ha: float, part_zonage: float, part_commune: float} */
    private static function ligneAireCommune(\stdClass $r): array
    {
        return [
            'id' => (string) $r->id,
            'type_code' => (string) $r->type_code,
            'type_nom' => $r->type_nom !== null && $r->type_nom !== '' ? (string) $r->type_nom : null,
            'nom' => (string) $r->nom,
            'superficie_ha' => $r->superficie_ha !== null ? (float) $r->superficie_ha : null,
            'surface_ha' => (float) $r->p_surface_ha,
            'part_zonage' => (float) $r->part_zonage,
            'part_commune' => (float) $r->part_commune,
        ];
    }

    /**
     * @return array<int, array{insee: string, slug: string, nom: string, dept: string, surface_ha: float, part_zonage: float, part_commune: float}>
     */
    private static function communes(string $pivot, string $idCol, string $id): array
    {
        return self::communesQuery($pivot, $idCol, $id)
            ->get(['c.insee', 'c.slug', 'c.nom', 'c.dept', 'p.surface_ha', 'p.part_zonage', 'p.part_commune'])
            ->map(fn ($r) => self::ligneCommune($r))
            ->all();
    }

    /**
     * Version paginée de {@see communes()} : total, page bornée
     * (au-delà de la dernière → dernière page) et commune la plus
     * couverte calculées sur le périmètre entier.
     *
     * @return array{total: int, page: int, derniere: int, items: array<int, array{insee: string, slug: string, nom: string, dept: string, surface_ha: float, part_zonage: float, part_commune: float}>, principale: ?array{nom: string, part_commune: float}}
     */
    private static function communesPaginees(string $pivot, string $idCol, string $id, int $page, int $parPage): array
    {
        $total = (int) DB::table($pivot)->where($idCol, $id)->count();
        $derniere = max(1, (int) ceil($total / $parPage));
        $page = min(max(1, $page), $derniere);

        $items = self::communesQuery($pivot, $idCol, $id)
            ->forPage($page, $parPage)
            ->get(['c.insee', 'c.slug', 'c.nom', 'c.dept', 'p.surface_ha', 'p.part_zonage', 'p.part_commune'])
            ->map(fn ($r) => self::ligneCommune($r))
            ->all();

        $principale = self::communesQuery($pivot, $idCol, $id)
            ->reorder('p.part_commune', 'desc')
            ->first(['c.nom', 'p.part_commune']);

        return [
            'total' => $total,
            'page' => $page,
            'derniere' => $derniere,
            'items' => $items,
            'principale' => $principale !== null
                ? ['nom' => (string) $principale->nom, 'part_commune' => (float) $principale->part_commune]
                : null,
        ];
    }

    /**
     * Communes d'un zonage ZNIEFF (pivot REF_COM, clés seules), triées
     * par nom de commune.
     *
     * @return Builder
     */
    private static function communesZonageQuery(string $zonageId)
    {
        return DB::table('zonage_communes as p')
            ->join('communes as c', 'c.insee', '=', 'p.insee')
            ->where('p.zonage_id', $zonageId)
            ->orderBy('c.nom')
            ->orderBy('c.insee');
    }

    /**
     * Lignes d'un pivot côté communes, triées par surface d'intersection
     * décroissante —base commune des variantes complètes et paginées.
     *
     * @return Builder
     */
    private static function communesQuery(string $pivot, string $idCol, string $id)
    {
        return DB::table($pivot.' as p')
            ->join('communes as c', 'c.insee', '=', 'p.insee')
            ->where('p.'.$idCol, $id)
            ->orderByDesc('p.surface_ha')
            ->orderBy('c.insee');
    }

    /**
     * @return array{insee: string, slug: string, nom: string, dept: string, surface_ha: float, part_zonage: float, part_commune: float}
     */
    private static function ligneCommune(\stdClass $r): array
    {
        return [
            'insee' => (string) $r->insee,
            'slug' => (string) $r->slug,
            'nom' => (string) $r->nom,
            'dept' => (string) $r->dept,
            'surface_ha' => (float) $r->surface_ha,
            'part_zonage' => (float) $r->part_zonage,
            'part_commune' => (float) $r->part_commune,
        ];
    }
}
