<?php

namespace Tests\Feature;

use App\Services\InpnImportService;
use App\Support\Especes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\SemeFiches;
use Tests\TestCase;

/**
 * Filtre absolu « espèces sensibles jamais affichées ni comptées » : au-delà
 * du flag `confidentielle` de REF_ESPECE, le référentiel de sensibilité SINP
 * v18 (sensibilite_especes, taxon × département + pré-liste nationale) est
 * appliqué CÔTÉ REQUÊTE dans App\Support\Especes — listes et compteurs.
 *
 * Graine SemeFiches (Louviers/Acquigny, dept 27) : sur la ZNIEFF 230009093,
 * déterminantes non confidentielles 3161 (Pluvialis apricaria, Oiseaux) et
 * 1308 (Miniopterus schreibersii, Mammifères) ; sur la 230030467, 60400
 * (Triturus cristatus, Amphibiens) ; 999001 est déjà `confidentielle`.
 */
class SensibiliteFiltreTest extends TestCase
{
    use RefreshDatabase;
    use SemeFiches;

    protected function setUp(): void
    {
        parent::setUp();
        $this->semeFiches();

        DB::table('sensibilite_mtd')->insert([
            ['id' => 5, 'cd_reg' => '28', 'libelle_liste' => 'Liste régionale test', 'ref_biblio' => null, 'url' => null, 'ressource' => null],
            ['id' => 9, 'cd_reg' => '84', 'libelle_liste' => 'Pré-liste nationale test', 'ref_biblio' => null, 'url' => null, 'ressource' => null],
        ]);

        DB::table('sensibilite_especes')->insert([
            // Sensible dans le 27 → masquée sur les zones du 27.
            ['cd_nom' => 1308, 'cd_ref' => 1308, 'cd_sensibilite' => 2, 'duree' => 20, 'cd_dept' => '27', 'cd_sens_mtd' => 9],
            // Sensible dans le 28 uniquement → VISIBLE en 27.
            ['cd_nom' => 3161, 'cd_ref' => 3161, 'cd_sensibilite' => 1, 'duree' => null, 'cd_dept' => '28', 'cd_sens_mtd' => 9],
            // Pré-liste nationale (cd_dept null) → masquée partout.
            ['cd_nom' => 60400, 'cd_ref' => 60400, 'cd_sensibilite' => 3, 'duree' => null, 'cd_dept' => null, 'cd_sens_mtd' => 5],
        ]);
    }

    public function test_liste_zonage_masque_les_taxons_sensibles_du_departement(): void
    {
        $page = Especes::especesZonagePagine('230009093', 1, 25);

        // Seul Pluvialis apricaria (3161, sensible seulement en 28) reste :
        // Miniopterus (1308, sensible en 27) et Rhinolophus (flag) sont exclus.
        $this->assertSame(1, $page['total']);
        $this->assertSame([3161], array_column($page['items'], 'cd_ref'));
    }

    public function test_groupes_zonage_ne_comptent_pas_les_taxons_sensibles(): void
    {
        $groupes = Especes::groupesZonage('230009093');

        $this->assertSame([['groupe' => 'Oiseaux', 'n' => 1]], $groupes);
    }

    public function test_pre_liste_nationale_masque_partout(): void
    {
        $page = Especes::especesZonagePagine('230030467', 1, 25);

        // Triturus cristatus (60400) est en pré-liste nationale : plus rien.
        $this->assertSame(0, $page['total']);
        $this->assertSame([], $page['items']);
    }

    public function test_compteurs_commune_excluent_les_taxons_sensibles(): void
    {
        $compteurs = Especes::compteursCommune('27375');

        $this->assertSame(['230009093' => 1], $compteurs['znieff']);
    }

