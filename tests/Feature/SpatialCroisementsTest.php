<?php

namespace Tests\Feature;

use App\Services\SpatialService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Intégration PostGIS des mesures locales/geography sur tables TEMP isolées.
 * Les tables métier sont masquées par des TEMP dans la session de test ;
 * aucune table permanente de la base locale n'est écrite.
 */
class SpatialCroisementsTest extends TestCase
{
    use RefreshDatabase;

    private const TABLES = [
        'portail_tmp_znieff', 'portail_tmp_natura', 'portail_tmp_apa',
        'portail_tmp_communes', 'communes', 'natura_sites', 'natura_communes',
        'aires_protegees', 'zonages', 'ap_zonages', 'ap_natura', 'commune_communes',
    ];

    private ?ConnectionInterface $postgis = null;

    protected function setUp(): void
    {
        parent::setUp();
        $host = getenv('PORTAIL_TEST_POSTGIS_HOST');
        if (! is_string($host) || $host === '') {
            $this->markTestSkipped('PostGIS de test non configuré (PORTAIL_TEST_POSTGIS_HOST).');
        }
        config()->set('database.connections.postgis_test', [
            'driver' => 'pgsql',
            'host' => $host,
            'port' => (int) (getenv('PORTAIL_TEST_POSTGIS_PORT') ?: 5432),
            'database' => getenv('PORTAIL_TEST_POSTGIS_DATABASE') ?: 'znieff',
            'username' => getenv('PORTAIL_TEST_POSTGIS_USERNAME') ?: 'znieff',
            'password' => getenv('PORTAIL_TEST_POSTGIS_PASSWORD') ?: 'znieff',
            'charset' => 'utf8',
            'prefix' => '',
            'schema' => 'public',
            'sslmode' => 'prefer',
        ]);
        DB::purge('postgis_test');
        $this->postgis = DB::connection('postgis_test');
        $this->creerTablesTemp();
    }

    protected function tearDown(): void
    {
        if ($this->postgis !== null) {
            foreach (self::TABLES as $table) {
                $this->postgis->statement("DROP TABLE IF EXISTS pg_temp.{$table}");
            }
            DB::disconnect('postgis_test');
            $this->postgis = null;
        }
        parent::tearDown();
    }

    public function test_intersection_drom_utilise_le_crs_local_partage(): void
    {
        $this->zone('portail_tmp_znieff', 'FRTEST', 2972, 'POLYGON((300000 400000,301000 400000,301000 401000,300000 401000,300000 400000))', territoire: 'guf');
        $this->finaliser('portail_tmp_znieff');
        $this->communeTemp('97301', '973', 2972, 'POLYGON((300500 400000,301500 400000,301500 401000,300500 401000,300500 400000))');
        $this->baseCommune('97301', '973');
        $this->postgis?->insert('INSERT INTO natura_sites (code) VALUES (?)', ['FRTEST']);

        $retour = app(SpatialService::class)->croiser('natura_communes', 'site_code', 'portail_tmp_znieff', $this->postgis);

        $this->assertSame(1, $retour['nb']);
        $this->assertSame(0, $retour['communes_manquantes']);
        $this->assertEqualsWithDelta(50.0, (float) $this->postgis?->scalar('SELECT surface_ha FROM natura_communes'), 0.0001);
        $this->assertEqualsWithDelta(50.0, (float) $this->postgis?->scalar('SELECT part_zonage FROM natura_communes'), 0.001);
        $this->assertEqualsWithDelta(50.0, (float) $this->postgis?->scalar('SELECT part_commune FROM natura_communes'), 0.001);
    }

