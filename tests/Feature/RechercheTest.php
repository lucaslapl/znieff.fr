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
 * Recherche transverse (searchbar de l'accueil, itération d) : un
 * terme exact mène à la fiche (commune prioritaire, puis ZNIEFF — y
 * compris ancien numéro régional —, Natura 2000, aire protégée,
 * espèce) ; sinon page de résultats par section, département détecté.
 * Page fonctionnelle noindex.
 *
 * La graine inclut le référentiel TAXREF/BDC des fixtures (fiches
 * espèces) et une pré-liste nationale de sensibilité pour 60400
 * (Triturus cristatus) : une espèce confidentielle n'apparaît jamais
 * dans la recherche ; une espèce sensible SINP n'y apparaît que par
 * son nom (section « espèces sensibles », lien INPN, sans aucune donnée
 * de présence).
 */
class RechercheTest extends TestCase
{
    use RefreshDatabase;
    use SemeFiches;

    protected function setUp(): void
    {
        parent::setUp();
        $this->semeFiches();

        config([
            'portail.inpn.bdc_dossier' => base_path('tests/fixtures/inpn-bdc'),
            'portail.inpn.taxref_dossier' => base_path('tests/fixtures/inpn-taxref'),
        ]);
        app(InpnImportService::class)->importBdc();

        DB::table('sensibilite_mtd')->insert([
            ['id' => 5, 'cd_reg' => '28', 'libelle_liste' => 'Liste régionale test', 'ref_biblio' => null, 'url' => null, 'ressource' => null],
        ]);
        DB::table('sensibilite_especes')->insert([
            ['cd_nom' => 60400, 'cd_ref' => 60400, 'cd_sensibilite' => 3, 'duree' => null, 'cd_dept' => null, 'cd_sens_mtd' => 5],
        ]);
    }

    public function test_sans_terme_la_page_presente_le_formulaire(): void
    {
        $this->get('/recherche')->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Recherche/Index')
            ->where('q', '')
            ->where('total', 0)
            ->where('dept', null)
            ->where('meta.noindex', true)
            ->has('communes', 0)
            ->has('especes', 0));
    }

    public function test_nom_exact_de_commune_redirige_vers_sa_fiche(): void
    {
        $this->get('/recherche?q=louviers')->assertRedirect(route('commune.show', 'louviers'));

        // le slug normalisé fait fois : majuscules et accents indifférents
        $this->get('/recherche?q=Louviers')->assertRedirect(route('commune.show', 'louviers'));
        $this->get('/recherche?q=ACQUIGNY')->assertRedirect(route('commune.show', 'acquigny'));
    }

    public function test_numero_regional_znieff_redirige_vers_lidentifiant_national(): void
    {
        $this->get('/recherche?q=8526')->assertRedirect(route('znieff.show', '230009093'));
        $this->get('/recherche?q=230009093')->assertRedirect(route('znieff.show', '230009093'));
    }

    /**
     * M7 : un identifiant ZNIEFF alphanumérique (ZNIEFF marine, ex.
     * 03M000017) doit retrouver sa zone — le prédicat n'acceptait que
     * des chiffres, donc aucune clause sur l'id n'était posée et la
     * zone était introuvable par son identifiant.
     */
    public function test_identifiant_znieff_alphanumerique_reduit_vers_sa_fiche(): void
    {
        $this->semeZnieffMarine();

        $this->get('/recherche?q=03M000017')->assertRedirect(route('znieff.show', '03M000017'));
    }

    /**
     * M7 (variante liste) : /znieff?q= doit aussi lister la zone quand
     * le terme est son identifiant alphanumérique.
     */
    public function test_liste_znieff_trouve_un_identifiant_alphanumerique(): void
    {
        $this->semeZnieffMarine();

        $this->get('/znieff?q=03M000017')->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Zonages/Index')
            ->has('zonages', 1)
            ->where('zonages.0.id', '03M000017'));
    }

    /** ZNIEFF marine au identifiant alphanumérique (format réel INPN). */
    private function semeZnieffMarine(): void
    {
        DB::table('zonages')->insert([
            'id' => '03M000017', 'famille' => 'z2', 'nom' => 'Zone marine test',
            'superficie_ref_ha' => 1200.0, 'territoire' => 'metrop', 'volet' => 'MER',
        ]);
    }

    public function test_code_natura_et_identifiant_ap_redirigent(): void
    {
        $this->get('/recherche?q=FR2300128')->assertRedirect(route('natura.show', 'FR2300128'));
        $this->get('/recherche?q=fr2300128')->assertRedirect(route('natura.show', 'FR2300128'));
        $this->get('/recherche?q=FR3800583')->assertRedirect(route('ap.show', 'FR3800583'));
    }

    public function test_nom_de_departement_presente_les_sections_du_dept(): void
    {
        $this->get('/recherche?q=eure')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('dept.code', '27')
            ->where('dept.nom', 'Eure')
            ->where('natura.0.code', 'FR2300128') // « La Vallée de l'Eure »
            ->where('total', 2)); // département + site Natura

        $this->get('/recherche?q=27')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('dept.code', '27'));

        $this->get('/recherche?q=eure-et-loir')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('dept.code', '28'));
    }

    public function test_correspondance_partielle_sans_redirection_liste_les_sections(): void
    {
        $this->get('/recherche?q=acqui')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('communes.0.slug', 'acquigny')
            ->where('total', 1));

        // « sainte colombe » (sans accents) via le slug du référentiel
        $this->get('/recherche?q=sainte colombe')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('communes.0.slug', 'sainte-colombe-pres-vernnon'));
    }

    public function test_recherche_des_noms_insensible_a_la_casse(): void
    {
        // Le LIKE brut de Postgres (local) est sensible à la casse —
        // contrairement à MySQL (production) et à SQLite de ces tests :
        // le LOWER() côté SQL doit retrouver les majuscules du référentiel.
        $this->get('/recherche?q=bois')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('aires.0.id', 'FR3800583')
            ->where('aires.0.nom', 'Bois de la hete'));

        $this->get('/recherche?q=BOIS DE LA')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('aires.0.id', 'FR3800583'));

        // Les séparateurs du terme deviennent des jokers : l'espace de la
        // recherche retrouve le tiret du nom (« Comminges-Barousse »).
        $this->get('/recherche?q=bois de la')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('aires.0.id', 'FR3800583'));

        // Même clause sur le filtre de la liste /ap.
        $this->get('/ap?q=bois de la')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('aires.0.id', 'FR3800583'));
    }

    public function test_aucun_resultat_page_explicite_sans_page_vide(): void
    {
        $this->get('/recherche?q=zzzztrouneau')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('total', 0)
            ->where('dept', null)
            ->has('communes', 0)
            ->has('zonages', 0)
            ->has('natura', 0)
            ->has('aires', 0)
            ->has('especes', 0));
    }

    // ------------------------------------------------------------------
    // Section « espèces » (searchbar de l'accueil)
    // ------------------------------------------------------------------

    public function test_cd_ref_exact_redirige_vers_la_fiche_espece(): void
    {
        $this->get('/recherche?q=3161')->assertRedirect(route('espece.show', 3161));
    }

    public function test_nom_exact_espece_redirige_vers_la_fiche(): void
    {
        // nom valide TAXREF
        $this->get('/recherche?q=Pluvialis apricaria')->assertRedirect(route('espece.show', 3161));
        // nom vernaculaire exact (FSD Natura 2000)
        $this->get('/recherche?q=Pluvier doré')->assertRedirect(route('espece.show', 3161));
    }

    public function test_recherche_partielle_liste_la_section_especes(): void
    {
        $this->get('/recherche?q=pluvialis')->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Recherche/Index')
            ->where('especes.0.cd_ref', 3161)
            ->where('especes.0.nom', 'Pluvialis apricaria')
            ->where('especes.0.vern', 'Pluvier doré') // vernaculaire du FSD Natura
            ->where('especes.0.groupe', 'Oiseaux')
            ->where('especes.0.nbZonages', 1)  // ZNIEFF 230009093 déterminante
            ->where('especes.0.nbSites', 1)    // site Natura FR2300128
            ->has('especes', 1)
            ->where('total', 1));
    }

    public function test_tous_les_resultats_desactive_la_redirection_exacte(): void
    {
        // Sans ?tous : correspondance exacte → redirection vers la fiche.
        $this->get('/recherche?q=Pluvialis apricaria')->assertRedirect(route('espece.show', 3161));
        $this->get('/recherche?q=louviers')->assertRedirect(route('commune.show', 'louviers'));

        // Avec ?tous=1 (« Tous les résultats » de l'autocomplétion de la
        // searchbar) : page de résultats par section, JAMAIS de redirection.
        $this->get('/recherche?q=Pluvialis apricaria&tous=1')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Recherche/Index')
            ->where('especes.0.cd_ref', 3161));

        $this->get('/recherche?q=louviers&tous=1')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Recherche/Index')
            ->where('communes.0.slug', 'louviers'));

        $this->get('/recherche?q=8526&tous=1')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Recherche/Index')
            ->where('zonages.0.id', '230009093'));
    }

    public function test_espece_confidentielle_jamais_trouvee(): void
    {
        // 999001 Rhinolophus : flaguée confidentielle → ni redirection,
        // ni résultat, ni même son nom dans l'encadré « espèces sensibles ».
        $this->get('/recherche?q=999001')->assertOk();
        $this->get('/recherche?q=999001')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('total', 0)
            ->has('especes', 0)
            ->has('especesSensibles', 0));
        $this->get('/recherche?q=rhinolophus')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('total', 0)
            ->has('especes', 0)
            ->has('especesSensibles', 0));
    }

    public function test_espece_sensible_nom_seul_renvoi_inpn_sans_donnee_de_presence(): void
    {
        // 60400 Triturus cristatus : pré-liste nationale de sensibilité SINP v18.
        // Pas de redirection vers /espece/60400 (pas de fiche interne), pas
        // dans la section « espèces » — mais le NOM (public, TAXREF) est
        // affiché dans « espèces sensibles » avec lien externe INPN, et
        // JAMAIS de compteur / zonage / commune.
        $this->get('/recherche?q=60400')->assertOk(); // pas de redirection
        $this->get('/recherche?q=triturus')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('total', 1)
            ->has('especes', 0)
            ->has('especesSensibles', 1)
            ->where('especesSensibles.0.cd_ref', 60400)
            ->where('especesSensibles.0.nom', 'Triturus cristatus')
            ->where('especesSensibles.0.url_inpn', 'https://inpn.mnhn.fr/espece/cd_nom/60400')
            ->missing('especesSensibles.0.nbZonages')
            ->missing('especesSensibles.0.nbSites'));

        // par cd_ref numérique aussi
        $this->get('/recherche?q=60400')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('especesSensibles', 1)
            ->where('especesSensibles.0.cd_ref', 60400));
    }

    /**
     * M20 : deux likeInsensible chaînés produisaient « A OR B AND C OR D »
     * (précédence AND/OR de SQL) — sous PostgreSQL (LIKE sensible à la
     * casse) un taxon ne matchant que par sa seconde colonne était raté.
     * SQLite (LIKE insensible à la casse) masque le bug : on assert donc
     * la STRUCTURE SQL — chaque colonne dans son propre groupe
     * parenthésé, les groupes reliés par OR, jamais « like ? and ».
     */
    public function test_like_insensible_groupe_chaque_colonne_reliees_par_or(): void
    {
        $sqls = [];
        DB::listen(function ($query) use (&$sqls): void {
            $sqls[] = $query->sql;
        });

        $this->get('/recherche?q=pluvialis')->assertOk();
        $this->getJson('/recherche/suggestions?q=pluvialis')->assertOk();
        Especes::especesPagine('pluvialis', 1, 10);

        $requetesLike = collect($sqls)
            ->filter(fn (string $s) => str_contains($s, 'like ?') && str_contains($s, 'LOWER') && (
                str_contains($s, 'nom_valide') || str_contains($s, 'nom_cite')
                || str_contains($s, 'nom_vernaculaire') || str_contains($s, 'nom_scientifique')
            ));
        $this->assertNotEmpty($requetesLike, 'aucune requête LIKE/LOWER capturée');

        foreach ($requetesLike as $sql) {
            // Chaque appel likeInsensible = un groupe (A or LOWER(B)).
            $this->assertMatchesRegularExpression('/like \? or LOWER\([^)]*\) like \?\)/', $sql);
            // Jamais de rattachement AND entre deux conditions LIKE.
            $this->assertStringNotContainsString('like ? and', $sql);
        }

        // Au moins une requête chaine deux colonnes alternatives : les
        // groupes sont reliés par OR (avant : « A or B and C or D »).
        $chainees = $requetesLike->filter(fn (string $s) => str_contains($s, ') or ('));
        $this->assertNotEmpty($chainees, 'aucun groupe LIKE relié par OR trouvé');
    }
}
