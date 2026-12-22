<?php

namespace Tests\Feature;

use App\Support\Especes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\SemeFiches;
use Tests\TestCase;

/**
 * FIXES 9 : la fiche Natura distingue les espèces des directives des autres
 * espèces du formulaire standard (FSD), avec deux compteurs et deux
 * paginations. L'appel sans groupe et l'API v1 conservent le total FSD complet.
 */
class NaturaEspecesGroupesTest extends TestCase
{
    use RefreshDatabase;
    use SemeFiches;

    protected function setUp(): void
    {
        parent::setUp();
        $this->semeFiches();
    }

    public function test_groupes_completent_le_total_fsd_et_l_api_reste_inchangee(): void
    {
        $this->ajouterAutresEspeces(1);

        $directives = Especes::especesNaturaPagine('FR2300128', 1, 25, 'directives');
        $autres = Especes::especesNaturaPagine('FR2300128', 1, 25, 'autres');
        $toutes = Especes::especesNaturaPagine('FR2300128', 1, 25);

        $this->assertSame(2, $directives['total']);
        $this->assertEqualsCanonicalizing(['1308', 'A136'], array_column($directives['items'], 'code_n2000'));
        $this->assertSame(1, $autres['total']);
        $this->assertSame(['X001'], array_column($autres['items'], 'code_n2000'));
        $this->assertSame(3, $toutes['total']);
        $this->assertSame(
            $toutes['total'],
            $directives['total'] + $autres['total'],
        );

        // Contrat v1 inchangé : sans groupe, l'API expose toujours toutes
        // les espèces FSD visibles, et pas seulement celles des directives.
        $this->getJson('/api/v1/natura/FR2300128')
            ->assertOk()
            ->assertJsonPath('data.especes.pagination.total', 3)
            ->assertJsonCount(3, 'data.especes.items');
    }

    public function test_fiche_a_deux_compteurs_et_paginations_independantes(): void
    {
        $this->ajouterAutresEspeces(26);

        $this->get('/natura/FR2300128?page_especes=1&page_autres_especes=2')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Natura/Show')
                ->where('nbEspeces', 2)
                ->has('especes', 2)
                ->where('paginationEspeces.page', 1)
                ->where('paginationEspeces.total', 2)
                ->where('nbAutresEspeces', 26)
                ->has('autresEspeces', 1)
                ->where('paginationAutresEspeces.page', 2)
                ->where('paginationAutresEspeces.derniere', 2)
                ->where('paginationAutresEspeces.total', 26)
                ->where('paginationAutresEspeces.url_precedente', fn ($url): bool => is_string($url)
                    && str_contains($url, 'page_especes=1')
                    && str_contains($url, 'page_autres_especes=1'))
            );
    }

    public function test_les_deux_groupes_excluent_les_taxons_sensibles(): void
    {
        $this->ajouterAutresEspeces(2);
        DB::table('sensibilite_mtd')->insert([
            'id' => 9, 'cd_reg' => '84', 'libelle_liste' => 'Pré-liste nationale test',
            'ref_biblio' => null, 'url' => null, 'ressource' => null,
        ]);
        DB::table('sensibilite_especes')->insert([
            'cd_nom' => 200002, 'cd_ref' => 200002, 'cd_sensibilite' => 2,
            'duree' => 20, 'cd_dept' => '27', 'cd_sens_mtd' => 9,
        ]);

        $directives = Especes::especesNaturaPagine('FR2300128', 1, 25, 'directives');
        $autres = Especes::especesNaturaPagine('FR2300128', 1, 25, 'autres');
        $toutes = Especes::especesNaturaPagine('FR2300128', 1, 25);

        $this->assertSame(2, $directives['total']);
        $this->assertSame(1, $autres['total']);
        $this->assertSame(['X001'], array_column($autres['items'], 'code_n2000'));
        $this->assertSame(3, $toutes['total']);
        $this->assertStringNotContainsString('X002', (string) json_encode([$directives, $autres, $toutes]));
    }

    private function ajouterAutresEspeces(int $nombre): void
    {
        $lignes = [];
        for ($i = 1; $i <= $nombre; $i++) {
            $lignes[] = [
                'site_code' => 'FR2300128',
                'code_n2000' => sprintf('X%03d', $i),
                'cd_ref' => 200000 + $i,
                'nom_scientifique' => sprintf('Espèce autre %02d', $i),
                'nom_vernaculaire' => null,
                'taxgroup' => 'Autres',
                'annexe_ii' => false,
                'annexe_1' => false,
                'prioritaire' => false,
                'presences' => null,
            ];
        }
        DB::table('natura_especes')->insert($lignes);
    }
}