    public function test_intersection_drom_exige_le_territoire_du_departement(): void
    {
        // GLP et MTQ partagent EPSG:32620 : le couple glp/32620 est valide,
        // mais une commune de 972 (mtq) impose geography, pas le plan local.
        $this->zone(
            'portail_tmp_znieff',
            'FRTEST',
            32620,
            'POLYGON((300000 400000,301000 400000,301000 401000,300000 401000,300000 400000))',
            territoire: 'glp',
        );
        $this->finaliser('portail_tmp_znieff');
        $this->communeTemp('97201', '972', 32620, 'POLYGON((300500 400000,301500 400000,301500 401000,300500 401000,300500 400000))');
        $this->baseCommune('97201', '972');
        $this->postgis?->insert('INSERT INTO natura_sites (code) VALUES (?)', ['FRTEST']);

        $retour = app(SpatialService::class)->croiser('natura_communes', 'site_code', 'portail_tmp_znieff', $this->postgis);

        $attendu = (float) $this->postgis?->scalar(
            'SELECT ST_Area(ST_Intersection(z.geom4326::geography, c.geom4326::geography)) / 10000.0'
            .' FROM portail_tmp_znieff z JOIN portail_tmp_communes c ON c.insee = \'97201\''
            .' WHERE z.id = \'FRTEST\''
        );
        $surface = (float) $this->postgis?->scalar('SELECT surface_ha FROM natura_communes');
        $this->assertSame(1, $retour['nb']);
        $this->assertEqualsWithDelta($attendu, $surface, 0.0001);
        $this->assertGreaterThan(0.0001, abs(50.0 - $surface));
    }

    public function test_intersection_metropole_conserve_le_calcul_lambert_93(): void
    {
        $this->zone('portail_tmp_znieff', 'FRTEST', 2154, 'POLYGON((500000 6500000,501000 6500000,501000 6501000,500000 6501000,500000 6500000))');
        $this->finaliser('portail_tmp_znieff');
        $this->communeTemp('27375', '27', 2154, 'POLYGON((500500 6500000,501500 6500000,501500 6501000,500500 6501000,500500 6500000))');
        $this->baseCommune('27375', '27');
        $this->postgis?->insert('INSERT INTO natura_sites (code) VALUES (?)', ['FRTEST']);

        $retour = app(SpatialService::class)->croiser('natura_communes', 'site_code', 'portail_tmp_znieff', $this->postgis);

        $this->assertSame(1, $retour['nb']);
        $this->assertEqualsWithDelta(50.0, (float) $this->postgis?->scalar('SELECT surface_ha FROM natura_communes'), 0.0001);
        $this->assertEqualsWithDelta(50.0, (float) $this->postgis?->scalar('SELECT part_zonage FROM natura_communes'), 0.001);
        $this->assertEqualsWithDelta(50.0, (float) $this->postgis?->scalar('SELECT part_commune FROM natura_communes'), 0.001);
    }

    public function test_intersection_multi_crs_utilise_geography(): void
    {
        $wgs = 'POLYGON((-149.5 -17.5,-149.4 -17.5,-149.4 -17.4,-149.5 -17.4,-149.5 -17.5))';
        $this->zoneDepuis4326('portail_tmp_znieff', 'FRTEST', 32705, $wgs, 'pyf');
        $this->finaliser('portail_tmp_znieff');
        $this->communeTempDepuis4326('97301', '973', 32620, $wgs);
        $this->baseCommune('97301', '973');
        $this->postgis?->insert('INSERT INTO natura_sites (code) VALUES (?)', ['FRTEST']);

        $retour = app(SpatialService::class)->croiser('natura_communes', 'site_code', 'portail_tmp_znieff', $this->postgis);

        $this->assertSame(1, $retour['nb']);
        $attendu = (float) $this->postgis?->scalar("SELECT ST_Area(ST_SetSRID(ST_GeomFromText('{$wgs}'), 4326)::geography) / 10000.0");
        $this->assertEqualsWithDelta($attendu, (float) $this->postgis?->scalar('SELECT surface_ha FROM natura_communes'), 0.0001);
        $this->assertEqualsWithDelta(100.0, (float) $this->postgis?->scalar('SELECT part_zonage FROM natura_communes'), 0.001);
    }

