<?php

namespace App\Services;

use App\Models\ReferentielImport;
use App\Support\GeojsonStream;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Rafraîchissement du référentiel communal (AdminExpress COG — IGN) :
 * communes, slugs, population, superficies, centroïdes, codes postaux
 * (geo.api.gouv.fr), communes voisines (15 km), badge ABC (API de
 * l'Observatoire des ABC) et surcouches GeoJSON communales.
 *
 * Idempotent (upserts par code INSEE), journalisé dans
 * referentiel_imports ('adminexpress'). À rejouer chaque année, avant
 * portail:import-inpn — les pivots pointent sur les codes INSEE.
 */
class CommunesService
{
    private const COLONNES_SANS_GEOMETRIE = ['insee', 'slug', 'nom', 'dept', 'dept_nom', 'reg_code', 'reg_nom', 'population', 'superficie_ha'];

    /** @var array<string, array<int, string>> tables et colonnes avec FK vers communes.insee */
    private const PIVOTS_COMMUNES = [
        'zonage_communes' => ['insee'],
        'natura_communes' => ['insee'],
        'ap_communes' => ['insee'],
        'inpg_communes' => ['insee'],
        'commune_communes' => ['insee_a', 'insee_b'],
    ];

    public function __construct(
        private readonly SpatialService $spatial,
        private readonly GeojsonExportService $geojson,
        private readonly AbcClient $abc,
    ) {}

    /**
     * @param  callable(int): void  $tick
     * @return array<string, int|bool>
     */
    public function refresh(
        ?string $dept = null,
        ?callable $tick = null,
        bool $avecGeojson = true,
        bool $avecCodesPostaux = true,
        bool $avecAbc = true,
    ): array {
        if ($this->spatial->adminExpressFile() === null) {
            throw new RuntimeException('GeoJSON AdminExpress (communes) introuvable — voir PORTAIL_ADMIN_EXPRESS_DIR.');
        }

        $spatial = $this->spatial->disponible();
        $departementsAvant = $this->departs($dept);
        $lignes = [];

        if ($spatial) {
            $temp = $this->spatial->construireCommunesTemp($dept, $tick);
            $nbSource = $temp['nb'];
            $ignores = $temp['ignores'];
            $codesSources = $temp['codes'];
        } else {
            // Mode dégradé (tests sans PostGIS) : attributs seuls, pas de
            // superficies calculées, centroïdes ni voisines.
            Log::warning('Refresh des communes sans PostGIS : mode attributs seuls.');
            $temp = $this->lireSansGeometrie($dept, $tick);
            $nbSource = $temp['nb'];
            $ignores = $temp['ignores'];
            $codesSources = $temp['codes'];
            $lignes = $temp['lignes'];
        }

        if ($nbSource === 0) {
            throw new RuntimeException(
                'Aucune commune AdminExpress valide dans le périmètre'.($dept !== null ? " {$dept}" : '')
                .' : refresh avorté avant toute suppression.'
            );
        }

        $supprimees = [];
        $voisines = 0;
        $codesPostaux = 0;
        $nbAbc = -1;

        DB::transaction(function () use (
            $spatial,
            $dept,
            $lignes,
            $codesSources,
            $avecGeojson,
            $avecCodesPostaux,
            $avecAbc,
            &$supprimees,
            &$voisines,
            &$codesPostaux,
            &$nbAbc
        ): void {
            // FIXES 4 : réconcilier AVANT les upserts (slugs libérés) et ne
            // jamais laisser une cascade FK supprimer des mesures INPN.
            $supprimees = $this->reconcilierCommunes($codesSources, $dept, $avecGeojson && ! $spatial);

            if ($spatial) {
                $this->upsertDepuisTemp();
                $voisines = $this->spatial->pairesVoisines($dept);
            } else {
                $this->upsertAttributs($lignes);
            }

            $codesPostaux = $avecCodesPostaux ? $this->majCodesPostaux($dept) : 0;
            $nbAbc = $avecAbc ? $this->majHasAbc($dept) : -1;
            $this->registrer((int) DB::table('communes')->count());
        });

        $nb = (int) DB::table('communes')->count();
        $geojsonFichiers = 0;
        if ($avecGeojson && $spatial) {
            // Conserver les anciens départements le temps de vider/réécrire
            // leurs agrégats si leur dernière commune a été réconciliée.
            $departements = array_values(array_unique([...$departementsAvant, ...$this->departs($dept)]));
            sort($departements);
            foreach ($departements as $d) {
                $geojsonFichiers += $this->geojson->departementCommunes($d);
                $geojsonFichiers += $this->geojson->contoursCommunes($d);
            }
            // M13 national : purge globale. En --dept, seuls les contours
            // des codes effectivement supprimés sont touchés.
            $this->geojson->purgerContoursCommunes($dept === null ? null : $supprimees);
            $this->geojson->manifest();
        }

        return [
            'communes' => $nbSource,
            'ignores' => $ignores,
            'total' => $nb,
            'supprimees' => count($supprimees),
            'voisines' => $voisines,
            'codes_postaux' => $codesPostaux,
            'abc' => $nbAbc,
            'geojson' => $geojsonFichiers,
            'spatial' => $spatial,
        ];
    }

    /**
     * Communes depuis la table temporaire (géométries locales) : centroïdes
     * WGS84 + superficies calculées reportées dans la table réelle.
     */
    private function upsertDepuisTemp(): void
    {
        // M5 : « has_abc » reste dans les lignes (valeur d'INSERT pour une
        // commune nouvelle) mais PAS dans les colonnes d'update — le badge
        // d'une commune existante est préservé à travers le refresh. C'est
        // majHasAbc() qui le recalcule de façon authoritative quand l'API
        // de l'Observatoire répond (reset + pose), et qui le laisse en
        // l'état quand elle est indisponible.
        $colonnes = ['insee', 'slug', 'nom', 'dept', 'dept_nom', 'reg_code', 'reg_nom',
            'population', 'superficie_ha', 'superficie_calc_ha', 'lat', 'lng'];
        // Slugs déjà en base : le rafraîchissement ne doit jamais entrer
        // en collision avec une commune existante (ex. homonymes
        // nationaux type « Saint-Marcel » lors d'un rafraîchissement
        // complet par-dessus un référentiel partiel).
        $pris = $this->prisEnBase();
        $maj = [];

        $lignes = DB::select(
            'SELECT t.insee, t.nom, t.dept, t.reg_code, t.population, t.superf_insee_ha,'
            .' ROUND(t.superf_calc_ha::numeric, 2) AS superf_calc_ha,'
            .' ST_X(ST_Transform(t.center, 4326)) AS lng, ST_Y(ST_Transform(t.center, 4326)) AS lat'
            .' FROM portail_tmp_communes t ORDER BY t.insee'
        );
        foreach ($lignes as $ligne) {
            $insee = (string) $ligne->insee;
            $slug = $this->slugUnique((string) $ligne->nom, $pris, $insee);
            $pris[$slug] = $insee;
            $maj[] = [
                'insee' => $insee,
                'slug' => $slug,
                'nom' => (string) $ligne->nom,
                'dept' => (string) $ligne->dept,
                'dept_nom' => (string) config("portail.departements.{$ligne->dept}"),
                'reg_code' => (string) $ligne->reg_code,
                'reg_nom' => (string) config("portail.regions.{$ligne->reg_code}"),
                'population' => (int) $ligne->population,
                'superficie_ha' => $ligne->superf_insee_ha !== null ? round((float) $ligne->superf_insee_ha, 2) : null,
                'superficie_calc_ha' => (float) $ligne->superf_calc_ha,
                'lat' => round((float) $ligne->lat, 6),
                'lng' => round((float) $ligne->lng, 6),
                'has_abc' => false,
            ];
        }
        $this->upsertParLots($maj, $colonnes);

        // Reset des voisines obsolètes si le référentiel change de contour.
    }

    /**
     * Mode sans PostGIS : lecture directe du GeoJSON (attributs seulement),
     * sans aucune écriture. Les codes de tout le fichier sont conservés pour
     * ne pas confondre changement de département et commune disparue.
     *
     * @return array{nb: int, ignores: int, codes: array<int, string>, lignes: array<int, array<string, mixed>>}
     */
    private function lireSansGeometrie(?string $dept, ?callable $tick): array
    {
        $file = $this->spatial->adminExpressFile();
        if ($file === null) {
            throw new RuntimeException('AdminExpress introuvable.');
        }

        $nb = 0;
        $ignores = 0;
        $codesSources = [];
        $lignes = [];
        foreach (GeojsonStream::features($file) as $feature) {
            $props = $feature['properties'];
            $insee = $this->spatial->codeCommune(
                (string) ($props['codgeo'] ?? $props['insee_com'] ?? $props['code_insee'] ?? '')
            );
            if ($insee === null) {
                $ignores++;

                continue;
            }
            if (isset($codesSources[$insee])) {
                throw new RuntimeException("Code commune dupliqué dans le fichier AdminExpress : {$insee}.");
            }
            $codesSources[$insee] = true;
            if ($dept !== null && ! str_starts_with($insee, $dept)) {
                continue;
            }

            $codeDept = $this->spatial->deptDuCode($insee);
            $this->spatial->validerEmpriseCommune($insee, $codeDept, $feature['geometry']);
            $reg = (string) ($props['reg'] ?? $props['code_insee_de_la_region'] ?? '');
            $superficie = $props['superf'] ?? $props['superficie_cadastrale'] ?? null;
            $lignes[] = [
                'insee' => $insee,
                'nom' => (string) ($props['libgeo'] ?? $props['nom_officiel'] ?? ''),
                'dept' => $codeDept,
                'dept_nom' => (string) config("portail.departements.{$codeDept}"),
                'reg_code' => $reg,
                'reg_nom' => (string) config('portail.regions.'.$reg, ''),
                'population' => (int) ($props['population'] ?? $props['pop2023'] ?? 0),
                'superficie_ha' => $superficie !== null ? round((float) $superficie, 2) : null,
                'has_abc' => false,
            ];
            $nb++;
            if ($tick !== null && $nb % 200 === 0) {
                $tick(200);
            }
        }

        return ['nb' => $nb, 'ignores' => $ignores, 'codes' => array_keys($codesSources), 'lignes' => $lignes];
    }

    /** Attribue les slugs après réconciliation, puis écrit les attributs. */
    private function upsertAttributs(array $lignes): void
    {
        $pris = $this->prisEnBase();
        foreach ($lignes as &$ligne) {
            $insee = (string) $ligne['insee'];
            $slug = $this->slugUnique((string) $ligne['nom'], $pris, $insee);
            $pris[$slug] = $insee;
            $ligne['slug'] = $slug;
        }
        unset($ligne);

        // M5 : « has_abc » est présent à l'INSERT mais absent des colonnes
        // d'UPDATE ; le badge existant est donc préservé.
        $this->upsertParLots($lignes, self::COLONNES_SANS_GEOMETRIE);
    }

    /**
     * FIXES 4 : supprime les codes absents du COG uniquement s'ils sont
     * orphelins. Toute référence dans l'une des cinq tables à FK bloque
     * l'opération avant le moindre DELETE ou upsert.
     *
     * @param  array<int, string>  $codesSources  codes lus dans tout le fichier source
     * @return array<int, string> codes effectivement supprimés
     */
    private function reconcilierCommunes(array $codesSources, ?string $dept, bool $exigerPostgis): array
    {
        $presents = array_flip($codesSources);
        $codesBase = DB::table('communes')
            ->when($dept !== null, fn ($q) => $q->where('dept', $dept))
            ->pluck('insee')
            ->map(fn ($code): string => (string) $code)
            ->all();
        $absents = array_values(array_filter(
            $codesBase,
            fn (string $code): bool => ! isset($presents[$code]),
        ));

        if ($absents === []) {
            return [];
        }

        $references = [];
        foreach (array_chunk($absents, 500) as $lot) {
            foreach (self::PIVOTS_COMMUNES as $table => $colonnes) {
                foreach ($colonnes as $colonne) {
                    $codes = DB::table($table)->whereIn($colonne, $lot)->distinct()->pluck($colonne);
                    foreach ($codes as $code) {
                        $references[(string) $code][$table] = true;
                    }
                }
            }
        }

        if ($references !== []) {
            $exemples = [];
            foreach (array_slice($references, 0, 10, true) as $code => $tables) {
                $exemples[] = $code.' ('.implode(', ', array_keys($tables)).')';
            }
            throw new RuntimeException(
                'Réconciliation COG avortée : '.count($references)
                .' commune(s) absente(s) encore référencée(s) ; aucun changement appliqué. Exemples : '
                .implode(' ; ', $exemples)
            );
        }

        if ($exigerPostgis) {
            throw new RuntimeException(
                'Réconciliation COG avortée : PostGIS est requis pour supprimer des communes avec régénération GeoJSON. '
                .'Relancer dans Docker ou désactiver explicitement GeoJSON.'
            );
        }

        foreach (array_chunk($absents, 500) as $lot) {
            DB::table('communes')->whereIn('insee', $lot)->delete();
        }

        return $absents;
    }

    /**
     * @param  array<int, array<string, mixed>>  $lignes
     * @param  array<int, string>  $colonnes
     */
    private function upsertParLots(array $lignes, array $colonnes): void
    {
        foreach (array_chunk($lignes, 500) as $lot) {
            DB::table('communes')->upsert($lot, 'insee', $colonnes);
        }
    }

    /**
     * Slug français : l'Abergement-Clémenciat → l-abergement-clemenciat
     * (Str::slug gère accents, apostrophes, tirets). Collision réelle
     * entre communes : suffixe du code INSEE. Une commune qui se
     * rafraîchit garde son slug (l'entrée en $pris est la sienne).
     *
     * @param  array<string, string>  $pris  slug => insee (mis à jour)
     */
    private function slugUnique(string $nom, array &$pris, string $insee): string
    {
        $base = Str::slug($nom);
        if ($base === '') {
            $base = 'commune';
        }
        if (! isset($pris[$base]) || $pris[$base] === $insee) {
            $pris[$base] = $insee;

            return $base;
        }

        $slug = $base.'-'.$insee;
        // Dernier recours (un nom qui slugifierait déjà comme un couple
        // base-insee d'une autre commune) : on numérote — n'arrive
        // qu'en théorie, mais la contrainte d'unicité est servie.
        $essai = 2;
        while (isset($pris[$slug]) && $pris[$slug] !== $insee) {
            $slug = $base.'-'.$insee.'-'.$essai++;
        }
        $pris[$slug] = $insee;

        return $slug;
    }

    /**
     * Slugs déjà pris en base (slug => insee) — amorce de l'anti-
     * collision lors d'un rafraîchissement par-dessus un référentiel
     * existant, complet ou partiel.
     *
     * @return array<string, string>
     */
    private function prisEnBase(): array
    {
        try {
            /** @var Collection<int, \stdClass> $lignes */
            $lignes = DB::table('communes')->get(['insee', 'slug']);
            $pris = [];
            foreach ($lignes as $ligne) {
                $pris[(string) $ligne->slug] = (string) $ligne->insee;
            }

            return $pris;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Codes postaux : UNE requête massive geo.api.gouv.fr (les requêtes
     * unitaires seraient une rafale — à proscrire), mise au cache 7 jours.
     */
    private function majCodesPostaux(?string $dept = null): int
    {
        try {
            $reponse = Http::timeout(120)
                ->connectTimeout(30)
                ->acceptJson()
                ->get(rtrim((string) config('portail.geo_api.base'), '/').'/communes', [
                    'fields' => 'code,codesPostaux',
                ]);
            if ($reponse->failed()) {
                Log::warning('geo.api.gouv.fr indisponible : codes postaux non mis à jour.', ['status' => $reponse->status()]);

                return 0;
            }
            $maj = 0;
            foreach ($reponse->json() as $commune) {
                $codes = $commune['codesPostaux'] ?? [];
                if ($codes === []) {
                    continue;
                }
                $maj += DB::table('communes')
                    ->where('insee', strtoupper((string) ($commune['code'] ?? '')))
                    ->when($dept !== null, fn ($q) => $q->where('dept', $dept))
                    ->update(['codes_postaux' => implode(',', array_unique($codes))]);
            }

            return $maj;
        } catch (\Throwable $e) {
            Log::warning('Codes postaux : échec de la requête geo.api.gouv.fr.', ['erreur' => $e->getMessage()]);

            return 0;
        }
    }

    /**
     * Badge « ABC » : UNE requête vers l'API de l'Observatoire des ABC.
     * Retour -1 = indisponible (has_abc laissé en l'état — les upserts ne
     * le réinitialisent plus, M5) ; sinon reset complet puis pose des
     * badges (recalcul authoritative). En --dept, le reset et les poses
     * sont scopés : les badges hors périmètre restent strictement inchangés.
     */
    private function majHasAbc(?string $dept = null): int
    {
        $codes = $this->abc->communesAvecAbc();
        if ($codes === null) {
            return -1;
        }

        DB::table('communes')
            ->when($dept !== null, fn ($q) => $q->where('dept', $dept))
            ->update(['has_abc' => false]);
        foreach (array_chunk($codes, 500) as $lot) {
            DB::table('communes')
                ->whereIn('insee', $lot)
                ->when($dept !== null, fn ($q) => $q->where('dept', $dept))
                ->update(['has_abc' => true]);
        }

        return $dept === null
            ? count($codes)
            : (int) DB::table('communes')->where('dept', $dept)->where('has_abc', true)->count();
    }

    /**
     * @return array<int, string>
     */
    private function departs(?string $dept): array
    {
        if ($dept !== null) {
            return [$dept];
        }
        $depts = DB::table('communes')->distinct()->pluck('dept')->all();
        sort($depts);

        return $depts;
    }

    private function registrer(int $nb): void
    {
        ReferentielImport::updateOrCreate(
            ['source' => 'adminexpress'],
            [
                'version_source' => (string) config('portail.inpn.versions.adminexpress'),
                'nb_entites' => $nb,
                'importe_le' => now(),
            ],
        );
    }
}
