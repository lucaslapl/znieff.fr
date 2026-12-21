<?php

namespace Tests\Feature;

use App\Models\ReferentielImport;
use App\Services\InpnImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Import du référentiel de sensibilité SINP v18 (SENSIBILITE_18/) en mode
 * « attributs seuls » (SQLite) : fixtures tests/fixtures/inpn-sensibilite.
 * Le référentiel national réel (~24 k lignes) est importé en local Docker.
 */
class ImportSensibiliteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'portail.inpn.sensibilite_dossier' => base_path('tests/fixtures/inpn-sensibilite'),
        ]);
    }

    public function test_importe_les_niveaux_par_taxon_et_departement(): void
    {
        $retour = app(InpnImportService::class)->importSensibilite();

        $this->assertSame(4, $retour['lignes']);
        $this->assertSame(4, $retour['taxons']);
        $this->assertSame(2, $retour['mtd']);

        $this->assertDatabaseCount('sensibilite_especes', 4);
        $this->assertDatabaseCount('sensibilite_mtd', 2);

        // Sensibilité départementale (84) avec durée de 20 ans.
        $ligne = DB::table('sensibilite_especes')->where('cd_ref', 53631)->first();
        $this->assertNotNull($ligne);
        $this->assertSame(2, (int) $ligne->cd_sensibilite);
        $this->assertSame(20, (int) $ligne->duree);
        $this->assertSame('84', $ligne->cd_dept);
        $this->assertSame(9, (int) $ligne->cd_sens_mtd);

        // Pré-liste nationale : CD_DEPT vide → null, durée permanente.
        $nationale = DB::table('sensibilite_especes')->where('cd_ref', 3161)->first();
        $this->assertNotNull($nationale);
        $this->assertNull($nationale->cd_dept);
        $this->assertNull($nationale->duree);
    }

    public function test_convertit_le_cp1252_des_methodes_en_utf8(): void
    {
        app(InpnImportService::class)->importSensibilite();

        $mtd = DB::table('sensibilite_mtd')->where('id', 9)->first();
        $this->assertNotNull($mtd);
        $this->assertSame('84', $mtd->cd_reg);
        $this->assertSame('Référentiel régional de données sensibles (exemple)', $mtd->libelle_liste);
        $this->assertSame('https://inpn.mnhn.fr/docs-web/docs/download/189968', $mtd->ressource);
    }

    public function test_journalise_le_referentiel_importe(): void
    {
        app(InpnImportService::class)->importSensibilite();

        $journal = ReferentielImport::where('source', 'sensibilite')->first();
        $this->assertNotNull($journal);
        $this->assertSame(4, (int) $journal->nb_entites);
        $this->assertStringContainsString('v18', (string) $journal->version_source);
    }

    public function test_import_idempotent(): void
    {
        $service = app(InpnImportService::class);
        $service->importSensibilite();
        $retour = $service->importSensibilite();

        $this->assertSame(4, $retour['lignes']);
        $this->assertDatabaseCount('sensibilite_especes', 4);
        $this->assertDatabaseCount('sensibilite_mtd', 2);
    }

    /**
     * M19 : plusieurs millésimes coexistent dans le dossier — c'est le
     * plus récent qui est importé. glob() trie alphanumériquement par
     * ordre croissant (son premier candidat serait la v17, la plus
     * ancienne), et un millésime en dur (_18) masquerait la v19 pourtant
     * présente. Marqueurs : v17 = 1 ligne (666001), v18 = fixture
     * (4 lignes), v19 = 2 lignes (777001/777002).
     */
    public function test_selectionne_le_millesime_le_plus_recent(): void
    {
        $dir = storage_path('framework/testing/sensibilite-multi-versions');
        if (is_dir($dir)) {
            foreach (glob($dir.'/*') ?: [] as $f) {
                unlink($f);
            }
        } else {
            mkdir($dir, 0777, true);
        }
        $fixtures = base_path('tests/fixtures/inpn-sensibilite');
        copy($fixtures.'/RefSensibiliteMtd.csv', $dir.'/RefSensibiliteMtd.csv');
        copy($fixtures.'/RefSensibilite_18.csv', $dir.'/RefSensibilite_18.csv');
        $entete = '"NOM_CITE","CD_NOM","CD_REF","CD_SENSIBILITE","DUREE","CD_DEPT","STATUT_BIOLOGIQUE","COMPORTEMENT","AUTRE","CD_SENS_MTD"';
        file_put_contents($dir.'/RefSensibilite_17.csv', $entete."\n\"Taxon marqueur v17\",666001,666001,1,5,\"84\",,,,\n");
        file_put_contents($dir.'/RefSensibilite_19.csv', $entete."\n\"Taxon marqueur v19\",777001,777001,2,10,\"27\",,,,\n\"Taxon marqueur v19 bis\",777002,777002,3,,,,,,\n");

        config(['portail.inpn.sensibilite_dossier' => $dir]);

        $retour = app(InpnImportService::class)->importSensibilite();

        // La v19 (2 lignes marqueurs) prime sur la v18 (4 lignes) et la v17 (1 ligne).
        $this->assertSame(2, $retour['lignes']);
        $this->assertSame(2, $retour['taxons']);
        $this->assertSame(2, $retour['mtd']);
        $this->assertDatabaseCount('sensibilite_especes', 2);
        $this->assertDatabaseHas('sensibilite_especes', ['cd_ref' => 777001]);
        $this->assertDatabaseHas('sensibilite_especes', ['cd_ref' => 777002]);
        $this->assertDatabaseMissing('sensibilite_especes', ['cd_ref' => 53631]); // contenu v18 non importé
        $this->assertDatabaseMissing('sensibilite_especes', ['cd_ref' => 666001]); // contenu v17 non importé

        $journal = ReferentielImport::where('source', 'sensibilite')->first();
        $this->assertNotNull($journal);
        $this->assertStringEndsWith('— v19', (string) $journal->version_source);
    }
}
