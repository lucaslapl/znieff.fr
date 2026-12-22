<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Écrit les surcouches GeoJSON précalculées (public/geo), SERVIES
 * STATIQUEMENT côté site — jamais calculées à la volée. Génération en
 * local uniquement, lors de l'import/rafraîchissement annuel, à partir
 * des tables temporaires PostGIS :
 *
 *   public/geo/dept-{dept}/znieff-z1.geojson   ZNIEFF I du département
 *   public/geo/dept-{dept}/znieff-z2.geojson   ZNIEFF II
 *   public/geo/dept-{dept}/natura.geojson      sites Natura 2000
 *   public/geo/dept-{dept}/ap.geojson          aires protégées
 *   public/geo/dept-{dept}/communes.geojson    contours communaux
 *   public/geo/zonages/z1/{id}.geojson         fiche d'un zonage
 *   public/geo/zonages/z2/{id}.geojson
 *   public/geo/natura/{code}.geojson
 *   public/geo/ap/{id}.geojson
 *   public/geo/inpg/{identifiant_metier}.geojson  fiche d'un site INPG
 *   public/geo/communes/{insee}.geojson        contour d'une commune (fiche)
 *   public/geo/manifest.json                   versions + inventaire
 *
 * Tolérances de simplification calibrées sur la précision de saisie
 * (config portail.geojson) : ZNIEFF II 55 m, ZNIEFF I 20 m, Natura 25 m,
 * AP ~5 m, communes 100 m. Zones < 1 ha : rendu par point sur les
 * surcouches départementales (superficie conservée en propriétés) —
 * pas de perte visible au 1/25 000 ; les fichiers objet (fiches)
 * conservent le contour avec une tolérance affinée.
 */
class GeojsonExportService
{
    /** familles (clés de la maquette, FAMSTYLE) → table de staging */
    private const STAGING = [
        'z1' => 'portail_tmp_znieff',
        'z2' => 'portail_tmp_znieff',
        'nat' => 'portail_tmp_natura',
        'ap' => 'portail_tmp_apa',
        'inpg' => 'portail_tmp_inpg',
    ];

    /** familles → [table pivot, colonne id] (adhésion aux départements) */
    private const PIVOTS = [
        'z1' => ['zonage_communes', 'zonage_id'],
        'z2' => ['zonage_communes', 'zonage_id'],
        'nat' => ['natura_communes', 'site_code'],
        'ap' => ['ap_communes', 'ap_id'],
        'inpg' => ['inpg_communes', 'site_id'],
    ];

    /** familles → nom de fichier départemental */
    private const FICHIER_DEPT = [
        'z1' => 'znieff-z1.geojson',
        'z2' => 'znieff-z2.geojson',
        'nat' => 'natura.geojson',
        'ap' => 'ap.geojson',
        'inpg' => 'inpg.geojson',
    ];

    /** familles → dossier des fichiers objet */
    private const DOSSIER_OBJET = [
        'z1' => 'zonages/z1',
        'z2' => 'zonages/z2',
        'nat' => 'natura',
        'ap' => 'ap',
        'inpg' => 'inpg',
    ];

    /**
     * familles dont la fiche est adressée par une clé différente de l'id
     * de staging : pour l'INPG, le staging porte l'id_site_inpg numérique
     * (côté SIG INPG) alors que la fiche du portail est /geologie/{identifiant_metier}
     * (ex. NAQ0004) — l'export joint la table attributaire pour poser la
     * bonne clé dans les propriétés GeoJSON : [table jointe, colonne de
     * rattachement au staging (id), colonne clé d'URL].
     */
    private const CLES_METIER = ['inpg' => ['inpg_sites', 'id', 'identifiant_metier']];

    /**
     * Clés de fichier valides par famille, lues en base au moment de la
     * purge (M13) : [table attributaire, colonne clé de fichier, condition
     * SQL de diffusabilité]. Pour l'INPG la clé de fichier est
     * l'identifiant métier et seuls les sites PUBLICS (niv_diffusion = 2)
     * sont diffusables — un site confidentiel ne doit jamais garder son
     * GeoJSON servi statiquement (M15), sa fiche renvoyant 404.
     */
    private const CLES_FICHIERS = [
        'z1' => ['zonages', 'id', "famille = 'z1'"],
        'z2' => ['zonages', 'id', "famille = 'z2'"],
        'nat' => ['natura_sites', 'code', null],
        'ap' => ['aires_protegees', 'id', null],
        'inpg' => ['inpg_sites', 'identifiant_metier', 'niv_diffusion = 2'],
    ];

