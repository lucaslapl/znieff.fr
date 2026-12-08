<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\SemeFiches;
use Tests\TestCase;

/**
 * DOCOB des sites Natura 2000 : importés hors public/, servis UNIQUEMENT
 * via la route /natura/{code}/docob.pdf. Documents publics INPN (décision
 * éditoriale déc. 2026) : servis dès que le fichier existe localement,
 * même si le site cite des espèces sensibles (posture Observatoire des
 * ABC) ; retrait au cas par cas sur demande. 404 si pas de ligne en base
 * ou fichier absent du disque ; aucun lien affiché dans ce cas.
 */
class DocobNaturaTest extends TestCase
{
    use RefreshDatabase;
    use SemeFiches;

    protected function setUp(): void
    {
        parent::setUp();
        $this->semeFiches();
    }

    /** Répertoire de stockage temporaire + faux PDF pour le site semé. */
    private function fauxDocob(string $code = 'FR2300128'): string
    {
        $dir = storage_path('framework/testing/docob');
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents($dir.'/'.$code.'.pdf', '%PDF-faux-docob');
        config(['portail.stockage_docob' => $dir]);

        DB::table('natura_docob')->insert([
            'site_code' => $code,
            'taille_octets' => 15,
            'nom_fichier' => $code.'.pdf',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $dir;
    }

    public function test_fiche_natura_sans_docob(): void
    {
        $this->get('/natura/FR2300128')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Natura/Show')
                ->where('docob.present', false)
            );

        // Sans ligne natura_docob : la route renvoie 404.
        $this->get('/natura/FR2300128/docob.pdf')->assertNotFound();
    }

    public function test_docob_servi_quand_present(): void
    {
        $this->fauxDocob();

        $this->get('/natura/FR2300128/docob.pdf')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->get('/natura/FR2300128')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('docob.present', true)
                ->where('docob.url', route('natura.docob', 'FR2300128'))
                // Le chapeau reflète la présence du DOCOB local.
                ->where('chapeau', fn (string $c) => str_contains($c, 'DOCOB') && str_contains($c, 'téléchargeable ci-dessous'))
            );
    }

    public function test_chapeau_sans_docob_renvoie_vers_inpn(): void
    {
        $this->get('/natura/FR2300128')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('chapeau', fn (string $c) => str_contains($c, 'DOCOB') && str_contains($c, 'fiche INPN'))
            );
    }

    public function test_docob_404_si_fichier_absent_du_disque(): void
    {
        // Ligne en base mais fichier non déployé : pas de lien (present=false)
        // et la route renvoie 404.
        DB::table('natura_docob')->insert([
            'site_code' => 'FR2300128',
            'taille_octets' => 15,
            'nom_fichier' => 'FR2300128.pdf',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        config(['portail.stockage_docob' => storage_path('framework/testing/docob-vide')]);

        $this->get('/natura/FR2300128/docob.pdf')->assertNotFound();
        $this->get('/natura/FR2300128')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('docob.present', false)
            );
    }

    public function test_fiche_ap_liste_sites_natura_avec_docob(): void
    {
        // Sans DOCOB importé : la fiche AP liste le site Natura recoupant
        // (FR3800583 recouvre FR2300128 dans la graine) sans lien DOCOB.
        $this->get('/ap/FR3800583')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Aires/Show')
                ->where('nbNatura', 1)
                ->where('naturaSites.0.code', 'FR2300128')
                ->where('naturaSites.0.docob.present', false)
                // Le chapeau ne doit plus dire que les habitats ne sont
                // « jamais rediffusés ici » puisqu'ils sont listés plus bas.
                ->where('chapeau', fn (string $c) => ! str_contains($c, 'jamais rediffusés')
                    && str_contains($c, 'recensés ci-dessous'))
            );

        // DOCOB présent et site non sensible : lien proposé sur la fiche AP.
        $this->fauxDocob();
        $this->get('/ap/FR3800583')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('naturaSites.0.docob.present', true)
                ->where('naturaSites.0.docob.url', route('natura.docob', 'FR2300128'))
            );
    }

    public function test_docob_servi_meme_si_site_sensible(): void
    {
        $this->fauxDocob();

        // Pluvier doré (cd_ref 3161, cité par le site FR2300128) en pré-liste
        // nationale de sensibilité : décision éditoriale (déc. 2026), les
        // DOCOB sont des documents publics INPN — servis quand même.
        DB::table('sensibilite_especes')->insert([
            'cd_nom' => 3161,
            'cd_ref' => 3161,
            'cd_sensibilite' => 1,
            'duree' => null,
            'cd_dept' => null, // pré-liste nationale
            'statut_biologique' => null,
            'comportement' => null,
            'autre' => null,
            'cd_sens_mtd' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->get('/natura/FR2300128/docob.pdf')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->get('/natura/FR2300128')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('docob.present', true)
            );
    }
}
