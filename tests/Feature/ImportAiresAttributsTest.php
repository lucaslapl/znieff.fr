<?php

namespace Tests\Feature;

use App\Services\InpnImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PDO;
use Tests\TestCase;

/**
 * Import des aires protégées en mode « attributs seuls » (SQLite, sans
 * PostGIS) : fixture GPKG construite à la volée avec le schéma « ENP »
 * de l'INPN (CdENP, NomENP, TypeENP…). Le chemin spatial (intersections,
 * GeoJSON) est validé en local Docker par l'import réel + portail:check —
 * jamais dans la CI GitHub Actions.
 */
class ImportAiresAttributsTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/portail-aires-'.uniqid();
        mkdir($this->dir.'/Espaces Protégés', 0777, true);
        config(['portail.inpn.dir' => $this->dir]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/Espaces Protégés/*.gpkg') ?: [] as $fichier) {
            unlink($fichier);
        }
        rmdir($this->dir.'/Espaces Protégés');
        rmdir($this->dir);

        parent::tearDown();
    }

    public function test_importe_les_attributs_du_schema_enp(): void
    {
        $this->creerGpkg('sig_test.gpkg', [
            [
                'cd' => 'FR3800433',
                'nom' => 'Étangs de grand et petit cul-de-sac',
                'type' => 'Arrêté de protection de biotope',
                'surf' => 18.34871,
                'doc' => 'true',
                'gest' => 'Office français de la biodiversité',
                'crea' => '1992-07-27',
                'maj' => '2009-04-06',
            ],
            [
                'cd' => 'FR4300030',
                'nom' => "Pelouses calcaires des coteaux de l'Yonne",
                'type' => 'Arrêté de protection des habitats naturels',
                'surf' => null,
                'lien' => 'https://inpn.mnhn.fr/espace/protege/FR4300030',
            ],
        ]);

        $retour = app(InpnImportService::class)->importAires(null, null, avecGeojson: false);

        $this->assertFalse($retour['spatial']);
        $this->assertSame(2, $retour['aires']);
        $this->assertDatabaseCount('aires_protegees', 2);

        $appb = DB::table('aires_protegees')->where('id', 'FR3800433')->first();
        $this->assertNotNull($appb);
        $this->assertSame('APPB', $appb->type_code);
        $this->assertSame('Arrêté de protection de biotope', $appb->type_nom);
        $this->assertSame('Étangs de grand et petit cul-de-sac', $appb->nom);
        $this->assertEqualsWithDelta(18.3487, (float) $appb->superficie_ref_ha, 0.001);
        $this->assertSame('Office français de la biodiversité', $appb->gestionnaire);
        $this->assertSame('Nature', $appb->objectif_protection);
        $this->assertTrue((bool) $appb->doc_gestion);
        $this->assertSame('1992-07-27', $appb->date_crea_sign);
        $this->assertSame('2009-04-06', $appb->date_modif_geo);
        $this->assertSame('test', $appb->territoire);
        $this->assertSame('https://inpn.mnhn.fr/espace/protege/FR3800433', $appb->url_inpn);

        $aphn = DB::table('aires_protegees')->where('id', 'FR4300030')->first();
        $this->assertNotNull($aphn);
        // Libellé hors portail.ap_types : code générique, libellé source conservé.
        $this->assertSame('AP', $aphn->type_code);
        $this->assertSame('Arrêté de protection des habitats naturels', $aphn->type_nom);
        $this->assertNull($aphn->gestionnaire);
        $this->assertFalse((bool) $aphn->doc_gestion);
        $this->assertSame('https://inpn.mnhn.fr/espace/protege/FR4300030', $aphn->url_inpn);
    }

    public function test_les_cd_enp_dupliques_entre_territoires_sont_ignores(): void
    {
        $this->creerGpkg('sig_alpha.gpkg', [
            ['cd' => 'FR3800433', 'nom' => 'Première occurrence', 'type' => 'Arrêté de protection de biotope'],
        ]);
        $this->creerGpkg('sig_beta.gpkg', [
            ['cd' => 'FR3800433', 'nom' => 'Doublon entre territoires', 'type' => 'Arrêté de protection de biotope'],
            ['cd' => 'FR7400007', 'nom' => 'Sanctuaire Agoa', 'type' => 'Zone protégée de la convention de Carthagène (Caraïbes)'],
        ]);

        $retour = app(InpnImportService::class)->importAires(null, null, avecGeojson: false);

        $this->assertSame(2, $retour['aires']);
        $this->assertSame('Première occurrence', DB::table('aires_protegees')->where('id', 'FR3800433')->value('nom'));
    }

    /** FIXES 3 : un mono-import AP préserve ses trois pivots pour les aires conservées. */
    public function test_preserve_les_pivots_des_aires_conservees(): void
    {
        $this->creerGpkg('sig_test.gpkg', [
            ['cd' => 'FR3800433', 'nom' => 'Aire conservée', 'type' => 'Arrêté de protection de biotope'],
            ['cd' => 'FR4300030', 'nom' => 'Autre aire', 'type' => 'Arrêté de protection de biotope'],
        ]);
        $service = app(InpnImportService::class);
        $service->importAires(null, null, avecGeojson: false);

        DB::table('communes')->insert([
            'insee' => '27375', 'slug' => 'louviers', 'nom' => 'Louviers', 'dept' => '27',
        ]);
        DB::table('zonages')->insert([
            'id' => '230009093', 'famille' => 'z2', 'nom' => 'ZNIEFF test', 'territoire' => 'metrop',
        ]);
        DB::table('natura_sites')->insert([
            'code' => 'FR2300128', 'type' => 'SIC', 'nom' => 'Site test', 'territoire' => 'metrop',
        ]);
        DB::table('aires_protegees')->insert([
            'id' => 'FR9999999', 'type_code' => 'APPB', 'type_nom' => 'APPB',
            'nom' => 'Aire hors référentiel', 'territoire' => 'metrop',
        ]);

        foreach (['FR3800433', 'FR9999999'] as $apId) {
            DB::table('ap_communes')->insert([
                'ap_id' => $apId, 'insee' => '27375', 'surface_ha' => 1.0,
                'part_zonage' => 2.0, 'part_commune' => 3.0,
            ]);
            DB::table('ap_zonages')->insert([
                'ap_id' => $apId, 'zonage_id' => '230009093', 'surface_ha' => 4.0,
                'part_ap' => 5.0, 'part_zonage' => 6.0,
            ]);
            DB::table('ap_natura')->insert([
                'ap_id' => $apId, 'site_code' => 'FR2300128', 'surface_ha' => 7.0,
                'part_ap' => 8.0, 'part_zonage' => 9.0,
            ]);
        }

        $service->importAires(null, null, avecGeojson: false);

        $this->assertDatabaseHas('ap_communes', ['ap_id' => 'FR3800433', 'insee' => '27375', 'surface_ha' => 1.0]);
        $this->assertDatabaseHas('ap_zonages', ['ap_id' => 'FR3800433', 'zonage_id' => '230009093', 'surface_ha' => 4.0]);
        $this->assertDatabaseHas('ap_natura', ['ap_id' => 'FR3800433', 'site_code' => 'FR2300128', 'surface_ha' => 7.0]);
        $this->assertDatabaseMissing('ap_communes', ['ap_id' => 'FR9999999']);
        $this->assertDatabaseMissing('ap_zonages', ['ap_id' => 'FR9999999']);
        $this->assertDatabaseMissing('ap_natura', ['ap_id' => 'FR9999999']);
    }

    public function test_refuse_un_perimetre_vide_sans_effacer_les_aires(): void
    {
        DB::table('aires_protegees')->insert([
            'id' => 'FR3800433', 'type_code' => 'APPB', 'type_nom' => 'APPB',
            'nom' => 'Aire sentinelle', 'territoire' => 'metrop',
        ]);
        $this->creerGpkg('sig_vide.gpkg', []);

        try {
            app(InpnImportService::class)->importAires(null, null, avecGeojson: false);
            $this->fail('Un périmètre vide aurait dû avorter avant le DELETE.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Périmètre aires protégées vide', $e->getMessage());
        }

        $this->assertDatabaseHas('aires_protegees', ['id' => 'FR3800433', 'nom' => 'Aire sentinelle']);
    }

    /**
     * Écrit un GPKG minimal (gpkg_contents + gpkg_geometry_columns +
     * une couche au schéma ENP 2025) avec les lignes données.
     *
     * @param  array<int, array<string, string|float|null>>  $lignes
     */
    private function creerGpkg(string $nom, array $lignes): void
    {
        $pdo = new PDO('sqlite:'.$this->dir.'/Espaces Protégés/'.$nom);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE gpkg_contents (table_name TEXT, data_type TEXT)');
        $pdo->exec('CREATE TABLE gpkg_geometry_columns (table_name TEXT, column_name TEXT, srs_id INTEGER)');
        $pdo->exec('CREATE TABLE sig_test (fid INTEGER PRIMARY KEY AUTOINCREMENT, geom BLOB,'
            .' CdENP TEXT, NomENP TEXT, TypeENP TEXT, ObjectifProtectionENP TEXT,'
            .' SurfOffENP REAL, LienFicheENP TEXT, PresDocGestENP TEXT, GestENP TEXT,'
            .' DateCreaENP TEXT, DateMajTechENP TEXT)');
        $pdo->exec("INSERT INTO gpkg_contents VALUES ('sig_test', 'features')");
        $pdo->exec("INSERT INTO gpkg_geometry_columns VALUES ('sig_test', 'geom', 4326)");

        $stmt = $pdo->prepare('INSERT INTO sig_test (geom, CdENP, NomENP, TypeENP,'
            .' ObjectifProtectionENP, SurfOffENP, LienFicheENP, PresDocGestENP, GestENP,'
            .' DateCreaENP, DateMajTechENP) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($lignes as $ligne) {
            $stmt->execute([
                $this->blobPolygone(),
                $ligne['cd'],
                $ligne['nom'],
                $ligne['type'],
                $ligne['objectif'] ?? 'Nature',
                $ligne['surf'] ?? null,
                $ligne['lien'] ?? '',
                $ligne['doc'] ?? 'false',
                $ligne['gest'] ?? '',
                $ligne['crea'] ?? '',
                $ligne['maj'] ?? '',
            ]);
        }
    }

    /** Blob GeoPackage (en-tête GP sans enveloppe) + WKB polygone unitaire. */
    private function blobPolygone(): string
    {
        $wkb = chr(1).pack('V', 3) // little-endian, polygon
            .pack('V', 1).pack('V', 4) // 1 anneau, 4 sommets
            .pack('e', 0.0).pack('e', 0.0)
            .pack('e', 1.0).pack('e', 0.0)
            .pack('e', 1.0).pack('e', 1.0)
            .pack('e', 0.0).pack('e', 0.0);

        return 'GP'.chr(0).chr(1).pack('V', 4326).$wkb;
    }
}