    public function test_fiche_znieff_n_affiche_aucune_espece_sensible(): void
    {
        $reponse = $this->get('/znieff/230009093');

        $reponse->assertOk();
        $reponse->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Zonages/Show')
            ->where('nbEspeces', 1)
            ->has('especes', 1)
            ->where('especes.0.nom', 'Pluvialis apricaria (Linnaeus, 1758)')
            ->where('especes', fn ($e) => ! str_contains((string) json_encode($e), 'Miniopterus'))
            ->where('especes', fn ($e) => ! str_contains((string) json_encode($e), 'Rhinolophus'))
            ->where('groupes', fn ($g) => ! str_contains((string) json_encode($g), 'Mammifères'))
        );
    }

    public function test_recherche_sensibles_nom_public_jamais_de_presence(): void
    {
        // taxons_ref peuplé (périmètre BDC) comme dans les tests de recherche
        config([
            'portail.inpn.bdc_dossier' => base_path('tests/fixtures/inpn-bdc'),
            'portail.inpn.taxref_dossier' => base_path('tests/fixtures/inpn-taxref'),
        ]);
        app(InpnImportService::class)->importBdc();

        // Un taxon sensible SINP (60400, pré-liste nationale) est retrouvé
        // par son nom — mais UNIQUEMENT le nom + lien INPN : aucune clé de
        // présence (nbZonages/nbSites), aucun zonage, aucune commune.
        $rows = Especes::rechercheEspecesSensibles('trit', 10);
        $this->assertCount(1, $rows);
        $this->assertSame(60400, $rows[0]['cd_ref']);
        $this->assertSame('Triturus cristatus', $rows[0]['nom']);
        $this->assertSame('https://inpn.mnhn.fr/espece/cd_nom/60400', $rows[0]['url_inpn']);
        $this->assertArrayNotHasKey('nbZonages', $rows[0]);
        $this->assertArrayNotHasKey('nbSites', $rows[0]);

        // par cd_ref numérique aussi
        $this->assertCount(1, Especes::rechercheEspecesSensibles('60400', 10));

        // 999001 (flag `confidentielle`) : JAMAIS, même pas son nom.
        $this->assertSame([], Especes::rechercheEspecesSensibles('rhinolophus', 10));
        $this->assertSame([], Especes::rechercheEspecesSensibles('999001', 10));

        // terme vide : rien
        $this->assertSame([], Especes::rechercheEspecesSensibles('', 10));
    }

    public function test_fiche_natura_masque_les_taxons_sensibles_du_departement(): void
    {
        // Le site FR2300128 touche Louviers (dept 27) : Miniopterus (1308,
        // sensible en 27) est masqué, Pluvialis (3161, sensible seulement
        // en 28) reste visible — même règle départementale que les ZNIEFF.
        $page = Especes::especesNaturaPagine('FR2300128', 1, 25);

        $this->assertSame(1, $page['total']);
        $this->assertSame(['A136'], array_column($page['items'], 'code_n2000'));

        // Compteur communal : même filtre appliqué au comptage.
        $compteurs = Especes::compteursCommune('27375');
        $this->assertSame(['FR2300128' => 1], $compteurs['natura_especes']);
    }

    public function test_fiche_natura_masque_aussi_les_taxons_confidentiels(): void
    {
        // 999001 est flaggué `confidentielle` sur une ZNIEFF (graine) et n'a
        // AUCUNE ligne de sensibilité ici : son exclusion ne peut venir que
        // du filtre confidentiel — même cité par le FSD Natura, son nom ne
        // sort jamais.
        DB::table('natura_especes')->insert([
            'site_code' => 'FR2300128', 'code_n2000' => '1321', 'cd_ref' => 999001,
            'nom_scientifique' => 'Rhinolophus ferrumequinum', 'nom_vernaculaire' => null,
            'taxgroup' => 'Mammifères', 'annexe_ii' => true, 'annexe_1' => false,
            'prioritaire' => false, 'presences' => null,
        ]);

        $page = Especes::especesNaturaPagine('FR2300128', 1, 25);

        // 1308 masqué par la sensibilité 27, 999001 par le flag confidentiel :
        // seul Pluvialis (3161) reste.
        $this->assertSame(1, $page['total']);
        $this->assertSame(['A136'], array_column($page['items'], 'code_n2000'));
        $this->assertStringNotContainsString('Rhinolophus', (string) json_encode($page['items']));
    }

    public function test_zone_sans_commune_applique_le_filtre_conservateur(): void
    {
        // Zone sans rattachement REF_COM (cas des ZNIEFF marines) :
        // deptsZonage retourne null → toute sensibilité enregistrée masque
        // le taxon, y compris départementale (et bloque la fiche PDF).
        DB::table('zonages')->insert([
            'id' => '230099999', 'famille' => 'z2', 'nom' => 'Zone marine test',
            'num_regional' => null, 'id_parent' => null, 'superficie_ha' => 100.0,
            'superficie_ref_ha' => null, 'date_crea' => null, 'date_modif_geo' => null,
            'territoire' => 'metrop', 'volet' => 'MER', 'url_inpn' => null,
        ]);
        DB::table('znieff_especes')->insert([
            'zonage_id' => '230099999', 'cd_ref' => 3161, 'nom_cite' => 'Pluvialis apricaria',
            'groupe_taxo' => 'Oiseaux', 'determinante' => true, 'confidentielle' => false,
        ]);

        // 3161 n'est sensible qu'en 28 : sur une zone SANS département
        // résolu, le filtre conservateur la masque quand même.
        $page = Especes::especesZonagePagine('230099999', 1, 25);
        $this->assertSame(0, $page['total']);
        $this->assertTrue(Especes::zoneSensible('230099999'));
    }
}
