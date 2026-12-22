<?php

namespace Tests\Unit;

use App\Services\InpnImportService;
use App\Support\ShapefileReader;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ShapefileProjectionTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = storage_path('framework/testing/shapefile-projection-test');
        if (! is_dir($this->dir)) {
            mkdir($this->dir, 0777, true);
        }
        foreach (['shp', 'dbf', 'cpg'] as $extension) {
            $source = base_path('tests/fixtures/shapefile/ZNIEFF_TEST.'.$extension);
            if (is_file($source)) {
                copy($source, $this->dir.'/ZNIEFF_TEST.'.$extension);
            }
        }
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
        parent::tearDown();
    }

    #[DataProvider('projections')]
    public function test_srs_explicite_du_prj(string $wkt, ?int $expected): void
    {
        file_put_contents($this->dir.'/ZNIEFF_TEST.prj', $wkt);
        $reader = new ShapefileReader($this->dir.'/ZNIEFF_TEST.shp');

        $this->assertSame($expected, $reader->srsProjection());
    }

    public function test_fallback_sans_prj_accepte_une_bbox_entierement_en_degres(): void
    {
        $reader = $this->createMock(ShapefileReader::class);
        $reader->method('srsProjection')->willReturn(null);
        $reader->method('bbox')->willReturn(['minx' => -54.8, 'miny' => 1.5, 'maxx' => -51.5, 'maxy' => 5.9]);
        $service = (new \ReflectionClass(InpnImportService::class))->newInstanceWithoutConstructor();
        $methode = new \ReflectionMethod($service, 'srsDetecte');
        $methode->setAccessible(true);

        $this->assertSame(4326, $methode->invoke($service, $reader));
    }

    #[DataProvider('bboxesProjetees')]
    public function test_fallback_sans_prj_refuse_un_axe_projete(float $minx, float $miny, float $maxx, float $maxy): void
    {
        $reader = $this->createMock(ShapefileReader::class);
        $reader->method('srsProjection')->willReturn(null);
        $reader->method('bbox')->willReturn(['minx' => $minx, 'miny' => $miny, 'maxx' => $maxx, 'maxy' => $maxy]);
        $service = (new \ReflectionClass(InpnImportService::class))->newInstanceWithoutConstructor();
        $methode = new \ReflectionMethod($service, 'srsDetecte');
        $methode->setAccessible(true);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SRS projeté non reconnu');
        $methode->invoke($service, $reader);
    }

    /** @return array<string, array{float, float, float, float}> */
    public static function bboxesProjetees(): array
    {
        return [
            'axe X projeté' => [100000.0, 7000000.0, 100100.0, 7000100.0],
            'axe Y projeté malgré X petit' => [0.0, 7000000.0, 10.0, 7000100.0],
        ];
    }

    /** @return array<string, array{string, int|null}> */
    public static function projections(): array
    {
        return [
            'Lambert-93' => ['PROJCS["RGF93_Lambert_93",UNIT["Meter",1.0]]', 2154],
            'UTM WGS84 nord' => ['PROJCS["WGS_1984_UTM_Zone_20N",GEOGCS["GCS_WGS_1984"]]', 32620],
            'UTM WGS84 sud' => ['PROJCS["WGS_1984_UTM_Zone_38S",GEOGCS["GCS_WGS_1984"]]', 32738],
            'RGFG95 Guyane' => ['PROJCS["RGFG95_UTM_zone_22N",GEOGCS["GCS_Guyane95a"]]', 2972],
            'RGR92 Réunion' => ['PROJCS["RGR_1992_UTM_40S",GEOGCS["GCS_RGR_1992"]]', 2975],
            'autorité EPSG racine' => ['PROJCS["Personnalisé",AUTHORITY["EPSG","32621"]]', 32621],
            'WGS84 géographique' => ['GEOGCS["GCS_WGS_1984",DATUM["D_WGS_1984"]]', 4326],
            'projeté inconnu' => ['PROJCS["Inconnu",UNIT["Meter",1]]', null],
        ];
    }
}
