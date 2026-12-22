<?php

namespace App\Services;

use App\Support\GeojsonStream;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Outils spatiaux PostGIS — LOCAL UNIQUEMENT (conteneur Docker).
 *
 * La production (MySQL mutualisé, sans PostGIS) ne fait jamais appel à
 * cette classe : elle consomme le SQL portable et les GeoJSON générés ici.
 * Reprend le calibrage de l'Observatoire des ABC : tables temporaires,
 * index GIST AVANT jointure (sinon test séquentiel de centaines de
 * millions de paires), ST_MakeValid (polygones INPN parfois invalides),
 * reprojection unique.
 *
 * Mesures en hectares : Lambert-93 (EPSG:2154) en métropole, CRS local
 * uniquement pour un couple territoire/SRID DROM validé, geography sinon.
 * L'écart avec les références officielles reste affiché « ≈ ± 1 % » sur le site.
 */
class SpatialService
{
    /** @var array<string, int> couple territoire → CRS local validé */
    private const TERRITOIRES_DROM = [
        'glp' => 32620,
        'mtq' => 32620,
        'guf' => 2972,
        'reu' => 2975,
        'spm' => 32621,
        'myt' => 32738,
    ];

    /** @var array<int, string> département numeric-string → territoire (clés converties en int par PHP) */
    private const DEPT_TERRITOIRES_DROM = [
        '971' => 'glp',
        '972' => 'mtq',
        '973' => 'guf',
        '974' => 'reu',
        '975' => 'spm',
        '976' => 'myt',
    ];

    /** @var array<int, int> CRS sources locaux validés pour les mesures DROM */
    private const CRS_LOCAUX_DROM = [32620, 2972, 2975, 32621, 32738];