    /**
     * SELECT de la clé identifiante d'une feature : l'id de staging, sauf
     * pour les familles à clé métier (INPG) où l'on passe par la jointure
     * attributaire posée par fromAvecCle().
     */
    private function colonneIdentifiant(string $famille): string
    {
        return isset(self::CLES_METIER[$famille])
            ? 'cle.'.self::CLES_METIER[$famille][2]
            : 'z.id';
    }

    /**
     * Colonne du nom dans le SELECT. Le staging porte le nom pour les
     * familles ZNIEFF / Natura / AP, mais PAS pour l'INPG : le staging
     * INPG est inséré avec nom = null (le nom vit dans la table
     * attributaire inpg_sites, jointe sous l'alias `cle` par
     * fromAvecCle()). Lire z.nom pour l'INPG produisait des propriétés
     * GeoJSON « nom » vides — les popups de la carte affichaient les
     * sites géologiques sans leur nom.
     */
    private function colonneNom(string $famille): string
    {
        return $famille === 'inpg' ? 'cle.nom' : 'z.nom';
    }

    /**
     * FROM complet d'une famille : la table de staging, plus la jointure
     * attributaire quand la clé d'URL diffère de l'id de staging (INPG).
     */
    private function fromAvecCle(string $famille, string $staging): string
    {
        if (! isset(self::CLES_METIER[$famille])) {
            return $staging.' z';
        }
        [$table, $colonne] = self::CLES_METIER[$famille];

        return $staging.' z JOIN '.$table.' cle ON cle.'.$colonne.' = z.id';
    }

    /**
     * Condition de diffusabilité posée côté export (défense en profondeur,
     * M15) : pour l'INPG, un site confidentiel (niv_diffusion = 1) ne doit
     * jamais voir sa géométrie publier dans public/geo — sa fiche renvoie
     * déjà 404 côté requête (App\Support\Inpg). Vide pour les autres
     * familles, toutes diffusables. Ne s'applique qu'aux familles à clé
     * métier (jointure `cle`), donc à l'INPG seul aujourd'hui.
     */
    private function conditionDiffusion(string $famille): string
    {
        return $famille === 'inpg' ? ' AND cle.niv_diffusion = 2' : '';
    }

    /**
     * Surcouche d'une famille pour un département : uniquement les zones
     * qui intersectent au moins une commune du département (via la table
     * pivot, codes INSEE — pas de calcul spatial ici).
     */
    public function departementZones(string $famille, string $dept): int
    {
        $this->familleValide($famille);
        [$pivot, $colonneId] = self::PIVOTS[$famille];
        $staging = self::STAGING[$famille];

        $tolerance = (float) config("portail.geojson.simplification.{$this->cleTolerance($famille)}");
        $seuilPoint = (float) config('portail.geojson.seuil_point_ha');
        $decimales = (int) config('portail.geojson.decimales');

        // Une requête par famille : les zones du dept, chaque géométrie
        // simplifiée à sa tolérance, les petites zones en point. Pour
        // l'INPG, la clé posée dans les propriétés est l'identifiant
        // métier (clé d'URL de la fiche), pas l'id numérique du staging.
        $lignes = DB::select(
            'SELECT '.$this->colonneIdentifiant($famille).' AS id, '.$this->colonneNom($famille).' AS nom, ROUND(z.superficie_calc_ha::numeric, 2) AS superficie_ha,'
            ." CASE WHEN z.superficie_calc_ha < {$seuilPoint}"
            ."   THEN ST_AsGeoJSON(ST_Transform(ST_PointOnSurface(COALESCE(z.geom2154, z.geom)), 4326), {$decimales})"
            ."   ELSE ST_AsGeoJSON(ST_Transform(ST_SimplifyPreserveTopology(COALESCE(z.geom2154, z.geom), {$tolerance}), 4326), {$decimales})"
            .' END AS geometry'
            .' FROM '.$this->fromAvecCle($famille, $staging)
            .' WHERE z.famille = ?'
            .$this->conditionDiffusion($famille)
            .'   AND z.superficie_calc_ha >= 0'
            .'   AND z.id IN ('
            ."     SELECT p.{$colonneId} FROM {$pivot} p"
            .'     JOIN communes c ON c.insee = p.insee'
            .'     WHERE c.dept = ?)'
            .' ORDER BY z.superficie_calc_ha DESC',
            [$famille, $dept]
        );

        $features = [];
        foreach ($lignes as $ligne) {
            $features[] = [
                'type' => 'Feature',
                'properties' => [
                    'famille' => $famille,
                    'id' => (string) $ligne->id,
                    'nom' => (string) $ligne->nom,
                    'superficie_ha' => (float) $ligne->superficie_ha,
                ],
                'geometry' => json_decode((string) $ligne->geometry, true),
            ];
        }

        return $this->ecrire("dept-{$dept}/".self::FICHIER_DEPT[$famille], [
            'type' => 'FeatureCollection',
            'features' => $features,
        ]);
    }