    public function test_croisement_aire_zonage_utilise_aussi_le_crs_local(): void
    {
        $this->zone('portail_tmp_apa', 'AP1', 2972, 'POLYGON((300000 400000,301000 400000,301000 401000,300000 401000,300000 400000))', 'ap', 'guf');
        $this->zone('portail_tmp_znieff', 'Z1', 2972, 'POLYGON((300500 400000,301500 400000,301500 401000,300500 401000,300500 400000))', territoire: 'guf');
        $this->finaliser('portail_tmp_apa');
        $this->finaliser('portail_tmp_znieff');
        $this->postgis?->statement('DROP TABLE pg_temp.portail_tmp_natura');
        $this->postgis?->insert('INSERT INTO aires_protegees (id) VALUES (?)', ['AP1']);
        $this->postgis?->insert('INSERT INTO zonages (id) VALUES (?)', ['Z1']);

        $retour = app(SpatialService::class)->croiserAiresZonages($this->postgis);

        $this->assertSame(1, $retour['ap_zonages']);
        $this->assertSame(0, $retour['ap_natura']);
        $this->assertEqualsWithDelta(50.0, (float) $this->postgis?->scalar('SELECT surface_ha FROM ap_zonages'), 0.0001);
        $this->assertEqualsWithDelta(50.0, (float) $this->postgis?->scalar('SELECT part_ap FROM ap_zonages'), 0.001);
        $this->assertEqualsWithDelta(50.0, (float) $this->postgis?->scalar('SELECT part_zonage FROM ap_zonages'), 0.001);
    }

    public function test_croisement_aire_zonage_exige_le_meme_territoire(): void
    {
        // EPSG:32738 est partagé par les Éparses et Mayotte : des SRID
        // identiques ne doivent pas autoriser un calcul plan entre epa et myt.
        $this->zone(
            'portail_tmp_apa',
            'AP1',
            32738,
            'POLYGON((500000 8650000,501000 8650000,501000 8651000,500000 8651000,500000 8650000))',
            'ap',
            'epa',
        );
        $this->zone(
            'portail_tmp_znieff',
            'Z1',
            32738,
            'POLYGON((500500 8650000,501500 8650000,501500 8651000,500500 8651000,500500 8650000))',
            territoire: 'myt',
        );
        $this->finaliser('portail_tmp_apa');
        $this->finaliser('portail_tmp_znieff');
        $this->postgis?->statement('DROP TABLE pg_temp.portail_tmp_natura');
        $this->postgis?->insert('INSERT INTO aires_protegees (id) VALUES (?)', ['AP1']);
        $this->postgis?->insert('INSERT INTO zonages (id) VALUES (?)', ['Z1']);

        $retour = app(SpatialService::class)->croiserAiresZonages($this->postgis);

        $attendu = (float) $this->postgis?->scalar(
            'SELECT ST_Area(ST_Intersection(a.geom4326::geography, z.geom4326::geography)) / 10000.0'
            .' FROM portail_tmp_apa a JOIN portail_tmp_znieff z ON z.id = \'Z1\''
            .' WHERE a.id = \'AP1\''
        );
        $surface = (float) $this->postgis?->scalar('SELECT surface_ha FROM ap_zonages');
        $this->assertSame(1, $retour['ap_zonages']);
        $this->assertSame(0, $retour['ap_natura']);
        $this->assertEqualsWithDelta($attendu, $surface, 0.0001);
        $this->assertGreaterThan(0.0001, abs(50.0 - $surface));
    }

    #[DataProvider('distancesNationales')]
    public function test_distances_nationales_metropole_et_drom(int $srs, string $dept, string $pointA, string $pointB, float $expected): void
    {
        $this->communeTemp('A0001', $dept, $srs, $pointA);
        $this->communeTemp('A0002', $dept, $srs, $pointB);

        $total = app(SpatialService::class)->pairesVoisines(null, $this->postgis);

        $this->assertSame(1, $total);
        $this->assertEqualsWithDelta($expected, (float) $this->postgis?->scalar('SELECT distance_m FROM commune_communes'), 1.0);
    }

