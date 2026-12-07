<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\SemeFiches;
use Tests\TestCase;

/**
 * Carte interactive (itération c) : /carte avec sélecteur de département,
 * cadrage /carte/znieff/{id} (dept résolu par la commune la plus touchée
 * du croisement) et /carte/commune/{slug}.
 */
class CarteTest extends TestCase
{
    use RefreshDatabase;
    use SemeFiches;

    protected function setUp(): void
    {
        parent::setUp();
        $this->semeFiches();
    }

    public function test_carte_sans_territoire_affiche_la_carte_vide(): void
    {
        $reponse = $this->get('/carte');

        $reponse->assertOk();
        $reponse->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Cartes/Index')
            ->where('dept', null)
            ->where('region', null)
            ->where('focus', null)
            ->where('meta.canonical', route('carte.index'))
            // Carte visible par défaut : aucun département chargé.
            ->has('deptsActifs', 0)
            // Seuls les départements présents en base sont proposés
            // (l'import --dept est destructif) : ici, l'Eure seul.
            ->where('departements.27', 'Eure')
            ->missing('departements.2A')
            // Région déduite du reg_code des communes : Normandie (28).
            ->where('regions.28.nom', 'Normandie')
            ->where('regions.28.depts.0', '27')
        );
    }

    public function test_carte_avec_region_charge_ses_departements(): void
    {
        $this->get('/carte?territoire=region-28')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('dept', null)
                ->where('region', '28')
                ->where('deptsActifs.0', '27')
                ->has('deptsActifs', 1)
                ->where('meta.canonical', route('carte.index', ['region' => '28']))
            );

        // ?region= reste accepté (liens existants).
        $this->get('/carte?region=28')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('region', '28'));
    }

    public function test_carte_avec_territoire_departement(): void
    {
        $this->get('/carte?territoire=dept-27')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('dept', '27')
                ->where('region', null)
                ->where('deptsActifs.0', '27')
            );
    }

    public function test_territoire_inconnu_renvoie_404(): void
    {
        $this->get('/carte?territoire=region-99')->assertStatus(404);
        $this->get('/carte?territoire=dept-99')->assertStatus(404);
        $this->get('/carte?territoire=bogus')->assertStatus(404);
        $this->get('/carte?dept=27&region=28')->assertStatus(404);
    }

    public function test_carte_avec_departement(): void
    {
        $this->get('/carte?dept=27')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('dept', '27')
                ->where('deptNom', 'Eure')
                ->where('meta.canonical', route('carte.index', ['dept' => '27']))
            );

        // Codes INSEE paddés : la casse ne compte que pour 2A/2B.
        // (Ajout d'une commune corse : la carte ne propose que des
        // départements présents en base.)
        DB::table('communes')->insert([
            'insee' => '2A037',
            'slug' => 'grosseto-prugna',
            'nom' => 'Grosseto-Prugna',
            'dept' => '2A',
            'dept_nom' => 'Corse-du-Sud',
        ]);
        $this->get('/carte?dept=2a')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('dept', '2A'));
    }

    public function test_departement_inconnu_renvoie_404(): void
    {
        $this->get('/carte?dept=99')->assertStatus(404);
    }

    public function test_cadrage_sur_une_znieff(): void
    {
        $reponse = $this->get('/carte/znieff/230009093');

        $reponse->assertOk();
        $reponse->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Cartes/Index')
            // commune la plus touchée = Acquigny (dept 27)
            ->where('dept', '27')
            ->where('deptNom', 'Eure')
            ->where('focus.famille', 'z2')
            ->where('focus.cle', '230009093')
            ->where('meta.canonical', route('carte.znieff', '230009093'))
        );
    }

    public function test_cadrage_sur_une_znieff_de_type_un(): void
    {
        $this->get('/carte/znieff/230030467')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('focus.famille', 'z1')
                ->where('focus.cle', '230030467')
            );
    }

    public function test_cadrage_sur_une_commune(): void
    {
        $reponse = $this->get('/carte/commune/louviers');

        $reponse->assertOk();
        $reponse->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Cartes/Index')
            ->where('dept', '27')
            ->where('focus.famille', 'commune')
            ->where('focus.cle', 'louviers')
            ->where('meta.canonical', route('carte.commune', 'louviers'))
        );
    }

    public function test_cadrages_inconnus_renvoient_404(): void
    {
        $this->get('/carte/znieff/999999999')->assertStatus(404);
        $this->get('/carte/commune/nexistepas')->assertStatus(404);
    }

    public function test_numero_regional_de_la_carte_redirige_en_301(): void
    {
        $this->get('/carte/znieff/8526')
            ->assertRedirect(route('carte.znieff', '230009093'))
            ->assertStatus(301);
    }
}