    /**
     * Contours communaux d'un département (couche de repérage de la carte,
     * style #41704f sans remplissage côté client).
     */
    public function departementCommunes(string $dept): int
    {
        $tolerance = (int) config('portail.geojson.simplification.communes');
        $decimales = (int) config('portail.geojson.decimales');

        $lignes = DB::select(
            'SELECT z.insee, z.nom, co.slug, ROUND(z.superf_calc_ha::numeric, 2) AS superficie_ha,'
            ." ST_AsGeoJSON(ST_Transform(ST_SimplifyPreserveTopology(z.geom_local, {$tolerance}), 4326), {$decimales}) AS geometry"
            .' FROM portail_tmp_communes z'
            .' JOIN communes co ON co.insee = z.insee'
            .' WHERE z.dept = ?'
            .' ORDER BY z.insee',
            [$dept]
        );

        $features = [];
        foreach ($lignes as $ligne) {
            $features[] = [
                'type' => 'Feature',
                'properties' => [
                    'insee' => (string) $ligne->insee,
                    'slug' => (string) $ligne->slug,
                    'nom' => (string) $ligne->nom,
                ],
                'geometry' => json_decode((string) $ligne->geometry, true),
            ];
        }

        return $this->ecrire("dept-{$dept}/communes.geojson", [
            'type' => 'FeatureCollection',
            'features' => $features,
        ]);
    }

    /**
     * Fichiers contour individuels des communes (mini-cartes des fiches) :
     * public/geo/communes/{insee}.geojson — géométrie simplifiée + centre.
     */
    public function contoursCommunes(string $dept): int
    {
        $tolerance = (int) config('portail.geojson.simplification.communes');
        $decimales = (int) config('portail.geojson.decimales');

        $lignes = DB::select(
            'SELECT z.insee, z.nom, co.slug, ROUND(z.superf_calc_ha::numeric, 2) AS superficie_ha,'
            ." ST_AsGeoJSON(ST_Transform(ST_SimplifyPreserveTopology(z.geom_local, {$tolerance}), 4326), {$decimales}) AS geometry,"
            ." ST_AsGeoJSON(z.center4326, {$decimales}) AS center"
            .' FROM portail_tmp_communes z'
            .' JOIN communes co ON co.insee = z.insee'
            .' WHERE z.dept = ? ORDER BY z.insee',
            [$dept]
        );

        $nb = 0;
        foreach ($lignes as $ligne) {
            $this->ecrire('communes/'.$ligne->insee.'.geojson', [
                'type' => 'Feature',
                'properties' => [
                    'insee' => (string) $ligne->insee,
                    'slug' => (string) $ligne->slug,
                    'nom' => (string) $ligne->nom,
                    'superficie_ha' => (float) $ligne->superficie_ha,
                    'center' => json_decode((string) $ligne->center, true),
                ],
                'geometry' => json_decode((string) $ligne->geometry, true),
            ]);
            $nb++;
        }

        return $nb;
    }