    public function test_refresh_departemental_preserve_les_paires_hors_perimetre(): void
    {
        $this->communeTemp('97301', '973', 2972, 'POINT(300000 400000)');
        $this->baseCommunePoint('97301', '973', 2972, 'POINT(300000 400000)');
        $this->baseCommunePoint('97302', '973', 2972, 'POINT(301000 400000)');
        $this->baseCommunePoint('27375', '27', 2154, 'POINT(500000 6500000)');
        $this->postgis?->insert('INSERT INTO commune_communes (insee_a, insee_b, distance_m) VALUES (?, ?, ?), (?, ?, ?)', [
            '97101', '97199', 123,
            '97301', '97302', 999,
        ]);

        $total = app(SpatialService::class)->pairesVoisines('973', $this->postgis);

        $this->assertSame(2, $total);
        $this->assertSame(123, (int) $this->postgis?->scalar("SELECT distance_m FROM commune_communes WHERE insee_a = '97101' AND insee_b = '97199'"));
        $this->assertEqualsWithDelta(1000.0, (float) $this->postgis?->scalar("SELECT distance_m FROM commune_communes WHERE insee_a = '97301' AND insee_b = '97302'"), 1.0);
    }

    public function test_source_wfs_officielle_973_est_dans_la_bonne_emprise(): void
    {
        $dir = getenv('PORTAIL_TEST_ADMIN_EXPRESS_DIR');
        if (! is_string($dir) || $dir === '') {
            $this->markTestSkipped('Répertoire AdminExpress de test non configuré.');
        }
        config([
            'portail.inpn.admin_express_dir' => $dir,
            'portail.inpn.dir' => $dir.'/second-repertoire-ignore',
        ]);

        $retour = app(SpatialService::class)->construireCommunesTemp('973', null, $this->postgis);

        $this->assertSame(22, $retour['nb']);
        $this->assertCount(34877, $retour['codes']);
        $this->assertSame(2972, (int) $this->postgis?->scalar("SELECT srs_local FROM portail_tmp_communes WHERE insee = '97353'"));
        $this->assertSame(0, (int) $this->postgis?->scalar("SELECT COUNT(*) FROM portail_tmp_communes WHERE insee = '97353' AND geom2154 IS NOT NULL"));
        $this->assertSame(1, (int) $this->postgis?->scalar(
            "SELECT COUNT(*) FROM portail_tmp_communes WHERE insee = '97353'"
            .' AND ST_X(center4326) BETWEEN -54.8 AND -51.5'
            .' AND ST_Y(center4326) BETWEEN 1.5 AND 5.9',
        ));
        $this->assertEqualsWithDelta(
            1.0,
            (float) $this->postgis?->scalar("SELECT superf_calc_ha / NULLIF(superf_insee_ha, 0) FROM portail_tmp_communes WHERE insee = '97353'"),
            0.15,
        );
    }

    /** @return array<string, array{int, string, string, string, float}> */
    public static function distancesNationales(): array
    {
        return [
            'métropole Lambert-93' => [2154, '27', 'POINT(500000 6500000)', 'POINT(501000 6500000)', 1000.0],
            'DROM geography' => [2972, '973', 'POINT(300000 400000)', 'POINT(301000 400000)', 1000.0],
        ];
    }

    private function creerTablesTemp(): void
    {
        foreach (['portail_tmp_znieff', 'portail_tmp_natura', 'portail_tmp_apa'] as $table) {
            $this->postgis?->statement(
                "CREATE TEMP TABLE {$table} ("
                .' id varchar(20) NOT NULL, famille varchar(4) NOT NULL, nom text,'
                .' superficie_ref double precision, srs int NOT NULL, territoire varchar(10), geom geometry,'
                .' geom4326 geometry, geom2154 geometry, PRIMARY KEY (id, famille))'
            );
        }
        $this->postgis?->statement(
            'CREATE TEMP TABLE portail_tmp_communes ('
            .' insee varchar(5) PRIMARY KEY, nom text, dept text, reg_code text,'
            .' population int, superf_insee_ha double precision, geom4326_json text,'
            .' geom4326 geometry, geom2154 geometry, geom_local geometry, srs_local int,'
            .' center geometry, center4326 geometry, superf_calc_ha double precision)'
        );
        $this->postgis?->statement('CREATE TEMP TABLE communes (insee varchar(5) PRIMARY KEY, dept text, lat double precision, lng double precision)');
        $this->postgis?->statement('CREATE TEMP TABLE natura_sites (code varchar(20) PRIMARY KEY)');
        $this->postgis?->statement('CREATE TEMP TABLE natura_communes (site_code varchar(20), insee varchar(5), surface_ha double precision, part_zonage double precision, part_commune double precision)');
        $this->postgis?->statement('CREATE TEMP TABLE aires_protegees (id varchar(20) PRIMARY KEY)');
        $this->postgis?->statement('CREATE TEMP TABLE zonages (id varchar(20) PRIMARY KEY)');
        $this->postgis?->statement('CREATE TEMP TABLE ap_zonages (ap_id varchar(20), zonage_id varchar(20), surface_ha double precision, part_ap double precision, part_zonage double precision)');
        $this->postgis?->statement('CREATE TEMP TABLE ap_natura (ap_id varchar(20), site_code varchar(20), surface_ha double precision, part_ap double precision, part_zonage double precision)');
        $this->postgis?->statement('CREATE TEMP TABLE commune_communes (insee_a varchar(5), insee_b varchar(5), distance_m int, PRIMARY KEY (insee_a, insee_b))');
    }

