<?php

namespace Tests\Feature;

use App\Services\GeojsonExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * GeojsonExportService hors pipeline spatial (SQLite, sans PostGIS) :
 * purge des fichiers objet obsolètes (M13), exclusion des sites INPG
 * confidentiels de la diffusion statique (M15) et échec bruyant de
 * l'export quand une écriture est impossible (M13). Les requêtes
 * spatiales (ST_*) elles-mêmes ne tournent qu'en local Docker.
 */
class GeojsonExportTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = storage_path('framework/testing/geojson-test');
        if (is_dir($this->dir)) {
            $this->viderDossier($this->dir);
        } else {
            mkdir($this->dir, 0777, true);
        }
        config(['portail.geojson.dir' => $this->dir]);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->dir)) {
            $this->viderDossier($this->dir);
        }
        parent::tearDown();
    }

    public function test_purge_les_fichiers_orphelins_par_famille(): void
    {
        DB::table('zonages')->insert([
            ['id' => '230000001', 'famille' => 'z1', 'nom' => 'Zone Z1 A', 'territoire' => 'metrop'],
            ['id' => '230000002', 'famille' => 'z1', 'nom' => 'Zone Z1 B', 'territoire' => 'metrop'],
            ['id' => '230000003', 'famille' => 'z2', 'nom' => 'Zone Z2', 'territoire' => 'metrop'],
        ]);
        $valideA = $this->fichier('zonages/z1/230000001.geojson');
        $valideB = $this->fichier('zonages/z1/230000002.geojson');
        $orphelinZ1 = $this->fichier('zonages/z1/999999999.geojson');
        $valideZ2 = $this->fichier('zonages/z2/230000003.geojson');
        $orphelinZ2 = $this->fichier('zonages/z2/888888888.geojson');

        $service = app(GeojsonExportService::class);

        // La purge z1 ne touche pas le dossier z2.
        $this->assertSame(1, $service->purgerObjets('z1'));
        $this->assertFileDoesNotExist($orphelinZ1);
        $this->assertFileExists($valideA);
        $this->assertFileExists($valideB);
        $this->assertFileExists($orphelinZ2);
        $this->assertFileExists($valideZ2);

        $this->assertSame(1, $service->purgerObjets('z2'));
        $this->assertFileDoesNotExist($orphelinZ2);
        $this->assertFileExists($valideZ2);

        // Dossier absent : no-op, jamais d'erreur.
        $this->assertSame(0, $service->purgerObjets('ap'));
    }

    /**
     * M15 : un site INPG confidentiel (niv_diffusion = 1) ne doit jamais
     * garder son GeoJSON servi statiquement — sa fiche renvoie 404 côté
     * requête. La purge ne conserve que les identifiants métier des sites
     * publics (niv_diffusion = 2).
     */
    public function test_purge_inpg_exclut_les_sites_confidentiels(): void
    {
        DB::table('inpg_sites')->insert([
            ['id' => '1', 'identifiant_metier' => 'NAQ0004', 'nom' => 'Site public', 'niv_diffusion' => 2, 'territoire' => 'metrop'],
            ['id' => '2', 'identifiant_metier' => 'CONF001', 'nom' => 'Site confidentiel', 'niv_diffusion' => 1, 'territoire' => 'metrop'],
        ]);
        $public = $this->fichier('inpg/NAQ0004.geojson');
        $confidentiel = $this->fichier('inpg/CONF001.geojson');
        $orphelin = $this->fichier('inpg/ORPHAN1.geojson');

        $this->assertSame(2, app(GeojsonExportService::class)->purgerObjets('inpg'));
        $this->assertFileExists($public);
        $this->assertFileDoesNotExist($confidentiel);
        $this->assertFileDoesNotExist($orphelin);
    }

    public function test_purge_les_contours_des_communes_absentes(): void
    {
        DB::table('communes')->insert([
            ['insee' => '27375', 'slug' => 'louviers', 'nom' => 'Louviers', 'dept' => '27'],
        ]);
        $valide = $this->fichier('communes/27375.geojson');
        $orphelin = $this->fichier('communes/99999.geojson');

        $this->assertSame(1, app(GeojsonExportService::class)->purgerContoursCommunes());
        $this->assertFileExists($valide);
        $this->assertFileDoesNotExist($orphelin);
    }

    public function test_purge_des_contours_ciblee_ne_touche_pas_les_autres_departements(): void
    {
        $supprime = $this->fichier('communes/27999.geojson');
        $horsDept = $this->fichier('communes/97199.geojson');
        $conserve = $this->fichier('communes/27375.geojson');
        $service = app(GeojsonExportService::class);

        $this->assertSame(1, $service->purgerContoursCommunes(['27999']));
        $this->assertFileDoesNotExist($supprime);
        $this->assertFileExists($horsDept);
        $this->assertFileExists($conserve);
        $this->assertSame(0, $service->purgerContoursCommunes(['27999']));
    }

    /**
     * M13 : un répertoire GeoJSON impossible à créer (le chemin bute sur
     * un fichier) fait échouer l'export — jamais de succès silencieux.
     */
    public function test_un_repertoire_impossible_fait_echouer_l_export(): void
    {
        $bloquant = $this->dir.'/fichier-bloquant';
        file_put_contents($bloquant, 'je suis un fichier, pas un dossier');
        config(['portail.geojson.dir' => $bloquant.'/geo']);

        $this->expectException(\RuntimeException::class);
        app(GeojsonExportService::class)->manifest();
    }

    /**
     * M13 : une cible d'écriture invalide (un répertoire porte le nom du
     * fichier à écrire) fait échouer l'export — file_put_contents échoue
     * et l'exception remonte jusqu'à la commande d'import.
     */
    public function test_une_cible_d_ecriture_invalide_fait_echouer_l_export(): void
    {
        mkdir($this->dir.'/manifest.json'); // un DOSSIER nommé manifest.json

        $this->expectException(\RuntimeException::class);
        app(GeojsonExportService::class)->manifest();
    }

    private function fichier(string $relatif): string
    {
        $chemin = $this->dir.'/'.$relatif;
        if (! is_dir(dirname($chemin))) {
            mkdir(dirname($chemin), 0777, true);
        }
        file_put_contents($chemin, '{"type":"FeatureCollection","features":[]}');

        return $chemin;
    }

    private function viderDossier(string $dir): void
    {
        foreach (glob($dir.'/*', GLOB_NOSORT) ?: [] as $f) {
            if (is_dir($f)) {
                $this->viderDossier($f);
                rmdir($f);
            } else {
                unlink($f);
            }
        }
    }
}