    /**
     * Fichier objet d'une zone (fiches ZNIEFF/Natura/AP/INPG). Pour
     * l'INPG, $id est l'id de staging (id_site_inpg numérique) — le
     * fichier est écrit sous l'identifiant métier, clé d'URL de la fiche.
     *
     * La fiche étant cadrée sur la zone, on exporte TOUJOURS le contour
     * (jamais de point comme sur les surcouches départementales), avec
     * une tolérance de simplification affinée sous le seuil point pour
     * ne pas faire s'évaporer les petites zones (mares…).
     */
    public function objet(string $famille, string $id): bool
    {
        $this->familleValide($famille);
        $staging = self::STAGING[$famille];
        $tolerance = (float) config("portail.geojson.simplification.{$this->cleTolerance($famille)}");
        $seuilPoint = (float) config('portail.geojson.seuil_point_ha');
        $tolerancePetite = (float) config('portail.geojson.simplification_petite_zone_m');
        $decimales = (int) config('portail.geojson.decimales');

        $ligne = DB::selectOne(
            'SELECT '.$this->colonneIdentifiant($famille).' AS id, '.$this->colonneNom($famille).' AS nom, ROUND(z.superficie_calc_ha::numeric, 2) AS superficie_ha,'
            .' ST_AsGeoJSON(ST_Transform(ST_SimplifyPreserveTopology(COALESCE(z.geom2154, z.geom),'
            ."   CASE WHEN z.superficie_calc_ha < {$seuilPoint} THEN {$tolerancePetite} ELSE {$tolerance} END"
            ."), 4326), {$decimales}) AS geometry"
            .' FROM '.$this->fromAvecCle($famille, $staging)
            .' WHERE z.famille = ?'.$this->conditionDiffusion($famille).' AND z.id = ?',
            [$famille, $id]
        );
        if ($ligne === null) {
            return false;
        }

        return $this->ecrire(self::DOSSIER_OBJET[$famille]."/{$ligne->id}.geojson", [
            'type' => 'Feature',
            'properties' => [
                'famille' => $famille,
                'id' => (string) $ligne->id,
                'nom' => (string) $ligne->nom,
                'superficie_ha' => (float) $ligne->superficie_ha,
            ],
            'geometry' => json_decode((string) $ligne->geometry, true),
        ]) === 1;
    }

    /**
     * manifest.json : versions des référentiels, volumes, date de
     * génération — la page Carte s'en sert pour invalider le cache
     * navigateur au rafraîchissement annuel.
     */
    public function manifest(): void
    {
        $compter = function (string $table): int {
            try {
                return Schema::hasTable($table) ? (int) DB::table($table)->count() : 0;
            } catch (\Throwable) {
                return 0;
            }
        };

        $fichiers = [];
        foreach (glob($this->dir().'/*.geojson') ?: [] as $f) {
            $fichiers[] = basename($f);
        }

        $this->ecrire('manifest.json', [
            'genere_le' => now()->toIso8601String(),
            'referentiels' => (array) config('portail.inpn.versions'),
            'volumes' => [
                'communes' => $compter('communes'),
                'zonages' => $compter('zonages'),
                'natura_sites' => $compter('natura_sites'),
                'aires_protegees' => $compter('aires_protegees'),
                'zonage_communes' => $compter('zonage_communes'),
                'natura_communes' => $compter('natura_communes'),
                'ap_communes' => $compter('ap_communes'),
                'inpg_sites' => $compter('inpg_sites'),
                'inpg_communes' => $compter('inpg_communes'),
            ],
            'actions' => ['departs' => array_map('basename', glob($this->dir().'/dept-*') ?: [])],
        ], 'manifest');
    }

    /**
     * Purge les fichiers objet d'une famille dont l'entité n'existe plus
     * en base (ou n'est plus diffusable) : une zone supprimée du
     * référentiel, ou un site INPG devenu confidentiel, ne doit jamais
     * garder son GeoJSON servi statiquement (M13/M15). Le critère est
     * l'état de la base APRÈS l'import courant — pas les fichiers
     * réécrits dans ce run — pour rester cohérent avec un import --dept
     * (destructif sur les tables métier, upsert non destructif sur les
     * communes). Appelé en fin d'export de la famille, dans le bloc
     * $avecGeojson ; les surcouches départementales (dept-*) ne sont pas
     * purgées : elles sont réécrites à chaque import touchant le
     * département.
     *
     * @return int nombre de fichiers supprimés
     */
    public function purgerObjets(string $famille): int
    {
        $this->familleValide($famille);

        return $this->purgerDossier(self::DOSSIER_OBJET[$famille], $this->stemsValides($famille));
    }