    private function zone(string $table, string $id, int $srs, string $wkt, string $famille = 'z1', string $territoire = 'metrop'): void
    {
        $this->postgis?->insert(
            "INSERT INTO {$table} (id, famille, nom, superficie_ref, srs, territoire, geom) VALUES (?, ?, ?, NULL, ?, ?, ST_SetSRID(ST_GeomFromText(?), ?))",
            [$id, $famille, 'Zone test', $srs, $territoire, $wkt, $srs],
        );
    }

    private function zoneDepuis4326(string $table, string $id, int $srs, string $wgs, string $territoire = 'metrop'): void
    {
        $this->postgis?->insert(
            "INSERT INTO {$table} (id, famille, nom, superficie_ref, srs, territoire, geom) VALUES (?, 'z1', 'Zone test', NULL, ?, ?, ST_Transform(ST_SetSRID(ST_GeomFromText(?), 4326), CAST(? AS INTEGER)))",
            [$id, $srs, $territoire, $wgs, $srs],
        );
    }

    private function finaliser(string $table): void
    {
        app(SpatialService::class)->finaliserStaging($table, connection: $this->postgis);
    }

    private function communeTemp(string $insee, string $dept, int $srs, string $wkt): void
    {
        $geom = "ST_SetSRID(ST_GeomFromText('{$wkt}'), {$srs})";
        $this->postgis?->insert(
            'INSERT INTO portail_tmp_communes (insee, dept, srs_local, geom4326, geom2154, geom_local, center, center4326, superf_calc_ha)'
            ." VALUES (?, ?, ?, ST_Transform({$geom}, 4326), CASE WHEN {$srs} = 2154 THEN {$geom} ELSE NULL END, {$geom}, ST_Centroid({$geom}), ST_Transform(ST_Centroid({$geom}), 4326), ST_Area({$geom}) / 10000.0)",
            [$insee, $dept, $srs],
        );
    }

    private function communeTempDepuis4326(string $insee, string $dept, int $srs, string $wgs): void
    {
        $source = "ST_SetSRID(ST_GeomFromText('{$wgs}'), 4326)";
        $local = "ST_Transform({$source}, {$srs})";
        $this->postgis?->insert(
            'INSERT INTO portail_tmp_communes (insee, dept, srs_local, geom4326, geom2154, geom_local, center, center4326, superf_calc_ha)'
            ." VALUES (?, ?, ?, {$source}, CASE WHEN {$srs} = 2154 THEN {$local} ELSE NULL END, {$local}, ST_Centroid({$local}), ST_Transform(ST_Centroid({$local}), 4326), ST_Area({$local}) / 10000.0)",
            [$insee, $dept, $srs],
        );
    }

    private function baseCommune(string $insee, string $dept): void
    {
        $this->postgis?->insert('INSERT INTO communes (insee, dept) VALUES (?, ?)', [$insee, $dept]);
    }

    private function baseCommunePoint(string $insee, string $dept, int $srs, string $wkt): void
    {
        $geom = "ST_SetSRID(ST_GeomFromText('{$wkt}'), {$srs})";
        $this->postgis?->insert(
            'INSERT INTO communes (insee, dept, lng, lat)'
            ." VALUES (?, ?, ST_X(ST_Transform({$geom}, 4326)), ST_Y(ST_Transform({$geom}, 4326)))",
            [$insee, $dept],
        );
    }
}
