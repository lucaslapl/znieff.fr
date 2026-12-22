<?php

namespace Tests\Unit;

use App\Services\SpatialService;
use RuntimeException;
use Tests\TestCase;

class AdminExpressSourceTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = storage_path('framework/testing/adminexpress-source-test');
        if (! is_dir($this->dir)) {
            mkdir($this->dir, 0777, true);
        }
        config([
            'portail.inpn.admin_express_dir' => $this->dir,
            'portail.inpn.dir' => $this->dir.'/sans-second-repertoire',
        ]);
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

    public function test_source_officielle_puis_edition_la_plus_recente_sont_deterministes(): void
    {
        foreach (['a-com2025.geojson', 'a-com2026.geojson', 'commune.geojson'] as $file) {
            file_put_contents($this->dir.'/'.$file, '{}');
        }
        $spatial = app(SpatialService::class);

        $this->assertSame($this->dir.'/commune.geojson', $spatial->adminExpressFile());
        unlink($this->dir.'/commune.geojson');
        $this->assertSame($this->dir.'/a-com2026.geojson', $spatial->adminExpressFile());
        unlink($this->dir.'/a-com2026.geojson');
        $this->assertSame($this->dir.'/a-com2025.geojson', $spatial->adminExpressFile());
    }

    public function test_emprise_guyane_valide(): void
    {
        app(SpatialService::class)->validerEmpriseCommune('97353', '973', [
            'type' => 'Point', 'coordinates' => [-54.16700643, 3.22243961],
        ]);
        $this->addToAssertionCount(1);
    }

    public function test_ancienne_geometrie_guyanaise_en_metropole_est_refusee(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('hors emprise AdminExpress');
        app(SpatialService::class)->validerEmpriseCommune('97353', '973', [
            'type' => 'Point', 'coordinates' => [-3.79018099, 43.53529955],
        ]);
    }

    public function test_departement_outre_mer_inconnu_est_refuse(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Emprise AdminExpress inconnue');
        app(SpatialService::class)->validerEmpriseCommune('97701', '977', [
            'type' => 'Point', 'coordinates' => [-63.0, 18.0],
        ]);
    }
}