    /**
     * Purge les contours communaux communes/{insee}.geojson des communes
     * absentes de la base (M13). Si des codes sont fournis (refresh --dept),
     * seuls ces fichiers explicitement réconciliés sont supprimés.
     *
     * @param  array<int, string>|null  $codesSupprimes
     * @return int nombre de fichiers supprimés
     */
    public function purgerContoursCommunes(?array $codesSupprimes = null): int
    {
        if ($codesSupprimes === null) {
            return $this->purgerDossier('communes', array_map('strval', DB::table('communes')->pluck('insee')->all()));
        }

        $nb = 0;
        $dir = $this->dir().'/communes';
        foreach (array_unique($codesSupprimes) as $code) {
            $fichier = $dir.'/'.$code.'.geojson';
            if (! is_file($fichier)) {
                continue;
            }
            if (! @unlink($fichier)) {
                throw new \RuntimeException("Purge GeoJSON impossible : {$fichier}");
            }
            $nb++;
        }

        return $nb;
    }

    /**
     * @param  array<int, string>  $stemsValides  noms de fichiers (sans .geojson) à conserver
     */
    private function purgerDossier(string $dossier, array $stemsValides): int
    {
        $dir = $this->dir().'/'.trim($dossier, '/');
        if (! is_dir($dir)) {
            return 0;
        }
        $conserver = array_flip($stemsValides);
        $nb = 0;
        foreach (glob($dir.'/*.geojson') ?: [] as $fichier) {
            if (isset($conserver[basename($fichier, '.geojson')])) {
                continue;
            }
            if (! @unlink($fichier)) {
                throw new \RuntimeException("Purge GeoJSON impossible : {$fichier}");
            }
            $nb++;
        }

        return $nb;
    }

    /**
     * @return array<int, string>
     */
    private function stemsValides(string $famille): array
    {
        [$table, $colonne, $condition] = self::CLES_FICHIERS[$famille];
        $query = DB::table($table);
        if ($condition !== null) {
            $query->whereRaw($condition);
        }

        return array_map('strval', $query->pluck($colonne)->all());
    }

    // ------------------------------------------------------------------

    private function dir(): string
    {
        $dir = (string) config('portail.geojson.dir');
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new \RuntimeException("Répertoire GeoJSON impossible à créer : {$dir}");
        }

        return $dir;
    }

    /**
     * Écrit un fichier GeoJSON (retour : nombre de « features » écrites,
     * 1 pour un objet isolé).
     *
     * M13 : toute défaillance d'écriture (disque plein, quota, répertoire
     * impossible à créer, JSON non encodable) lève une RuntimeException —
     * l'export ÉCHOUE bruyamment au lieu de réussir avec des compteurs
     * positifs et les anciens fichiers en place. L'exception remonte
     * jusqu'à la commande d'import (aucun catch), qui rend un code d'échec.
     *
     * @param  array<string, mixed>  $contenu
     */
    private function ecrire(string $relatif, array $contenu, ?string $cle = null): int
    {
        $chemin = $this->dir().'/'.ltrim($relatif, '/');
        $dossier = dirname($chemin);
        if (! is_dir($dossier) && ! @mkdir($dossier, 0775, true) && ! is_dir($dossier)) {
            throw new \RuntimeException("Répertoire GeoJSON impossible à créer : {$dossier}");
        }
        $json = json_encode($contenu, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new \RuntimeException("Encodage JSON impossible pour {$relatif} : ".json_last_error_msg());
        }
        $ecrit = @file_put_contents($chemin, $json);
        if ($ecrit === false || $ecrit !== strlen($json)) {
            throw new \RuntimeException("Écriture GeoJSON impossible (disque plein, quota ?) : {$chemin}");
        }

        if ($cle === 'manifest') {
            return 1;
        }

        return isset($contenu['features']) ? count($contenu['features'])
            : ($contenu['type'] === 'Feature' ? 1 : 0);
    }

    private function familleValide(string $famille): void
    {
        if (! isset(self::STAGING[$famille])) {
            throw new \InvalidArgumentException("Famille inconnue : {$famille} (z1|z2|nat|ap|inpg)");
        }
    }

    private function cleTolerance(string $famille): string
    {
        return ['z1' => 'z1', 'z2' => 'z2', 'nat' => 'natura', 'ap' => 'ap', 'inpg' => 'inpg'][$famille];
    }
}
