<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\SemeFiches;
use Tests\TestCase;

/**
 * DOCOB des sites Natura 2000 : importés hors public/, servis UNIQUEMENT
 * via la route filtrée /natura/{code}/docob.pdf. Un site à espèces
 * sensibles (référentiel SINP v18) ne reçoit jamais son DOCOB (404) —
 * les DOCOB peuvent contenir des localisations précises d'espèces
 * sensibles. Aucun lien affiché si le fichier n'est pas sur le disque.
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
                ->where('docob.sensible', false)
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
                ->where('docob.sensible', false)
                ->where('docob.url', route('natura.docob', 'FR2300128'))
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

    public function test_docob_404_si_site_sensible(): void
    {
        $this->fauxDocob();

        // Pluvier doré (cd_ref 3161, cité par le site FR2300128) en pré-liste
        // nationale de sensibilité : le site devient « sensible ».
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

        $this->get('/natura/FR2300128/docob.pdf')->assertNotFound();
        $this->get('/natura/FR2300128')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('docob.present', true)
                ->where('docob.sensible', true)
            );
    }
}
