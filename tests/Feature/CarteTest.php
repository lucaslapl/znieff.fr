<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\SemeFiches;
use Tests\TestCase;

/**
 * Carte interactive (itération c) : /carte avec sélecteur de département,
 * cadrage /carte/znieff/{id} (dept = celui de la commune la plus peuplée
 * de la zone, surcouches de tous ses départements) et /carte/commune/{slug}.
 * M18 : les paramètres tableau (?territoire[]=…) renvoient 404, jamais 500.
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
            // Page pilier SEO « carte ZNIEFF » : title exact (sans le
            // suffixe « · Portail ZNIEFF » du Layout), description dédiée,
            // chiffres réels et maillage territoires.
            ->where('pilier', true)
            ->where('meta.title', 'Carte des ZNIEFF en France : Natura 2000, aires protégées')
            ->where('meta.description', 'Carte interactive des ZNIEFF, sites Natura 2000 et aires protégées de France, à partir des données officielles INPN/MNHN. Cliquez un zonage pour ouvrir sa fiche.')
            // Chiffres réels de la base de test (2 ZNIEFF : 1 type I +
            // 1 type II, 1 site Natura 2000, 1 aire protégée) — le
            // référentiel d'import n'a pas enregistré de nb_entites ici,
            // d'où le repli sur les comptes en base.
            ->where('chiffres.znieff', 2)
            ->where('chiffres.znieff_type1', 1)
            ->where('chiffres.znieff_type2', 1)
            ->where('chiffres.natura', 1)
            ->where('chiffres.aires', 1)
            // Maillage : un lien par département présent en base vers sa
            // liste ZNIEFF filtrée ; la région en titre de groupe SANS lien.
            ->has('liensTerritoires', 1)
            ->where('liensTerritoires.0.code', '28')
            ->where('liensTerritoires.0.nom', 'Normandie')
            ->has('liensTerritoires.0.departements', 1)
            ->where('liensTerritoires.0.departements.0.code', '27')
            ->where('liensTerritoires.0.departements.0.nom', 'Eure')
            ->where('liensTerritoires.0.departements.0.url', route('znieff.index', ['dept' => '27']))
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

    /**
     * Les variantes de la carte (?dept=, ?region=, cadrages zonage /
     * commune) ne sont PAS la page pilier : leurs title/description et
     * leur structure restent inchangés, sans chiffres ni maillage.
     */
    public function test_les_variantes_de_la_carte_ne_sont_pas_la_page_pilier(): void
    {
        $this->get('/carte?dept=27')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('pilier', false)
                ->where('meta.title', 'Carte interactive du patrimoine naturel')
                ->missing('chiffres')
                ->missing('liensTerritoires')
            );

        $this->get('/carte?territoire=region-28')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('pilier', false)
                ->missing('chiffres')
                ->missing('liensTerritoires')
            );

        $this->get('/carte/znieff/230009093')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('pilier', false)
                ->where('meta.title', 'Carte de la ZNIEFF « Forêt de Bord et de Louviers » (230009093)')
                ->missing('chiffres')
                ->missing('liensTerritoires')
            );

        $this->get('/carte/commune/louviers')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('pilier', false)
                ->where('meta.title', 'Carte du patrimoine naturel de Louviers')
                ->missing('chiffres')
                ->missing('liensTerritoires')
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

    /**
     * M18 : un paramètre passé en tableau (?territoire[]=x) faisait un
     * « Array to string conversion » → ErrorException → 500. Désormais
     * 404, comme toute valeur de territoire invalide.
     */
    public function test_parametres_tableau_renvoient_404_pas_500(): void
    {
        $this->get('/carte?territoire[]=x')->assertStatus(404);
        $this->get('/carte?dept[]=27')->assertStatus(404);
        $this->get('/carte?region[]=28')->assertStatus(404);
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
            // Cadrage = dept de la commune la plus peuplée (Louviers,
            // 18 347 hab.) ; les deux communes sont dans l'Eure.
            ->where('dept', '27')
            ->where('deptNom', 'Eure')
            ->where('deptsActifs', ['27'])
            ->where('focus.famille', 'z2')
            ->where('focus.cle', '230009093')
            ->where('meta.canonical', route('carte.znieff', '230009093'))
        );
    }

    /**
     * M18 : ZNIEFF interdépartementale — le cadrage est déterministe
     * (dept de la commune la plus peuplée) et les surcouches des DEUX
     * départements sont chargées (avant : première commune alphabétique,
     * un seul dept chargé).
     */
    public function test_cadrage_znieff_interdepartmentale_est_deterministe(): void
    {
        DB::table('communes')->insert([
            'insee' => '76540', 'slug' => 'rouen', 'nom' => 'Rouen',
            'dept' => '76', 'dept_nom' => 'Seine-Maritime', 'reg_code' => '28', 'reg_nom' => 'Normandie',
            'population' => 116000,
        ]);
        DB::table('zonage_communes')->insert(['zonage_id' => '230009093', 'insee' => '76540']);

        $this->get('/carte/znieff/230009093')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('dept', '76')
                ->where('deptNom', 'Seine-Maritime')
                ->where('deptsActifs', ['27', '76'])
                ->where('focus.cle', '230009093')
            );
    }

    /**
     * M18 : à population égale, le plus petit code INSEE départage —
     * le cadrage ne dépend plus de l'ordre alphabétique des communes.
     */
    public function test_cadrage_znieff_departage_par_insee_si_populations_egales(): void
    {
        DB::table('communes')->insert([
            'insee' => '76540', 'slug' => 'rouen', 'nom' => 'Rouen',
            'dept' => '76', 'dept_nom' => 'Seine-Maritime', 'reg_code' => '28', 'reg_nom' => 'Normandie',
            'population' => 18347, // identique à Louviers (27375)
        ]);
        DB::table('zonage_communes')->insert(['zonage_id' => '230009093', 'insee' => '76540']);

        $this->get('/carte/znieff/230009093')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('dept', '27') // 27375 < 76540
                ->where('deptsActifs', ['27', '76'])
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