    /**
     * Vrai si le pilote est PostgreSQL ET l'extension PostGIS active.
     */
    public function disponible(): bool
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return false;
        }

        try {
            return (bool) DB::select("SELECT 1 FROM pg_extension WHERE extname = 'postgis'");
        } catch (\Throwable) {
            return false;
        }
    }

    // ------------------------------------------------------------------
    // Table temporaire des communes (AdminExpress)
    // ------------------------------------------------------------------

    /**
     * portail_tmp_communes(insee, nom, dept, reg_code, population,
     * superf_insee_ha, geom4326_json, geom4326, geom2154, geom_local,
     * srs_local, center, center4326, superf_calc_ha).
     *
     * @param  callable(int): void  $tick  appelé tous les 100 enregistrements
     * @param  ConnectionInterface|null  $connection  connexion dédiée pour tests PostGIS isolés
     * @return array{nb: int, ignores: int, codes: array<int, string>} codes lus dans tout le fichier, hors filtre départemental
     */
    public function construireCommunesTemp(?string $dept = null, ?callable $tick = null, ?ConnectionInterface $connection = null): array
    {
        $db = $connection ?? DB::connection();
        $file = $this->adminExpressFile();
        if ($file === null) {
            throw new RuntimeException('GeoJSON AdminExpress (communes) introuvable — voir config portail.inpn.admin_express_dir.');
        }

        $db->statement('DROP TABLE IF EXISTS portail_tmp_communes');
        $db->statement(
            'CREATE TEMP TABLE portail_tmp_communes ('
            .' insee char(5) PRIMARY KEY, nom text, dept text, reg_code text,'
            .' population int, superf_insee_ha double precision,'
            .' geom4326_json text, geom4326 geometry, geom2154 geometry,'
            .' geom_local geometry, srs_local int, center geometry, center4326 geometry,'
            .' superf_calc_ha double precision)'
        );

        $codes = [];
        $codesSources = [];
        $props = [];
        $geometries = [];
        $ignores = 0;
        $nb = 0;

        foreach (GeojsonStream::features($file) as $feature) {
            $code = $this->codeCommune(
                (string) ($feature['properties']['codgeo']
                    ?? $feature['properties']['insee_com']
                    ?? $feature['properties']['code_insee']
                    ?? $feature['properties']['INSEE_COM']
                    ?? '')
            );
            if ($code === null) {
                $ignores++;

                continue;
            }
            if (isset($codesSources[$code])) {
                throw new RuntimeException("Code commune dupliqué dans le fichier AdminExpress : {$code}.");
            }
            // Codes de tout le fichier : un code qui change de département
            // n'est pas une commune disparue lors d'un refresh --dept.
            $codesSources[$code] = true;
            if ($dept !== null && ! str_starts_with($code, $dept)) {
                continue;
            }
            $codeDept = $this->deptDuCode($code);
            $this->validerEmpriseCommune($code, $codeDept, $feature['geometry']);
            $geometry = json_encode($feature['geometry']);
            if ($geometry === false) {
                throw new RuntimeException("Géométrie AdminExpress illisible pour la commune {$code}.");
            }
            $codes[] = $code;
            $props[] = [
                'nom' => (string) ($feature['properties']['libgeo'] ?? $feature['properties']['nom_officiel'] ?? ''),
                'dept' => $codeDept,
                'srs_local' => $this->srsLocalCommune($codeDept),
                'reg' => (string) ($feature['properties']['reg'] ?? $feature['properties']['code_insee_de_la_region'] ?? ''),
                'population' => (int) ($feature['properties']['population'] ?? $feature['properties']['pop2023'] ?? 0),
                'superf' => (float) ($feature['properties']['superf'] ?? $feature['properties']['superficie_cadastrale'] ?? 0),
            ];
            $geometries[] = $geometry;

            if (count($codes) >= 100) {
                $this->insererCommunesTemp($codes, $props, $geometries, $db);
                if ($tick !== null) {
                    $tick(100);
                }
                $codes = [];
                $props = [];
                $geometries = [];
            }
            $nb++;
        }
        if ($codes !== []) {
            $this->insererCommunesTemp($codes, $props, $geometries, $db);
        }

        // Une seule lecture GeoJSON, puis mesure dans le CRS local. geom2154
        // reste NULL outre-mer : aucun ancien calcul ne peut l'y utiliser.
        $db->statement(
            'WITH source AS ('
            .' SELECT insee, srs_local, ST_SetSRID(ST_GeomFromGeoJSON(geom4326_json), 4326) AS geom4326'
            .' FROM portail_tmp_communes'
            .'), local AS ('
            .' SELECT insee, srs_local, geom4326, ST_Transform(geom4326, srs_local) AS geom_local FROM source'
            .')'
            .' UPDATE portail_tmp_communes c SET'
            .' geom4326 = l.geom4326,'
            .' geom_local = l.geom_local,'
            .' geom2154 = CASE WHEN l.srs_local = 2154 THEN l.geom_local ELSE NULL END,'
            .' superf_calc_ha = ST_Area(l.geom_local) / 10000.0,'
            .' center = ST_Centroid(l.geom_local),'
            .' center4326 = ST_Transform(ST_Centroid(l.geom_local), 4326)'
            .' FROM local l WHERE c.insee = l.insee'
        );
        $db->statement('CREATE INDEX portail_tmp_communes_geom_idx ON portail_tmp_communes USING GIST (geom2154)');
        $db->statement('CREATE INDEX portail_tmp_communes_geom_local_idx ON portail_tmp_communes USING GIST (geom_local)');
        $db->statement('CREATE INDEX portail_tmp_communes_geom4326_geog_idx ON portail_tmp_communes USING GIST ((geom4326::geography))');
        $db->statement('ANALYZE portail_tmp_communes');

        return ['nb' => $nb, 'ignores' => $ignores, 'codes' => array_keys($codesSources)];
    }

    // ------------------------------------------------------------------
    // Tables temporaires de zones (ZNIEFF / Natura / aires protégées)
    // ------------------------------------------------------------------

    /**
     * Crée la table de staging des zones d'une famille.
     * $table ∈ {portail_tmp_znieff, portail_tmp_natura, portail_tmp_apa}.
     * geom conserve le SRS source (champ srs) ; geom4326 est la géométrie
     * canonique et geom2154 le chemin métropole/fallback de simplification.
     */
    public function creerStaging(string $table): void
    {
        DB::statement("DROP TABLE IF EXISTS {$table}");
        DB::statement(
            "CREATE TEMP TABLE {$table} ("
            .' id varchar(20) NOT NULL, famille varchar(4) NOT NULL, nom text,'
            .' superficie_ref double precision, srs int NOT NULL, territoire varchar(10), geom geometry,'
            .' geom4326 geometry, geom2154 geometry,'
            .' PRIMARY KEY (id, famille))'
        );
    }

    /**
     * Insère un lot de zones lues d'un shapefile (WKT + SRS d'origine).
     *
     * @param  array<int, array{id: string, famille: string, nom: ?string, superficie_ref: ?float, srs: int, territoire?: ?string, wkt: string}>  $lot
     */
    public function insererStaging(string $table, array $lot): void
    {
        $lignes = [];
        $bindings = [];
        foreach ($lot as $zone) {
            // CAST explicite du WKT : sans contexte, Postgres infère text
            // (leçon de l'ABC — révélée par un test réel SQLite vs Postgres).
            $lignes[] = '(?, ?, ?, ?, ?, ?, ST_SetSRID(ST_GeomFromText(CAST(? AS TEXT)), ?))';
            $bindings[] = $zone['id'];
            $bindings[] = $zone['famille'];
            $bindings[] = $zone['nom'];
            $bindings[] = $zone['superficie_ref'];
            $bindings[] = $zone['srs'];
            $bindings[] = $zone['territoire'] ?? null;
            $bindings[] = $zone['wkt'];
            $bindings[] = $zone['srs'];
        }
        DB::insert("INSERT INTO {$table} (id, famille, nom, superficie_ref, srs, territoire, geom) VALUES ".implode(', ', $lignes), $bindings);
    }

    /**
     * Insère un lot de zones lues d'un GeoPackage (WKB hexadécimal + SRS).
     *
     * @param  array<int, array{id: string, famille: string, nom: ?string, superficie_ref: ?float, srs: int, territoire?: ?string, wkb_hex: string}>  $lot
     */
    public function insererStagingWkb(string $table, array $lot): void
    {
        $lignes = [];
        $bindings = [];
        foreach ($lot as $zone) {
            // Le WKB passe en hexa : un binding binaire n'est pas
            // transmettable en PARAM_STR sur la connexion pgsql (ABC).
            $lignes[] = '(?, ?, ?, ?, ?, ?, ST_SetSRID(ST_GeomFromWKB(decode(?, \'hex\')), ?))';
            $bindings[] = $zone['id'];
            $bindings[] = $zone['famille'];
            $bindings[] = $zone['nom'];
            $bindings[] = $zone['superficie_ref'];
            $bindings[] = $zone['srs'];
            $bindings[] = $zone['territoire'] ?? null;
            $bindings[] = $zone['wkb_hex'];
            $bindings[] = $zone['srs'];
        }
        DB::insert("INSERT INTO {$table} (id, famille, nom, superficie_ref, srs, territoire, geom) VALUES ".implode(', ', $lignes), $bindings);
    }

    /** Condition SQL du couple territoire/SRID local validé (jamais le SRID seul). */
    private static function conditionLocaleDrom(string $alias = ''): string
    {
        $prefixe = $alias === '' ? '' : $alias.'.';
        $conditions = [];
        foreach (self::TERRITOIRES_DROM as $territoire => $srs) {
            $conditions[] = "{$prefixe}territoire = '{$territoire}' AND {$prefixe}srs = {$srs}";
        }

        return '('.implode(' OR ', $conditions).')';
    }

    /**
     * Validation MakeValid puis géométries canoniques et mesures locales.
     * ST_CollectionExtract(.., 3) ne garde que les polygones et les index
     * GIST sont posés AVANT toute jointure. La métropole conserve EPSG:2154,
     * les couples territoire/SRID DROM validés leur CRS source local, tous
     * les autres cas basculent en geography.
     *
     * FIXES 2 : les géométries sources non polygonales sont refusées AVANT
     * l'extraction, qui sinon perdrait silencieusement points et lignes — y
     * compris dans une collection dont le polygone survirait au DELETE.
     *
     * @param  ConnectionInterface|null  $connection  connexion dédiée, notamment pour les tests PostGIS isolés
     */
    public function finaliserStaging(string $table, ?callable $tick = null, ?ConnectionInterface $connection = null): void
    {
        $db = $connection ?? DB::connection();
        $this->exigerGeometriesPolygonales($db, $table);

        if ($tick !== null) {
            $tick(1);
        }
        $db->statement(
            "UPDATE {$table} SET geom = ST_CollectionExtract(ST_MakeValid(geom), 3)"
        );
        $db->statement("DELETE FROM {$table} WHERE geom IS NULL OR ST_Area(geom) <= 0");
        $db->statement(
            "UPDATE {$table} SET"
            .' geom4326 = ST_Transform(geom, 4326),'
            ." geom2154 = CASE WHEN (territoire IS NULL OR territoire = 'metrop') AND srs IN (2154, 4326)"
            .' THEN ST_Transform(geom, 2154) ELSE NULL END'
        );
        $db->statement("CREATE INDEX {$table}_geom_idx ON {$table} USING GIST (geom)");
        $db->statement("CREATE INDEX {$table}_geom2154_idx ON {$table} USING GIST (geom2154) WHERE geom2154 IS NOT NULL");
        $db->statement("CREATE INDEX {$table}_geom4326_geog_idx ON {$table} USING GIST ((geom4326::geography))");
        $db->statement("ALTER TABLE {$table} ADD COLUMN superficie_calc_ha double precision");
        $conditionLocale = self::conditionLocaleDrom();
        $db->statement(
            "UPDATE {$table} SET superficie_calc_ha = CASE"
            ." WHEN srs = 2154 AND (territoire IS NULL OR territoire = 'metrop') THEN ST_Area(geom2154) / 10000.0"
            ." WHEN {$conditionLocale} THEN ST_Area(geom) / 10000.0"
            .' ELSE ST_Area(geom4326::geography) / 10000.0'
            .' END'
        );
        $db->statement("ANALYZE {$table}");
    }

    /**
     * Refuse tout composant non polygonal dans le staging source. ST_Dump
     * aplatit les collections : le contrôle porte sur chaque composant
     * feuille, y compris dans une collection imbriquée.
     */
    private function exigerGeometriesPolygonales(ConnectionInterface $db, string $table): void
    {
        $offenders = $db->select(
            'SELECT t.id, t.famille, ST_GeometryType(t.geom) AS type,'
            .' COUNT(*) OVER() AS total'
            ." FROM {$table} t"
            .' WHERE t.geom IS NOT NULL AND ('
            ." ST_GeometryType(t.geom) NOT IN ('ST_Polygon', 'ST_MultiPolygon', 'ST_GeometryCollection')"
            .' OR EXISTS ('
            .' SELECT 1 FROM ST_Dump(t.geom) AS d'
            ." WHERE ST_GeometryType(d.geom) NOT IN ('ST_Polygon', 'ST_MultiPolygon')"
            .') ) LIMIT 20'
        );

        if ($offenders === []) {
            return;
        }

        $exemples = implode(', ', array_map(
            fn ($r): string => $r->id.'/'.$r->famille.' ('.$r->type.')',
            $offenders,
        ));

        throw new RuntimeException(
            "Staging {$table} : ".(int) $offenders[0]->total
            .' ligne(s) avec géométrie non polygonale ou collection non supportée ; '
            ."import refusé avant extraction/suppression. Exemples : {$exemples}"
        );
    }

    // ------------------------------------------------------------------
    // Croisements et mesures
    // ------------------------------------------------------------------

    /**
     * Croisement zones × communes dans un CRS commun adapté : Lambert-93 en
     * métropole, CRS local DROM si le territoire correspond au département,
     * geography sinon. La table pivot reçoit
     * surface d'intersection (ha), part du zonage (%) et part du territoire
     * communal (%). STRICTEMENT précalculé — la production ne recalcule
     * jamais rien (cf. portail:export-sql).
     *
     * Ne garde que les communes déjà en table (le référentiel communal doit
     * être rafraîchi AVANT l'import INPN : portail:refresh-communes).
     *
     * @param  ConnectionInterface|null  $connection  connexion dédiée pour tests PostGIS isolés
     * @return array{nb: int, communes_manquantes: int}
     */
    public function croiser(string $pivotTable, string $pivotIdColumn, string $zonesTable, ?ConnectionInterface $connection = null): array
    {
        $db = $connection ?? DB::connection();
        // Communes du référentiel absentes de la table réelle (éditions
        // décalées, communes fusionnées) : elles ne participent pas au
        // croisement — le compte est journalisé pour diagnostic.
        $communesManquantes = (int) $db->scalar(
            'SELECT COUNT(*) FROM ('
            .' SELECT DISTINCT c.insee FROM portail_tmp_communes c'
            .' LEFT JOIN communes co ON co.insee = c.insee'
            .' WHERE co.insee IS NULL'
            .') t'
        );
        if ($communesManquantes > 0) {
            Log::warning('Communes AdminExpress absentes de la base (communes.json rafraîchi ?)', [
                'nb' => $communesManquantes,
            ]);
        }

        // Le pivot porte une clé étrangère vers la table desservie : ne
        // croiser que les objets RÉELLEMENT écrits dans cette table (le
        // staging peut porter des zones que le référentiel d'attributs
        // écarte — périmètre actif du CSV INPN). Sans cette jointure, le
        // croisement France viole la FK sur les zones non actives.
        $cible = match ($pivotTable) {
            'natura_communes' => ['natura_sites', 'code'],
            'ap_communes' => ['aires_protegees', 'id'],
            'inpg_communes' => ['inpg_sites', 'id'],
            default => throw new \InvalidArgumentException("Pivot inconnu : {$pivotTable}"),
        };

        $db->table($pivotTable)->delete();
        $crsLocaux = implode(', ', self::CRS_LOCAUX_DROM);
        $departementsDrom = [];
        foreach (self::DEPT_TERRITOIRES_DROM as $dept => $territoire) {
            $departementsDrom[] = "(c.dept = '{$dept}' AND z.territoire = '{$territoire}')";
        }
        $conditionLocale = '('.implode(' OR ', $departementsDrom).')'
            .' AND '.self::conditionLocaleDrom('z')
            ." AND z.srs IN ({$crsLocaux})"
            .' AND z.srs = c.srs_local';
        $db->statement(
            "INSERT INTO {$pivotTable} ({$pivotIdColumn}, insee, surface_ha, part_zonage, part_commune)"
            .' SELECT z.id, c.insee,'
            .' ROUND((a.ha)::numeric, 4),'
            .' ROUND((100.0 * a.ha / NULLIF(z.superficie_calc_ha, 0))::numeric, 3),'
            .' ROUND((100.0 * a.ha / NULLIF(c.superf_calc_ha, 0))::numeric, 3)'
            ." FROM {$zonesTable} z"
            .' JOIN portail_tmp_communes c ON ST_Intersects(z.geom4326::geography, c.geom4326::geography)'
            .' JOIN LATERAL (SELECT CASE'
            ." WHEN z.territoire = 'metrop' AND z.srs = 2154 AND c.srs_local = 2154 AND c.dept NOT LIKE '97%'"
            .' THEN ST_Area(ST_Intersection(z.geom2154, c.geom2154)) / 10000.0'
            ." WHEN {$conditionLocale}"
            .' THEN ST_Area(ST_Intersection(z.geom, c.geom_local)) / 10000.0'
            .' ELSE ST_Area(ST_Intersection(z.geom4326::geography, c.geom4326::geography)) / 10000.0'
            .' END AS ha) a ON a.ha > 0'
            .' JOIN communes co ON co.insee = c.insee'
            ." JOIN {$cible[0]} r ON r.{$cible[1]} = z.id"
        );

        return ['nb' => (int) $db->scalar("SELECT COUNT(*) FROM {$pivotTable}"), 'communes_manquantes' => $communesManquantes];
    }

    /**
     * Croisement aires protégées × zonages (ZNIEFF et Natura 2000) dans le
     * CRS local commun ou geography : alimente les pivots ap_zonages / ap_natura de la fiche
     * AP (zonages recoupant l'aire, habitats FSD des sites Natura 2000
     * recoupant l'aire). STRICTEMENT précalculé — la production ne
     * recalcule jamais rien.
     *
     * Les tables de staging portail_tmp_znieff / portail_tmp_natura sont
     * TEMPORAIRES (session) : elles n'existent que si l'import ZNIEFF /
     * Natura a tourné dans la même commande (--source=all). Sinon les lignes
     * restaurées par InpnImportService (FIXES 3) sont conservées et on journalise.
     *
     * Comme pour croiser() : ne garder que les objets RÉELLEMENT écrits
     * dans les tables attributaires (jointure sur aires_protegees /
     * zonages / natura_sites) pour ne pas violer les FK.
     *
     * @param  ConnectionInterface|null  $connection  connexion dédiée pour tests PostGIS isolés
     * @return array<string, int> nombre de lignes par pivot
     */
    public function croiserAiresZonages(?ConnectionInterface $connection = null): array
    {
        $db = $connection ?? DB::connection();
        $croisements = [
            'ap_zonages' => ['portail_tmp_znieff', 'zonage_id', 'zonages', 'id'],
            'ap_natura' => ['portail_tmp_natura', 'site_code', 'natura_sites', 'code'],
        ];

        $retour = [];
        $crsLocaux = implode(', ', self::CRS_LOCAUX_DROM);
        $conditionLocaleAp = self::conditionLocaleDrom('a');
        $conditionLocaleZone = self::conditionLocaleDrom('z');
        foreach ($croisements as $pivot => [$tmp, $col, $cible, $cle]) {
            if (! $this->stagingExiste($tmp, $db)) {
                Log::warning("Croisement {$pivot} non recalculé : staging {$tmp} absent ; les lignes restaurées sont conservées.", ['pivot' => $pivot]);
                $retour[$pivot] = (int) $db->table($pivot)->count();

                continue;
            }

            $db->table($pivot)->delete();
            $db->statement(
                "INSERT INTO {$pivot} (ap_id, {$col}, surface_ha, part_ap, part_zonage)"
                .' SELECT a.id, z.id,'
                .' ROUND((i.ha)::numeric, 4),'
                .' ROUND((100.0 * i.ha / NULLIF(a.superficie_calc_ha, 0))::numeric, 3),'
                .' ROUND((100.0 * i.ha / NULLIF(z.superficie_calc_ha, 0))::numeric, 3)'
                .' FROM portail_tmp_apa a'
                ." JOIN {$tmp} z ON ST_Intersects(a.geom4326::geography, z.geom4326::geography)"
                .' JOIN LATERAL (SELECT CASE'
                ." WHEN a.territoire = 'metrop' AND z.territoire = 'metrop' AND a.srs = 2154 AND z.srs = 2154"
                .' THEN ST_Area(ST_Intersection(a.geom2154, z.geom2154)) / 10000.0'
                ." WHEN a.territoire = z.territoire AND a.srs = z.srs AND a.srs IN ({$crsLocaux}) AND {$conditionLocaleAp} AND {$conditionLocaleZone}"
                .' THEN ST_Area(ST_Intersection(a.geom, z.geom)) / 10000.0'
                .' ELSE ST_Area(ST_Intersection(a.geom4326::geography, z.geom4326::geography)) / 10000.0'
                .' END AS ha) i ON i.ha > 0'
                .' JOIN aires_protegees r ON r.id = a.id'
                ." JOIN {$cible} c ON c.{$cle} = z.id"
            );
            $retour[$pivot] = (int) $db->scalar("SELECT COUNT(*) FROM {$pivot}");
        }

        return $retour;
    }

    /**
     * Vrai si la table de staging (TEMP, donc de la session en cours)
     * existe encore — to_regclass trouve les tables temporaires via
     * pg_temp en tête du search_path.
     */
    private function stagingExiste(string $table, ?ConnectionInterface $connection = null): bool
    {
        $db = $connection ?? DB::connection();

        return (bool) $db->scalar("SELECT to_regclass('{$table}') IS NOT NULL");
    }

    /**
     * Reporte sur la table définitive les mesures calculées en staging :
     * superficie (géométrie, affichée) et bbox WGS84 (numérique — jamais
     * de géométrie stockée).
     *
     * Signature générique : table, colonne clé, colonne superficie.
     */
    public function reporterMesures(string $table, string $keyColumn, string $zonesTable): int
    {
        return DB::affectingStatement(
            "UPDATE {$table} t SET"
            .' superficie_ha = ROUND(z.superficie_calc_ha::numeric, 2),'
            .' bbox_min_lng = ROUND(ST_XMin(e)::numeric, 6),'
            .' bbox_max_lng = ROUND(ST_XMax(e)::numeric, 6),'
            .' bbox_min_lat = ROUND(ST_YMin(e)::numeric, 6),'
            .' bbox_max_lat = ROUND(ST_YMax(e)::numeric, 6)'
            ." FROM {$zonesTable} z"
            .' CROSS JOIN LATERAL (SELECT ST_Envelope(z.geom4326) AS e) env'
            ." WHERE z.id = t.{$keyColumn}"
        );
    }

    /**
     * Paires de communes voisines (≤ rayon config) : Lambert-93 entre
     * communes métropolitaines, geography dès qu'une commune est outre-mer.
     * Paires normalisées (insee_a < insee_b).
     *
     * M6 : avec $dept, seules les paires touchant le département sont
     * supprimées et reconstruites — les paires hors département sont préservées.
     *
     * @param  ConnectionInterface|null  $connection  connexion dédiée pour tests PostGIS isolés
     */
    public function pairesVoisines(?string $dept = null, ?ConnectionInterface $connection = null): int
    {
        $db = $connection ?? DB::connection();
        $rayon = (int) config('portail.voisines.rayon_m');

        $db->statement('CREATE INDEX IF NOT EXISTS portail_tmp_communes_center_idx ON portail_tmp_communes USING GIST (center)');
        $db->statement('CREATE INDEX IF NOT EXISTS portail_tmp_communes_center4326_geog_idx ON portail_tmp_communes USING GIST ((center4326::geography))');
        $db->statement('ANALYZE portail_tmp_communes');

        if ($dept === null) {
            $db->table('commune_communes')->delete();

            // Préserver le calcul métropolitain historique.
            $db->statement(
                'INSERT INTO commune_communes (insee_a, insee_b, distance_m)'
                .' SELECT c1.insee, c2.insee, ROUND(ST_Distance(c1.center, c2.center))::int'
                .' FROM portail_tmp_communes c1'
                ." JOIN portail_tmp_communes c2 ON c1.insee < c2.insee AND c1.srs_local = 2154 AND c2.srs_local = 2154 AND ST_DWithin(c1.center, c2.center, {$rayon})"
            );
            $db->statement(
                'INSERT INTO commune_communes (insee_a, insee_b, distance_m)'
                .' SELECT c1.insee, c2.insee, ROUND(ST_Distance(c1.center4326::geography, c2.center4326::geography))::int'
                .' FROM portail_tmp_communes c1'
                ." JOIN portail_tmp_communes c2 ON c1.insee < c2.insee AND (c1.srs_local <> 2154 OR c2.srs_local <> 2154) AND ST_DWithin(c1.center4326::geography, c2.center4326::geography, {$rayon})"
            );
        } else {
            $like = $dept.'%';
            $db->table('commune_communes')
                ->where('insee_a', 'like', $like)
                ->orWhere('insee_b', 'like', $like)
                ->delete();

            $base = '(SELECT insee, dept,'
                .' ST_Transform(ST_SetSRID(ST_MakePoint(lng, lat), 4326), 2154) AS center2154,'
                .' ST_SetSRID(ST_MakePoint(lng, lat), 4326) AS center4326'
                .' FROM communes WHERE lat IS NOT NULL AND lng IS NOT NULL)';

            // Paires métropolitaines : calcul historique inchangé.
            $db->statement(
                'INSERT INTO commune_communes (insee_a, insee_b, distance_m)'
                .' SELECT LEAST(c1.insee, c2.insee), GREATEST(c1.insee, c2.insee),'
                .' ROUND(ST_Distance(c1.center, c2.center2154))::int'
                .' FROM portail_tmp_communes c1'
                ." JOIN {$base} c2 ON c1.insee <> c2.insee AND ST_DWithin(c1.center, c2.center2154, {$rayon})"
                ." WHERE c1.srs_local = 2154 AND c2.dept NOT LIKE '97%'"
                .' ON CONFLICT (insee_a, insee_b) DO NOTHING'
            );
            // Toute paire impliquant un DROM utilise la distance géodésique.
            $db->statement(
                'INSERT INTO commune_communes (insee_a, insee_b, distance_m)'
                .' SELECT LEAST(c1.insee, c2.insee), GREATEST(c1.insee, c2.insee),'
                .' ROUND(ST_Distance(c1.center4326::geography, c2.center4326::geography))::int'
                .' FROM portail_tmp_communes c1'
                ." JOIN {$base} c2 ON c1.insee <> c2.insee AND ST_DWithin(c1.center4326::geography, c2.center4326::geography, {$rayon})"
                ." WHERE c1.srs_local <> 2154 OR c2.dept LIKE '97%'"
                .' ON CONFLICT (insee_a, insee_b) DO NOTHING'
            );
        }

        return (int) $db->scalar('SELECT COUNT(*) FROM commune_communes');
    }

    // ------------------------------------------------------------------
    // Référentiels
    // ------------------------------------------------------------------

    /**
     * Valide la bbox WGS84 d'une commune avant staging ou réconciliation.
     * Les anciennes éditions a-com2025/2026 plaçaient les DROM en métropole :
     * un simple changement de CRS ne doit jamais les rendre acceptables.
     *
     * @param  array<string, mixed>|string  $geometry  géométrie GeoJSON décodée ou JSON
     */
    public function validerEmpriseCommune(string $insee, string $dept, array|string $geometry): void
    {
        if (is_string($geometry)) {
            $decoded = json_decode($geometry, true);
            if (! is_array($decoded)) {
                throw new RuntimeException("Géométrie GeoJSON invalide pour la commune {$insee}.");
            }
            $geometry = $decoded;
        }
        $coordinates = $geometry['coordinates'] ?? null;
        if (! is_array($coordinates)) {
            throw new RuntimeException("Coordonnées GeoJSON absentes pour la commune {$insee}.");
        }

        $bbox = [INF, INF, -INF, -INF];
        $this->lireBboxCoordonnees($coordinates, $bbox);
        if ($bbox[0] === INF || $bbox[1] === INF) {
            throw new RuntimeException("Géométrie vide pour la commune {$insee}.");
        }

        $cle = str_starts_with($dept, '97') ? $dept : 'metrop';
        $emprises = (array) config('portail.inpn.admin_express_emprises', []);
        $attendue = $emprises[$cle] ?? null;
        if (! is_array($attendue) || count($attendue) !== 4) {
            throw new RuntimeException("Emprise AdminExpress inconnue pour le département {$dept} (commune {$insee}).");
        }
        if ($bbox[0] < $attendue[0] || $bbox[1] < $attendue[1] || $bbox[2] > $attendue[2] || $bbox[3] > $attendue[3]) {
            throw new RuntimeException(sprintf(
                'Commune %s (dept %s) hors emprise AdminExpress : bbox [%s] attendue [%s].',
                $insee,
                $dept,
                implode(', ', array_map(fn (float $v): string => (string) round($v, 6), $bbox)),
                implode(', ', $attendue),
            ));
        }
    }

    /** @param array<int, float> $bbox [min_lng, min_lat, max_lng, max_lat] */
    private function lireBboxCoordonnees(mixed $node, array &$bbox): void
    {
        if (! is_array($node)) {
            return;
        }
        if (isset($node[0], $node[1]) && is_numeric($node[0]) && is_numeric($node[1])) {
            $lng = (float) $node[0];
            $lat = (float) $node[1];
            if (! is_finite($lng) || ! is_finite($lat)) {
                throw new RuntimeException('Coordonnée GeoJSON non finie.');
            }
            $bbox[0] = min($bbox[0], $lng);
            $bbox[1] = min($bbox[1], $lat);
            $bbox[2] = max($bbox[2], $lng);
            $bbox[3] = max($bbox[3], $lat);

            return;
        }
        foreach ($node as $child) {
            if (is_array($child)) {
                $this->lireBboxCoordonnees($child, $bbox);
            }
        }
    }

    /**
     * Normalise un code commune : INSEEC07331 ou 07331 → 07331.
     * Refuse les codes non COG (ex. « NR » des éditions AdminExpress pour
     * Saint-Martin/Saint-Barthélemy : hors périmètre MVP, documenté).
     */
    public function codeCommune(?string $raw): ?string
    {
        $code = strtoupper(trim((string) $raw));
        if (str_starts_with($code, 'INSEEC')) {
            $code = substr($code, 6);
        } elseif (str_starts_with($code, 'COM')) {
            $code = substr($code, 3);
        }
        if (! preg_match('/^([0-9]{2}|2A|2B)[0-9]{3}$/', $code)) {
            return null;
        }

        return $code;
    }

    /**
     * Normalise un code département INPG : INSEED973 ou 973 → 973.
     * À ne pas confondre avec codeCommune() : INSEED porte un département,
     * pas une commune (2 chiffres, 2A/2B ou 971–976 sur 3 caractères).
     */
    public function codeDepartement(?string $raw): ?string
    {
        $code = strtoupper(trim((string) $raw));
        if (str_starts_with($code, 'INSEED')) {
            $code = substr($code, 6);
        }
        if (! preg_match('/^([0-9]{2}|2A|2B|97[1-6])$/', $code)) {
            return null;
        }

        return $code;
    }

    /**
     * Département du code INSEE (2A/2B et 971–976 sur 3 caractères).
     */
    public function deptDuCode(string $insee): string
    {
        if (str_starts_with($insee, '97')) {
            return substr($insee, 0, 3);
        }

        return substr($insee, 0, 2);
    }

    /** CRS métrique local d'une commune ; aucune repréjection DROM en 2154. */
    public function srsLocalCommune(string $dept): int
    {
        if (! str_starts_with($dept, '97')) {
            return 2154;
        }

        $territoire = self::DEPT_TERRITOIRES_DROM[$dept] ?? throw new RuntimeException("CRS local inconnu pour le département {$dept}.");

        return self::TERRITOIRES_DROM[$territoire];
    }

    /**
     * Fichier GeoJSON AdminExpress (communes) — heuristique reprise de
     * l'Observatoire des ABC.
     */
    public function adminExpressFile(): ?string
    {
        $candidates = [];
        foreach ([
            (string) config('portail.inpn.admin_express_dir'),
            (string) config('portail.inpn.dir').'/admin-express',
        ] as $folder) {
            if (is_dir($folder)) {
                foreach (glob($folder.'/*.{geojson,json}', GLOB_BRACE) ?: [] as $f) {
                    if (! str_contains(mb_strtolower(basename($f)), 'topo')) {
                        $candidates[] = $f;
                    }
                }
            }
        }
        $candidates = array_values(array_unique($candidates));
        foreach ($candidates as $f) {
            if (mb_strtolower(basename($f)) === 'commune.geojson') {
                return $f; // extraction WFS IGN officielle, validée par le script dédié
            }
        }
        foreach ($candidates as $f) {
            if (str_starts_with(mb_strtolower(basename($f)), 'commune')) {
                return $f;
            }
        }

        $editions = [];
        foreach ($candidates as $f) {
            if (preg_match('/^a-com([0-9]{4})\.geojson$/i', basename($f), $m)) {
                $editions[(int) $m[1]][] = $f;
            }
        }
        if ($editions !== []) {
            krsort($editions);

            return reset($editions)[0];
        }
        foreach ($candidates as $f) {
            if (preg_match('/(^|[^a-z])com([0-9_.]|$)/i', basename($f))) {
                return $f; // a-com-test.geojson… (fixtures)
            }
        }
        foreach ($candidates as $f) {
            if (str_ends_with(mb_strtolower($f), '.geojson')) {
                return $f;
            }
        }

        return $candidates[0] ?? null;
    }

    /**
     * @param  array<int, string>  $codes
     * @param  array<int, array{nom: string, dept: string, srs_local: int, reg: string, population: int, superf: float}>  $props
     * @param  array<int, string>  $geometries
     */
    private function insererCommunesTemp(array $codes, array $props, array $geometries, ConnectionInterface $connection): void
    {
        $lignes = [];
        $bindings = [];
        foreach ($codes as $i => $code) {
            $lignes[] = '(?, ?, ?, ?, ?, ?, ?, ?)';
            $bindings[] = $code;
            $bindings[] = $props[$i]['nom'];
            $bindings[] = $props[$i]['dept'];
            $bindings[] = $props[$i]['reg'];
            $bindings[] = $props[$i]['population'];
            $bindings[] = $props[$i]['superf'];
            $bindings[] = $geometries[$i];
            $bindings[] = $props[$i]['srs_local'];
        }
        $connection->insert(
            'INSERT INTO portail_tmp_communes (insee, nom, dept, reg_code, population, superf_insee_ha, geom4326_json, srs_local)'
            .' VALUES '.implode(', ', $lignes),
            $bindings
        );
    }
}
