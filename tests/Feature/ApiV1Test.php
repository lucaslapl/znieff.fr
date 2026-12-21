<?php

namespace Tests\Feature;

use App\Services\InpnImportService;
use App\Support\ApiCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\SemeFiches;
use Tests\TestCase;

/**
 * API publique v1 (/api/v1/*) : lecture seule, enveloppe data + meta
 * (attribution INPN/MNHN, conditions de réutilisation, versions des
 * référentiels), pagination serveur, ETag/304, filtre absolu des espèces
 * confidentielles/sensibles (jamais servies, 404 compris).
 */
class ApiV1Test extends TestCase
{
    use RefreshDatabase;
    use SemeFiches;

    protected function setUp(): void
    {
        parent::setUp();
        $this->semeFiches();

        // TAXREF/BDC du périmètre (comme EspeceFicheTest) : 3161 a une
        // fiche publique, 60400 est en sensibilité SINP (nationale).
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

    public function test_stats_avec_enveloppe_meta(): void
    {
        $reponse = $this->getJson('/api/v1/stats');

        $reponse->assertOk()
            ->assertJsonPath('data.communes', 3)
            ->assertJsonPath('data.znieff', 2)
            ->assertJsonPath('data.natura', 1)
            ->assertJsonPath('data.aires', 1)
            ->assertJsonPath('meta.source', 'INPN · MNHN')
            ->assertJsonStructure([
                'meta' => ['api', 'documentation', 'source', 'licence', 'versions', 'genere_le'],
            ]);
        $this->assertStringContainsString('jamais Licence Ouverte', $reponse->json('meta.licence'));
    }

    /**
     * M3 : une erreur SQL ne doit jamais être masquée par des faux zéros
     * en 200 — et surtout pas figée 1 h par le middleware de cache.
     * On renomme la table communes le temps d'une requête (count() lève
     * une exception), puis on la restaure : la seconde requête doit
     * répondre 200 avec les vraies valeurs, preuve que le 500 n'a pas
     * été mis en cache.
     */
    public function test_une_erreur_sql_ne_renvoie_pas_de_faux_zeros_caches(): void
    {
        Schema::rename('communes', 'communes_bak');

        $this->getJson('/api/v1/stats')->assertStatus(500);

        Schema::rename('communes_bak', 'communes');

        $this->getJson('/api/v1/stats')
            ->assertOk()
            ->assertJsonPath('data.communes', 3);
    }

    /**
     * M4 : ApiCache::invalidate() doit vider AUSSI les clés à TTL propre
     * (compteurs d'accueil, versions des référentiels) — l'epoch ne
     * préfixe que les réponses API v1.
     */
    public function test_invalidate_vider_aussi_les_cles_hors_epoch(): void
    {
        Cache::put(ApiCache::STATS_KEY, ['communes' => 999], 3600);
        Cache::put(ApiCache::REFERENTIELS_KEY, ['znieff' => ['version' => 'vieille']], 3600);
        $epoch = ApiCache::epoch();

        ApiCache::invalidate();

        $this->assertFalse(Cache::has(ApiCache::STATS_KEY));
        $this->assertFalse(Cache::has(ApiCache::REFERENTIELS_KEY));
        $this->assertSame($epoch + 1, ApiCache::epoch());
    }

    /**
     * M2 : les communes corses (INSEE 2Axxx / 2Bxxx, ex. Ajaccio 2A004)
     * ne doivent plus être en 404 sur l'API — la contrainte de route
     * exigeait deux chiffres en tête. Un code invalide reste rejeté.
     */
    public function test_commune_corse_servie_par_son_code_insee(): void
    {
        DB::table('communes')->insert([
            'insee' => '2A004', 'slug' => 'ajaccio', 'nom' => 'Ajaccio', 'dept' => '2A',
        ]);

        $this->getJson('/api/v1/communes/2A004')
            ->assertOk()
            ->assertJsonPath('data.commune.insee', '2A004')
            ->assertJsonPath('data.commune.nom', 'Ajaccio');

        $this->getJson('/api/v1/communes/2C004')->assertStatus(404);
        $this->getJson('/api/v1/communes/ABCDE')->assertStatus(404);
    }

    public function test_commune_show_avec_zonages_natura_aires(): void
    {
        $reponse = $this->getJson('/api/v1/communes/27375');

        $reponse->assertOk()
            ->assertJsonPath('data.commune.insee', '27375')
            ->assertJsonPath('data.commune.nom', 'Louviers')
            ->assertJsonPath('data.commune.has_abc', true)
            ->assertJsonCount(2, 'data.zonages')
            // tri façon Observatoire des ABC : ZNIEFF I avant II
            ->assertJsonPath('data.zonages.0.id', '230030467')
            // 60400 (Triton crêté) est en sensibilité SINP nationale ici : exclue du compteur
            ->assertJsonPath('data.zonages.0.nb_especes', 0)
            ->assertJsonPath('data.zonages.1.id', '230009093')
            // 2 espèces déterminantes visibles (999001 confidentielle exclue du compteur)
            ->assertJsonPath('data.zonages.1.nb_especes', 2)
            ->assertJsonCount(1, 'data.natura')
            ->assertJsonPath('data.natura.0.code', 'FR2300128')
            ->assertJsonPath('data.natura.0.nb_especes', 2)
            ->assertJsonPath('data.natura.0.nb_habitats', 2)
            ->assertJsonCount(1, 'data.aires')
            ->assertJsonPath('data.aires.0.id', 'FR3800583');
    }

    public function test_commune_inconnue_renvoie_404_json(): void
    {
        $this->get('/api/v1/communes/99999')
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/json');
    }

    public function test_znieff_show_pagine_communes_et_especes_sans_confidentielle(): void
    {
        $reponse = $this->getJson('/api/v1/znieff/230009093');

        $reponse->assertOk()
            ->assertJsonPath('data.zonage.id', '230009093')
            ->assertJsonPath('data.zonage.type', 'II')
            ->assertJsonPath('data.zonage.nom', 'Forêt de Bord et de Louviers')
            ->assertJsonPath('data.zonage.geojson', '/geo/zonages/z2/230009093.geojson')
            ->assertJsonPath('data.communes.pagination.total', 2)
            ->assertJsonCount(2, 'data.communes.items')
            // 2 déterminantes visibles : la confidentielle (999001) n'est ni listée ni comptée
            ->assertJsonPath('data.especes.pagination.total', 2)
            ->assertJsonMissing(['cd_ref' => 999001]);

        $cdRefs = array_column($reponse->json('data.especes.items'), 'cd_ref');
        $this->assertNotContains(999001, $cdRefs);
    }

    public function test_znieff_inconnue_404(): void
    {
        $this->getJson('/api/v1/znieff/000000000')->assertNotFound();
    }

    public function test_natura_show_avec_habitats_et_especes(): void
    {
        $reponse = $this->getJson('/api/v1/natura/FR2300128');

        $reponse->assertOk()
            ->assertJsonPath('data.site.code', 'FR2300128')
            ->assertJsonPath('data.site.type', 'SIC')
            ->assertJsonPath('data.communes.pagination.total', 1)
            ->assertJsonPath('data.habitats.pagination.total', 2)
            ->assertJsonPath('data.especes.pagination.total', 2);
    }

    public function test_ap_show(): void
    {
        $reponse = $this->getJson('/api/v1/ap/FR3800583');

        $reponse->assertOk()
            ->assertJsonPath('data.aire.id', 'FR3800583')
            ->assertJsonPath('data.aire.type_code', 'APPB')
            ->assertJsonPath('data.communes.pagination.total', 1)
            ->assertJsonPath('data.zonages.pagination.total', 1)
            ->assertJsonPath('data.natura.pagination.total', 1);
    }

    public function test_espece_publique_servie_sensible_et_confidentielle_404(): void
    {
        $this->getJson('/api/v1/especes/3161')
            ->assertOk()
            ->assertJsonPath('data.espece.cd_ref', 3161)
            ->assertJsonPath('data.espece.nom', 'Pluvialis apricaria')
            ->assertJsonPath('data.zonages.pagination.total', 1);

        // Sensible (SINP v18) et confidentielle : 404, comme sur le site.
        $this->getJson('/api/v1/especes/60400')->assertNotFound();
        $this->getJson('/api/v1/especes/999001')->assertNotFound();
    }

    public function test_liste_znieff_paginee(): void
    {
        $reponse = $this->getJson('/api/v1/znieff?dept=27');

        $reponse->assertOk()
            ->assertJsonPath('data.pagination.total', 2)
            ->assertJsonPath('data.pagination.par_page', 25)
            ->assertJsonCount(2, 'data.items');
    }

    public function test_etag_et_304(): void
    {
        $premiere = $this->get('/api/v1/stats');
        $premiere->assertOk();
        $etag = $premiere->headers->get('ETag');
        $this->assertNotNull($etag);

        $this->get('/api/v1/stats', ['If-None-Match' => $etag])->assertStatus(304);
    }

    public function test_robots_interdit_le_crawl_de_l_api_sauf_la_doc(): void
    {
        $this->get('/robots.txt')
            ->assertOk()
            ->assertSee("Allow: /api/doc\n", false)
            ->assertSee("Disallow: /api/\n", false);
    }

    public function test_page_descriptive_api(): void
    {
        $this->get('/api')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Api/Index')
                ->where('meta.canonical', route('api-publique'))
            );
    }

    public function test_doc_servie_hors_throttle(): void
    {
        $this->get('/api/doc')->assertOk()->assertHeader('Content-Type', 'text/html; charset=utf-8');
        $this->get('/api/doc/openapi.yaml')->assertOk();
    }
}
