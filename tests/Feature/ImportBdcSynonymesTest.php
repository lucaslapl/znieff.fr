<?php

namespace Tests\Feature;

use App\Models\ReferentielImport;
use App\Services\InpnImportService;
use App\Support\Especes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SemeFiches;
use Tests\TestCase;

/** FIXES 6 : acceptés manquants et priorité absolue de la ligne canonique TAXREF. */
class ImportBdcSynonymesTest extends TestCase
{
    use RefreshDatabase;
    use SemeFiches;

    /** @var array<int, string> */
    private array $dossiersTemporaires = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->semeFiches();

        config([
            'portail.inpn.bdc_dossier' => base_path('tests/fixtures/inpn-bdc'),
            'portail.inpn.taxref_dossier' => base_path('tests/fixtures/inpn-taxref'),
        ]);
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->dossiersTemporaires) as $dossier) {
            $this->supprimerDossier($dossier);
        }

        parent::tearDown();
    }

    public function test_accepte_absent_avec_canonique_avant_synonyme(): void
    {
        $this->verifierAccepteAbsentImporte(false);
    }

    public function test_accepte_absent_avec_synonyme_avant_canonique(): void
    {
        $this->verifierAccepteAbsentImporte(true);
    }

    public function test_la_ligne_canonique_prime_meme_si_le_synonyme_arrive_en_premier(): void
    {
        $this->ajouterCitation(432100, 'Utricularia neglecta');
        $this->configurerSynonymeExistantEnPremier();

        $retour = app(InpnImportService::class)->importBdc();

        $this->assertSame(5, $retour['taxons']);
        $this->assertSame(1, $retour['synonymes']);
        $this->assertSame(2, $retour['lignes_resolues']);
        $this->assertSame(
            'https://inpn.mnhn.fr/espece/cd_nom/3161',
            DB::table('taxons_ref')->where('cd_ref', 3161)->value('url_inpn'),
            'l’URL du synonyme 432100 ne doit jamais fuiter dans la fiche du 3161',
        );
        $this->assertDatabaseMissing('taxons_ref', ['cd_ref' => 432100]);
    }

    private function verifierAccepteAbsentImporte(bool $synonymeDabord): void
    {
        $this->ajouterCitation(128307, 'Utricularia neglecta');
        $this->configurerAccepteAbsent($synonymeDabord);

        $service = app(InpnImportService::class);
        $retour = $service->importBdc();

        $this->assertSame(7, $retour['statuts']);
        $this->assertSame(6, $retour['taxons']);
        $this->assertSame(1, $retour['synonymes']);
        $this->assertSame(2, $retour['lignes_resolues']);

        $taxon = DB::table('taxons_ref')->where('cd_ref', 128316)->first();
        $this->assertNotNull($taxon);
        $this->assertSame('Utricularia australis', $taxon->nom_valide);
        $this->assertSame('Angiospermes', $taxon->groupe2_inpn);
        $this->assertSame('https://inpn.mnhn.fr/espece/cd_nom/128316', $taxon->url_inpn);
        $this->assertDatabaseMissing('taxons_ref', ['cd_ref' => 128307]);
        $this->assertSame(0, DB::table('znieff_especes')->where('cd_ref', 128307)->count());
        $this->assertSame(0, DB::table('natura_especes')->where('cd_ref', 128307)->count());
        $this->assertSame(1, DB::table('znieff_especes')->where('cd_ref', 128316)->count());
        $this->assertSame(1, DB::table('natura_especes')->where('cd_ref', 128316)->count());
        $this->assertTrue(Especes::especeVisible(128316));
        $this->assertFalse(Especes::especeVisible(128307));
        $this->assertSame(6, (int) ReferentielImport::where('source', 'taxref')->value('nb_entites'));
        $this->assertSame(7, (int) ReferentielImport::where('source', 'bdc')->value('nb_entites'));

        // Seconde exécution : les citations sont déjà réorientées, sans doublon.
        $second = $service->importBdc();
        $this->assertSame(7, $second['statuts']);
        $this->assertSame(6, $second['taxons']);
        $this->assertSame(0, $second['synonymes']);
        $this->assertSame(0, $second['lignes_resolues']);
        $this->assertDatabaseCount('taxons_ref', 6);
        $this->assertDatabaseCount('espece_statuts', 7);
    }

    private function ajouterCitation(int $cdRef, string $nom): void
    {
        DB::table('znieff_especes')->insert([
            'zonage_id' => '230009093',
            'cd_ref' => $cdRef,
            'nom_cite' => $nom,
            'groupe_taxo' => 'Angiospermes',
            'determinante' => true,
            'confidentielle' => false,
        ]);
        DB::table('natura_especes')->insert([
            'site_code' => 'FR2300128',
            'code_n2000' => 'X100',
            'cd_ref' => $cdRef,
            'nom_scientifique' => $nom,
            'nom_vernaculaire' => null,
            'taxgroup' => 'Angiospermes',
            'annexe_ii' => false,
            'annexe_1' => false,
            'prioritaire' => false,
            'presences' => null,
        ]);
    }

    private function configurerAccepteAbsent(bool $synonymeDabord): void
    {
        [, $taxref, $bdc] = $this->creerDossiersTemporaires();
        $lignes = file(base_path('tests/fixtures/inpn-taxref/TAXREFv18.txt'), FILE_IGNORE_NEW_LINES);
        $canonique = $this->attributsAccepte(str_replace('3161', '128316', $lignes[1]));
        $synonyme = $this->attributsAccepte(str_replace(['432100', '3161'], ['128307', '128316'], $lignes[6]));
        $synonyme = str_replace(
            'https://inpn.mnhn.fr/espece/cd_nom/128316',
            'https://inpn.mnhn.fr/espece/cd_nom/128307',
            $synonyme,
        );

        $initiales = array_slice($lignes, 1, 5);
        $contenu = $synonymeDabord
            ? [$lignes[0], $synonyme, ...$initiales, $canonique]
            : [$lignes[0], ...$initiales, $canonique, $synonyme];
        file_put_contents($taxref.'/TAXREFv18.txt', implode("\n", $contenu)."\n");

        // Ajoute un statut PN pour le nouvel accepté au fichier BDC cp1252.
        $contenuBdc = (string) file_get_contents(base_path('tests/fixtures/inpn-bdc/bdc_18_01.csv'));
        $lignePn = explode("\n", $contenuBdc)[1];
        $contenuBdc = rtrim($contenuBdc)."\n".str_replace('3161', '128316', $lignePn)."\n";
        file_put_contents($bdc.'/bdc_18_01.csv', $contenuBdc);

        config([
            'portail.inpn.taxref_dossier' => $taxref,
            'portail.inpn.bdc_dossier' => $bdc,
        ]);
    }

    private function configurerSynonymeExistantEnPremier(): void
    {
        [, $taxref] = $this->creerDossiersTemporaires();
        $lignes = file(base_path('tests/fixtures/inpn-taxref/TAXREFv18.txt'), FILE_IGNORE_NEW_LINES);
        $synonyme = str_replace(
            'https://inpn.mnhn.fr/espece/cd_nom/3161',
            'https://inpn.mnhn.fr/espece/cd_nom/432100',
            $lignes[6],
        );
        $contenu = [$lignes[0], $synonyme, ...array_slice($lignes, 1, 5)];
        file_put_contents($taxref.'/TAXREFv18.txt', implode("\n", $contenu)."\n");

        config(['portail.inpn.taxref_dossier' => $taxref]);
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function creerDossiersTemporaires(): array
    {
        $racine = storage_path('framework/testing/bdc-synonymes-'.uniqid());
        $taxref = $racine.'/taxref';
        $bdc = $racine.'/bdc';
        mkdir($taxref, 0777, true);
        mkdir($bdc, 0777, true);
        $this->dossiersTemporaires[] = $racine;

        return [$racine, $taxref, $bdc];
    }

    private function attributsAccepte(string $ligne): string
    {
        return str_replace(
            ['Pluvialis apricaria', 'Chordés', 'Oiseaux', 'Animalia'],
            ['Utricularia australis', 'Plantae', 'Angiospermes', 'Plantae'],
            $ligne,
        );
    }

    private function supprimerDossier(string $dossier): void
    {
        if (! is_dir($dossier)) {
            return;
        }
        foreach (scandir($dossier) ?: [] as $entree) {
            if ($entree === '.' || $entree === '..') {
                continue;
            }
            $chemin = $dossier.'/'.$entree;
            if (is_dir($chemin)) {
                $this->supprimerDossier($chemin);
            } else {
                unlink($chemin);
            }
        }
        rmdir($dossier);
    }
}
