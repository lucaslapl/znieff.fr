<?php

namespace Tests\Feature;

use App\Support\Especes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\SemeFiches;
use Tests\TestCase;

/**
 * Fiche commune (itération b) : toute commune a une fiche — avec zonages
 * (pivot précalculé) comme sans aucun zonage (affichage explicite, jamais
 * de page vide).
 */
class FicheCommuneTest extends TestCase
{
    use RefreshDatabase;
    use SemeFiches;

    protected function setUp(): void
    {
        parent::setUp();
        $this->semeFiches();
    }

    public function test_fiche_commune_avec_zonages(): void
    {
        $reponse = $this->get('/commune/louviers');

        $reponse->assertOk();
        $reponse->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Communes/Show')
            ->where('commune.insee', '27375')
            ->where('commune.nom', 'Louviers')
            ->where('commune.population', '18 347')
            ->where('commune.superficie_ha', '2 710 ha')
            ->where('commune.has_abc', true)
            ->where('nbZonages', 2)
            ->where('nbNatura', 1)
            ->where('nbAires', 1)
            // M8 : listes paginées — structure {items, pagination}
            // tri façon Observatoire des ABC : ZNIEFF I avant II, puis nom
            ->where('zonages.items.0.id', '230030467')
            ->where('zonages.items.0.badge', 'znieff1')
            // compteur d'espèces déterminantes (hors confidentielles) par zonage
            ->where('zonages.items.0.nb_especes', 1)
            ->where('zonages.items.1.id', '230009093')
            ->where('zonages.items.1.badge', 'znieff2')
            ->where('zonages.items.1.nb_especes', 2)
            ->where('zonages.pagination.total', 2)
            ->where('natura.items.0.code', 'FR2300128')
            ->where('natura.items.0.nb_especes', 2)
            ->where('natura.items.0.nb_habitats', 2)
            ->where('natura.pagination.total', 1)
            ->where('aires.items.0.id', 'FR3800583')
            ->where('aires.pagination.total', 1)
            // voisines : Acquigny à 4 200 m
            ->has('voisines.items', 1)
            ->where('voisines.items.0.slug', 'acquigny')
            ->where('voisines.items.0.distance_m', 4200)
            ->where('meta.canonical', route('commune.show', 'louviers'))
        );
    }

    public function test_fiche_commune_sans_zonage_jamais_vide(): void
    {
        $reponse = $this->get('/commune/sainte-colombe-pres-vernnon');

        $reponse->assertOk();
        $reponse->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Communes/Show')
            ->where('commune.insee', '27558')
            ->where('nbZonages', 0)
            ->where('nbNatura', 0)
            ->where('nbAires', 0)
            ->where('zonages.items', [])
            ->where('zonages.pagination.total', 0)
            ->where('natura.items', [])
            ->where('aires.items', [])
            ->where('voisines.items', [])
        );
    }

    public function test_slug_inconnu_renvoie_404(): void
    {
        $this->get('/commune/nexistepas')->assertStatus(404);
    }

    public function test_canonical_et_meta_description(): void
    {
        $reponse = $this->get('/commune/louviers');

        $reponse->assertOk();
        $reponse->assertInertia(fn (AssertableInertia $page) => $page
            ->where('meta.title', 'Patrimoine naturel à Louviers (27)')
            ->where('meta.description', 'Commune de Louviers (27) : 2 ZNIEFF, 1 site(s) Natura 2000, 1 aire(s) protégée(s) recensé(s) par l\'INPN sur le territoire communal.')
        );
    }

    /**
     * M10 : le compteur ZNIEFF d'une commune utilise la même clé de
     * dédoublonnage que la liste de la zone (cleTaxon) — deux taxons non
     * résolus (cd_ref = 0, noms cités différents) comptent pour 2, pas 1.
     */
    public function test_compteur_znieff_utilise_la_cle_taxon(): void
    {
        $avant = $this->compteurZnieff('27375', '230009093');
        $this->assertSame(2, $avant); // 3161 + 1308 (60612 non déterminante, 999001 confidentielle)

        DB::table('znieff_especes')->insert([
            ['zonage_id' => '230009093', 'cd_ref' => 0, 'nom_cite' => '<i>Taxon non résolu A</i>', 'groupe_taxo' => 'Oiseaux', 'determinante' => true, 'confidentielle' => false],
            ['zonage_id' => '230009093', 'cd_ref' => 0, 'nom_cite' => '<i>Taxon non résolu B</i>', 'groupe_taxo' => 'Oiseaux', 'determinante' => true, 'confidentielle' => false],
        ]);

        $apres = $this->compteurZnieff('27375', '230009093');
        $this->assertSame($avant + 2, $apres);
        // Et c'est bien le total de la liste de la zone.
        $this->assertSame($apres, Especes::especesZonagePagine('230009093', 1, 25)['total']);
    }

    /**
     * M10 : la sensibilité est appréciée sur les départements de la ZONE —
     * le compteur d'une zone interdépartementale est le même quelle que
     * soit la commune consultée, et égal au total de la liste de la zone
     * (avant : 2 depuis une commune du 27, 1 depuis une commune du 76).
     */
    public function test_compteur_znieff_utilise_les_departements_de_la_zone(): void
    {
        DB::table('communes')->insert([
            'insee' => '76540', 'slug' => 'rouen', 'nom' => 'Rouen',
            'dept' => '76', 'dept_nom' => 'Seine-Maritime', 'reg_code' => '28', 'reg_nom' => 'Normandie',
            'population' => 116000,
        ]);
        DB::table('zonage_communes')->insert(['zonage_id' => '230009093', 'insee' => '76540']);
        // Pluvialis apricaria (3161) sensible SINP dans le 76 uniquement.
        DB::table('sensibilite_especes')->insert(['cd_ref' => 3161, 'cd_sensibilite' => 2, 'cd_dept' => '76']);

        $depuisLouviers = Especes::compteursCommune('27375')['znieff']['230009093'] ?? 0;
        $depuisRouen = Especes::compteursCommune('76540')['znieff']['230009093'] ?? 0;

        $this->assertSame($depuisLouviers, $depuisRouen);
        $this->assertSame(1, $depuisLouviers); // seul 1308 reste visible
        $this->assertSame($depuisLouviers, Especes::especesZonagePagine('230009093', 1, 25)['total']);
    }

    /**
     * M10 : compteurs Natura alignés sur la liste du site — lignes brutes
     * (pas de DISTINCT code_n2000) et sensibilité appréciée sur les
     * départements du site, pas ceux de la commune consultée.
     */
    public function test_compteurs_natura_alignes_sur_la_liste_du_site(): void
    {
        // Seconde ligne au même code_n2000 (autre cd_ref) : la liste du
        // site affiche deux lignes A136, le compteur doit suivre.
        DB::table('natura_especes')->insert([
            'site_code' => 'FR2300128', 'code_n2000' => 'A136', 'cd_ref' => 3162,
            'nom_scientifique' => 'Pluvialis apricaria bis', 'nom_vernaculaire' => null,
            'taxgroup' => 'Oiseaux', 'annexe_ii' => false, 'annexe_1' => true,
            'prioritaire' => false, 'presences' => null,
        ]);
        // Rouen (76) rejoint le site ; 1308 sensible dans le 76.
        DB::table('communes')->insert([
            'insee' => '76540', 'slug' => 'rouen', 'nom' => 'Rouen',
            'dept' => '76', 'dept_nom' => 'Seine-Maritime', 'reg_code' => '28', 'reg_nom' => 'Normandie',
            'population' => 116000,
        ]);
        DB::table('natura_communes')->insert([
            'site_code' => 'FR2300128', 'insee' => '76540', 'surface_ha' => 5.0, 'part_zonage' => 1.0, 'part_commune' => 0.1,
        ]);
        DB::table('sensibilite_especes')->insert(['cd_ref' => 1308, 'cd_sensibilite' => 2, 'cd_dept' => '76']);

        // Depts du site = 27 + 76 → 1308 masqué ; restent les 2 lignes A136.
        $total = Especes::especesNaturaPagine('FR2300128', 1, 25)['total'];
        $this->assertSame(2, $total);

        $depuisLouviers = Especes::compteursCommune('27375')['natura_especes']['FR2300128'] ?? 0;
        $depuisRouen = Especes::compteursCommune('76540')['natura_especes']['FR2300128'] ?? 0;
        $this->assertSame($total, $depuisLouviers);
        $this->assertSame($total, $depuisRouen);
    }

    /** Compteur ZNIEFF d'une commune pour une zone donnée (0 si absent). */
    private function compteurZnieff(string $insee, string $zonageId): int
    {
        return (int) (Especes::compteursCommune($insee)['znieff'][$zonageId] ?? 0);
    }
}
