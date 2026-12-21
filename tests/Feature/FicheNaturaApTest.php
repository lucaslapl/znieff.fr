<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\SemeFiches;
use Tests\TestCase;

/**
 * Fiches Natura 2000 et aires protégées (itération b), même gabarit que
 * les ZNIEFF : chapeau factuel, table de croisement, renvoi INPN pour
 * les données naturalistes (jamais rediffusées).
 */
class FicheNaturaApTest extends TestCase
{
    use RefreshDatabase;
    use SemeFiches;

    protected function setUp(): void
    {
        parent::setUp();
        $this->semeFiches();
    }

    public function test_fiche_natura_2000(): void
    {
        $reponse = $this->get('/natura/FR2300128');

        $reponse->assertOk();
        $reponse->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Natura/Show')
            // M1 : la prop métier est « siteNatura » — « site » reste la
            // prop PARTAGÉE (name + referentiels du footer), qui doit
            // être présente sur cette page comme partout ailleurs.
            ->where('siteNatura.code', 'FR2300128')
            ->where('siteNatura.type', 'SIC')
            ->where('siteNatura.superficie_ha', '728,5 ha')
            ->where('siteNatura.date_designation', '24 mars 1998')
            ->where('siteNatura.url_inpn', 'https://inpn.mnhn.fr/site/natura2000/FR2300128')
            ->has('site.referentiels')
            ->where('site.name', config('app.name'))
            ->where('nbCommunes', 1)
            ->where('communes.0.slug', 'louviers')
            ->where('communes.0.part_commune', '3,8 %')
            ->where('meta.canonical', route('natura.show', 'FR2300128'))
        );

        // Code en minuscules toléré (canonique uppercase à la fiche).
        $this->get('/natura/fr2300128')->assertOk();
    }

    public function test_chapeau_natura(): void
    {
        $reponse = $this->get('/natura/FR2300128');

        $reponse->assertOk();
        $reponse->assertInertia(fn (AssertableInertia $page) => $page
            ->where('chapeau', fn (string $c) => str_contains($c, 'Site Natura 2000 (SIC) « La Vallée de l\'Eure » (FR2300128)')
                && str_contains($c, 'désigné le 24 mars 1998')
                && str_contains($c, '728,5 ha')
                && str_contains($c, '1 commune'))
        );
    }

    /**
     * Sections « Habitats d'intérêt communautaire » et « Espèces des
     * directives » de la fiche Natura 2000 : FSD INPN listé tel quel,
     * paginé côté serveur (?page_habitats= / ?page_especes=).
     */
    public function test_fiche_natura_habitats_et_especes(): void
    {
        $reponse = $this->get('/natura/FR2300128');

        $reponse->assertOk();
        $reponse->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Natura/Show')
            ->where('nbHabitats', 2)
            ->has('habitats', 2)
            // tri par code EUR : 2110 avant 9130
            ->where('habitats.0.cd_ue', '2110')
            ->where('habitats.0.nom', 'Dunes mobiles du cordon littoral à Ammophila arenaria')
            ->where('habitats.0.prioritaire', true)
            ->where('habitats.0.cd_hab', '2682')
            ->where('habitats.0.representativite', 'B')
            ->where('habitats.0.conservation', 'C')
            ->where('habitats.0.evaluation_globale', 'C')
            ->where('habitats.1.cd_ue', '9130')
            ->where('paginationHabitats.total', 2)
            ->where('nbEspeces', 2)
            ->has('especes', 2)
            // tri par nom scientifique : Miniopterus avant Pluvialis
            ->where('especes.0.nom_scientifique', 'Miniopterus schreibersii')
            ->where('especes.0.nom_vernaculaire', 'Minioptère de Schreibers')
            ->where('especes.0.annexe_ii', true)
            ->where('especes.0.annexe_1', false)
            ->where('especes.1.code_n2000', 'A136')
            ->where('especes.1.nom_scientifique', 'Pluvialis apricaria')
            ->where('especes.1.annexe_1', true) // directive Oiseaux
            ->where('especes.1.presences', 'r,w') // statuts FSD fusionnés
            ->where('paginationEspeces.total', 2)
        );
    }

    public function test_fiche_aire_protegee(): void
    {
        $reponse = $this->get('/ap/FR3800583');

        $reponse->assertOk();
        $reponse->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Aires/Show')
            ->where('aire.id', 'FR3800583')
            ->where('aire.type_code', 'APPB')
            ->where('aire.acte', 'Arrêté préfectoral du 12/02/1990')
            ->where('aire.gestionnaire', 'Préfecture de l\'Eure')
            ->where('aire.superficie_ha', '12,5 ha')
            ->where('aire.date_crea_sign', '12 février 1990')
            ->where('nbCommunes', 1)
            ->where('communes.0.slug', 'louviers')
            ->where('communes.0.part_zonage', '81,6 %')
            ->where('meta.canonical', route('ap.show', 'FR3800583'))
        );
    }

    public function test_chapeau_aire_protegee(): void
    {
        $reponse = $this->get('/ap/FR3800583');

        $reponse->assertOk();
        $reponse->assertInertia(fn (AssertableInertia $page) => $page
            ->where('chapeau', fn (string $c) => str_contains($c, 'Arrêté de protection de biotope')
                && str_contains($c, 'Acte de classement : Arrêté préfectoral du 12/02/1990')
                && str_contains($c, 'Gestionnaire : Préfecture de l\'Eure')
                && str_contains($c, '~5 m'))
        );
    }

    /**
     * Sections « Habitats et enjeux » de la fiche AP : habitats FSD des
     * sites Natura 2000 recoupant l'aire et zonages ZNIEFF recoupant
     * l'aire (croisements précalculés, paginés serveur).
     */
    public function test_fiche_aire_protegee_habitats_et_zonages(): void
    {
        $reponse = $this->get('/ap/FR3800583');

        $reponse->assertOk();
        $reponse->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Aires/Show')
            ->where('nbHabitats', 2)
            ->has('habitats', 2)
            // tri par code EUR : 2110 avant 9130
            ->where('habitats.0.cd_ue', '2110')
            ->where('habitats.0.nom', 'Dunes mobiles du cordon littoral à Ammophila arenaria')
            ->where('habitats.0.prioritaire', true)
            ->where('habitats.0.cd_hab', '2682') // lien vers la fiche habitat HABREF
            ->where('habitats.0.nb_sites', 1)
            ->where('habitats.1.cd_ue', '9130')
            ->where('habitats.1.prioritaire', false)
            ->where('paginationHabitats.total', 2)
            ->where('nbZonages', 1)
            ->has('zonages', 1)
            ->where('zonages.0.id', '230030467')
            ->where('zonages.0.famille', 'z1')
            ->where('zonages.0.nom', 'Les Longues Rais')
            ->where('zonages.0.surface_ha', '8,1 ha')
            ->where('zonages.0.part_ap', '64,8 %')
            ->where('paginationZonages.total', 1)
        );
    }

    public function test_inconnus_renvoient_404(): void
    {
        $this->get('/natura/FR9999999')->assertStatus(404);
        $this->get('/ap/FR9999999')->assertStatus(404);
    }
}
