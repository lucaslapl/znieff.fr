<?php

namespace Tests\Feature;

use App\Services\SpatialService;
use App\Support\ShapefileReader;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * FIXES 1 + 2 : garde PostGIS contre les géométries non polygonales et
 * vérification des mesures dans le CRS local ou geography. La connexion
 * PostGIS est séparée de la base SQLite de test ; seules des tables TEMP
 * dédiées sont créées, puis supprimées.
 *
 * En CI sans PORTAIL_TEST_POSTGIS_HOST, ces tests d'intégration sont skippés.
 * En local Docker, fournir au minimum PORTAIL_TEST_POSTGIS_HOST=postgis.
 */
class SpatialStagingGuardTest extends TestCase
{
    use RefreshDatabase;

    private const TABLE = 'portail_tmp_guard_test';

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
        $this->postgis->statement('DROP TABLE IF EXISTS '.self::TABLE);
        $this->postgis->statement(
            'CREATE TEMP TABLE '.self::TABLE.' ('
            .' id varchar(20) NOT NULL, famille varchar(4) NOT NULL, nom text,'
            .' superficie_ref double precision, srs int NOT NULL, territoire varchar(10), geom geometry,'
            .' geom4326 geometry, geom2154 geometry,'
            .' PRIMARY KEY (id, famille))'
        );
    }

    protected function tearDown(): void
    {
        if ($this->postgis !== null) {
            $this->postgis->statement('DROP TABLE IF EXISTS '.self::TABLE);
            DB::disconnect('postgis_test');
            $this->postgis = null;
        }

        parent::tearDown();
    }

    #[DataProvider('geometriesRefusees')]
    public function test_refuse_les_geometries_non_polygonales_sans_les_modifier(string $wkt, string $type): void
    {
        $this->inserer($wkt);
        $avant = $this->postgis?->scalar('SELECT ST_AsText(geom) FROM '.self::TABLE);

        $exception = null;
        try {
            app(SpatialService::class)->finaliserStaging(self::TABLE, connection: $this->postgis);
        } catch (RuntimeException $e) {
            $exception = $e;
        }

        $this->assertInstanceOf(RuntimeException::class, $exception, 'La géométrie non polygonale aurait dû être refusée.');
        $this->assertStringContainsString('1 ligne(s)', $exception->getMessage());
        $this->assertStringContainsString('Z1/z1', $exception->getMessage());
        $this->assertStringContainsString($type, $exception->getMessage());
        $this->assertStringContainsString('avant extraction/suppression', $exception->getMessage());
        $this->assertSame($avant, $this->postgis?->scalar('SELECT ST_AsText(geom) FROM '.self::TABLE));
        $this->assertSame(1, (int) $this->postgis?->scalar('SELECT COUNT(*) FROM '.self::TABLE));
    }

    #[DataProvider('geometriesAcceptees')]
    public function test_accepte_les_geometries_exclusivement_polygonales(string $wkt, float $surfaceHa): void
    {
        $this->inserer($wkt);

        app(SpatialService::class)->finaliserStaging(self::TABLE, connection: $this->postgis);

        $this->assertSame(1, (int) $this->postgis?->scalar('SELECT COUNT(*) FROM '.self::TABLE));
        $this->assertEqualsWithDelta(
            $surfaceHa,
            (float) $this->postgis?->scalar('SELECT superficie_calc_ha FROM '.self::TABLE),
            0.000001,
        );
        $this->assertSame(2154, (int) $this->postgis?->scalar('SELECT ST_SRID(geom) FROM '.self::TABLE));
        $this->assertSame(1, (int) $this->postgis?->scalar('SELECT COUNT(*) FROM '.self::TABLE.' WHERE geom2154 IS NOT NULL'));
        $this->assertSame(4326, (int) $this->postgis?->scalar('SELECT ST_SRID(geom4326) FROM '.self::TABLE));
    }

    public function test_conserve_la_reparation_d_un_polygone_invalide(): void
    {
        // Deux triangles de 2 500 m² chacun : MakeValid répare le polygone
        // auto-intersecté, puis l'extraction conserve ses deux composants.
        $this->inserer('POLYGON((0 0,100 100,100 0,0 100,0 0))');

        app(SpatialService::class)->finaliserStaging(self::TABLE, connection: $this->postgis);

        $this->assertSame(1, (int) $this->postgis?->scalar('SELECT COUNT(*) FROM '.self::TABLE));
        $this->assertEqualsWithDelta(0.5, (float) $this->postgis?->scalar('SELECT superficie_calc_ha FROM '.self::TABLE), 0.000001);
    }

    public function test_crs_local_drom_conserve_le_srid_source_et_la_surface(): void
    {
        $this->inserer(
            'POLYGON((300000 400000,301000 400000,301000 401000,300000 401000,300000 400000))',
            2972,
            'GUF1',
            'guf',
        );

        app(SpatialService::class)->finaliserStaging(self::TABLE, connection: $this->postgis);

        $this->assertEqualsWithDelta(100.0, (float) $this->postgis?->scalar('SELECT superficie_calc_ha FROM '.self::TABLE), 0.000001);
        $this->assertSame(2972, (int) $this->postgis?->scalar('SELECT ST_SRID(geom) FROM '.self::TABLE));
        $this->assertSame(4326, (int) $this->postgis?->scalar('SELECT ST_SRID(geom4326) FROM '.self::TABLE));
        $this->assertSame(0, (int) $this->postgis?->scalar('SELECT COUNT(*) FROM '.self::TABLE.' WHERE geom2154 IS NOT NULL'));
        $this->assertSame(1, (int) $this->postgis?->scalar(
            'SELECT COUNT(*) FROM '.self::TABLE
            .' WHERE ST_XMin(geom4326) BETWEEN -54.8 AND -51.5'
            .' AND ST_YMin(geom4326) BETWEEN 1.5 AND 5.9',
        ));
    }

    public function test_territoire_hors_crs_drom_utilise_geography(): void
    {
        $this->inserer(
            'POLYGON((500000 8000000,501000 8000000,501000 8001000,500000 8001000,500000 8000000))',
            32705,
            'PYF1',
            'pyf',
        );

        app(SpatialService::class)->finaliserStaging(self::TABLE, connection: $this->postgis);

        $this->assertEqualsWithDelta(
            (float) $this->postgis?->scalar('SELECT ST_Area(geom4326::geography) / 10000.0 FROM '.self::TABLE),
            (float) $this->postgis?->scalar('SELECT superficie_calc_ha FROM '.self::TABLE),
            0.000001,
        );
        $this->assertEqualsWithDelta(100.0, (float) $this->postgis?->scalar('SELECT superficie_calc_ha FROM '.self::TABLE), 2.0);
        $this->assertSame(0, (int) $this->postgis?->scalar('SELECT COUNT(*) FROM '.self::TABLE.' WHERE geom2154 IS NOT NULL'));
    }

    public function test_srid_partage_ne_suffit_pas_a_selectionner_le_crs_local(): void
    {
        // Mayotte et les Éparses partagent EPSG:32738 dans les sources INPN :
        // seul le couple territoire/SRID myt/32738 autorise le calcul local.
        $wkt = 'POLYGON((500000 8650000,501000 8650000,501000 8651000,500000 8651000,500000 8650000))';
        $this->inserer($wkt, 32738, 'MYT1', 'myt');
        $this->inserer($wkt, 32738, 'EPA1', 'epa');

        app(SpatialService::class)->finaliserStaging(self::TABLE, connection: $this->postgis);

        $mayotte = (float) $this->postgis?->scalar('SELECT superficie_calc_ha FROM '.self::TABLE." WHERE id = 'MYT1'");
        $eparses = (float) $this->postgis?->scalar('SELECT superficie_calc_ha FROM '.self::TABLE." WHERE id = 'EPA1'");
        $geographyEparses = (float) $this->postgis?->scalar(
            'SELECT ST_Area(geom4326::geography) / 10000.0 FROM '.self::TABLE." WHERE id = 'EPA1'"
        );
        $this->assertEqualsWithDelta(100.0, $mayotte, 0.000001);
        $this->assertEqualsWithDelta($geographyEparses, $eparses, 0.000001);
        $this->assertGreaterThan(0.000001, abs(100.0 - $eparses));
        $this->assertSame(0, (int) $this->postgis?->scalar('SELECT COUNT(*) FROM '.self::TABLE.' WHERE geom2154 IS NOT NULL'));
    }

    public function test_cas_reel_guyane_030120047_retrouve_la_reference_inpn(): void
    {
        $file = getenv('PORTAIL_TEST_ZNIEFF_GUF');
        if (! is_string($file) || $file === '') {
            $this->markTestSkipped('Shapefile GUF de test non configuré (PORTAIL_TEST_ZNIEFF_GUF).');
        }
        $reader = new ShapefileReader($file);
        $trouve = null;
        foreach ($reader->records() as $record) {
            if (($record['attrs']['ID_MNHN'] ?? '') === '030120047') {
                $trouve = $record;
                break;
            }
        }
        $this->assertNotNull($trouve, 'Zone 030120047 absente du shapefile GUF.');
        $this->inserer((string) $trouve['wkt'], 2972, '030120047', 'guf');

        app(SpatialService::class)->finaliserStaging(self::TABLE, connection: $this->postgis);

        $reference = (float) $trouve['attrs']['SUPERFICIE'] / 10000.0;
        $calculee = (float) $this->postgis?->scalar('SELECT superficie_calc_ha FROM '.self::TABLE);
        $this->assertEqualsWithDelta(66541.636624, $reference, 0.0001);
        $this->assertEqualsWithDelta($reference, $calculee, 0.01);
        $this->assertGreaterThan(1000.0, abs(108625.04 - $calculee));
    }

    /** @return array<string, array{string, string}> */
    public static function geometriesRefusees(): array
    {
        return [
            'point' => ['POINT(0 0)', 'ST_Point'],
            'linestring' => ['LINESTRING(0 0,10 10)', 'ST_LineString'],
            'multi-point' => ['MULTIPOINT((0 0),(1 1))', 'ST_MultiPoint'],
            'multi-linestring' => ['MULTILINESTRING((0 0,10 10))', 'ST_MultiLineString'],
            'collection mixte' => [
                'GEOMETRYCOLLECTION(POINT(0 0),LINESTRING(0 0,10 10),POLYGON((0 0,100 0,100 100,0 100,0 0)))',
                'ST_GeometryCollection',
            ],
        ];
    }

    /** @return array<string, array{string, float}> */
    public static function geometriesAcceptees(): array
    {
        $polygone = 'POLYGON((0 0,100 0,100 100,0 100,0 0))';

        return [
            'polygone' => [$polygone, 1.0],
            'multi-polygone' => ['MULTIPOLYGON(((0 0,100 0,100 100,0 100,0 0)))', 1.0],
            'collection de polygones' => [
                'GEOMETRYCOLLECTION('.$polygone.',POLYGON((200 0,300 0,300 100,200 100,200 0)))',
                2.0,
            ],
            'collection imbriquée de polygones' => [
                'GEOMETRYCOLLECTION(GEOMETRYCOLLECTION('.$polygone.'))',
                1.0,
            ],
        ];
    }

    private function inserer(string $wkt, int $srs = 2154, string $id = 'Z1', string $territoire = 'metrop'): void
    {
        $this->postgis?->insert(
            'INSERT INTO '.self::TABLE.' (id, famille, nom, superficie_ref, srs, territoire, geom)'
            .' VALUES (?, ?, ?, ?, ?, ?, ST_SetSRID(ST_GeomFromText(?), ?))',
            [$id, 'z1', 'Zone test', null, $srs, $territoire, $wkt, $srs],
        );
    }
}
