<?php

namespace Tests\Feature;

use App\Models\ReferentielImport;
use App\Services\CommunesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * Rafraîchissement du référentiel communal en mode sans PostGIS
 * (attributs AdminExpress seuls) : slugs, départements, régions,
 * population, superficie INSEE, filtrage des codes hors COG.
 */
class RefreshCommunesAttributsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'portail.inpn.dir' => base_path('tests/fixtures/inpn'),
            'portail.inpn.admin_express_dir' => base_path('tests/fixtures/adminexpress'),
        ]);
    }

    public function test_importe_les_communes_et_les_nommes(): void
    {
        $service = app(CommunesService::class);
        $retour = $service->refresh(null, null, avecGeojson: false, avecCodesPostaux: false, avecAbc: false);

        $this->assertFalse($retour['spatial']);
        $this->assertEquals(4, $retour['communes'], 'les 4 communes valides (le code « NR » est ignoré)');
        $this->assertEquals(1, $retour['ignores']);

        $louviers = \DB::table('communes')->where('insee', '27375')->first();
        $this->assertNotNull($louviers);
        $this->assertSame('louviers', $louviers->slug);
        $this->assertSame('27', $louviers->dept);
        $this->assertSame('Eure', $louviers->dept_nom);
        $this->assertSame('28', $louviers->reg_code);
        $this->assertSame('Normandie', $louviers->reg_nom);
        $this->assertEquals(18347, $louviers->population);
        $this->assertEqualsWithDelta(2710.0, (float) $louviers->superficie_ha, 0.01);

        // DROM : département 971 (3 caractères), région Guadeloupe
        $abymes = \DB::table('communes')->where('insee', '97101')->first();
        $this->assertSame('971', $abymes->dept);
        $this->assertSame('Guadeloupe', $abymes->dept_nom);
        $this->assertSame('Guadeloupe', $abymes->reg_nom);

        $this->assertDatabaseCount('communes', 4);
        $this->assertDatabaseMissing('communes', ['insee' => 'NR']);
    }

    public function test_est_idempotent_et_stable(): void
    {
        $service = app(CommunesService::class);
        $service->refresh(null, null, avecGeojson: false, avecCodesPostaux: false, avecAbc: false);
        $slugsAvant = \DB::table('communes')->orderBy('insee')->pluck('slug')->all();
        $service->refresh(null, null, avecGeojson: false, avecCodesPostaux: false, avecAbc: false);
        $slugsApres = \DB::table('communes')->orderBy('insee')->pluck('slug')->all();

        $this->assertSame($slugsAvant, $slugsApres, 'les slugs ne bougent pas au rechargement');
        $this->assertDatabaseCount('communes', 4);
    }

    public function test_filtre_par_departement(): void
    {
        $service = app(CommunesService::class);
        $retour = $service->refresh('27', null, avecGeojson: false, avecCodesPostaux: false, avecAbc: false);

        $this->assertEquals(3, $retour['communes']);
        $this->assertDatabaseCount('communes', 3);
        $this->assertDatabaseHas('communes', ['insee' => '27375']);

        $ligne = ReferentielImport::query()->where('source', 'adminexpress')->first();
        $this->assertNotNull($ligne);
    }

    /**
     * M5 : l'upsert du refresh ne réinitialise plus has_abc — le badge
     * d'une commune existante survit à un refresh sans API ABC.
     */
    public function test_l_upsert_ne_reinitialise_pas_le_badge_existant(): void
    {
        $service = app(CommunesService::class);
        $service->refresh(null, null, avecGeojson: false, avecCodesPostaux: false, avecAbc: false);
        DB::table('communes')->where('insee', '27375')->update(['has_abc' => true]);

        $service->refresh(null, null, avecGeojson: false, avecCodesPostaux: false, avecAbc: false);

        $this->assertSame(1, (int) DB::table('communes')->where('insee', '27375')->value('has_abc'));
    }

    /**
     * M5 : API ABC indisponible (erreur HTTP) — le refresh continue,
     * retourne -1 et préserve les badges existants (l'ancien code les
     * effaçait via l'upsert puis ne les restaurait pas).
     */
    public function test_le_badge_abc_est_preserve_quand_l_api_est_indisponible(): void
    {
        config(['portail.abc_api.enabled' => true]);
        $service = app(CommunesService::class);
        $service->refresh(null, null, avecGeojson: false, avecCodesPostaux: false, avecAbc: false);
        DB::table('communes')->where('insee', '27375')->update(['has_abc' => true]);

        Http::fake(['*' => Http::response('', 503)]);
        $retour = $service->refresh(null, null, avecGeojson: false, avecCodesPostaux: false, avecAbc: true);

        $this->assertSame(-1, $retour['abc']);
        $this->assertSame(1, (int) DB::table('communes')->where('insee', '27375')->value('has_abc'));
    }

    /**
     * M5 : erreur RÉSEAU (DNS/timeout — ConnectionException) — elle ne
     * doit pas interrompre le refresh en plein vol (l'ancien code la
     * laissait propagier après les upserts, avant GeoJSON et invalidation).
     */
    public function test_le_refresh_survit_a_une_erreur_reseau_abc(): void
    {
        config(['portail.abc_api.enabled' => true]);
        $service = app(CommunesService::class);
        $service->refresh(null, null, avecGeojson: false, avecCodesPostaux: false, avecAbc: false);
        DB::table('communes')->where('insee', '27375')->update(['has_abc' => true]);

        Http::fake(['*' => function () {
            throw new ConnectionException('cURL error 6: Could not resolve host');
        }]);
        $retour = $service->refresh(null, null, avecGeojson: false, avecCodesPostaux: false, avecAbc: true);

        $this->assertSame(-1, $retour['abc']);
        $this->assertSame(4, $retour['communes'], 'le refresh est allé au bout');
        $this->assertSame(1, (int) DB::table('communes')->where('insee', '27375')->value('has_abc'));
    }

    public function test_national_supprime_un_absent_orphelin_puis_reste_idempotent(): void
    {
        $this->semerCommune('27999', '27', ['has_abc' => true]);
        $service = app(CommunesService::class);

        $retour = $service->refresh(null, null, avecGeojson: false, avecCodesPostaux: false, avecAbc: false);

        $this->assertSame(1, $retour['supprimees']);
        $this->assertSame(4, $retour['total']);
        $this->assertDatabaseMissing('communes', ['insee' => '27999']);
        $this->assertDatabaseCount('communes', 4);

        $second = $service->refresh(null, null, avecGeojson: false, avecCodesPostaux: false, avecAbc: false);
        $this->assertSame(0, $second['supprimees']);
        $this->assertDatabaseCount('communes', 4);
    }

    public function test_departement_ne_supprime_que_son_perimetre_et_preserve_les_services_externes_hors_dept(): void
    {
        $this->semerCommune('27999', '27');
        $this->semerCommune('97101', '971', ['has_abc' => true, 'codes_postaux' => '97100']);
        $this->semerCommune('97199', '971', ['has_abc' => true, 'codes_postaux' => '97100']);
        DB::table('commune_communes')->insert([
            'insee_a' => '97101', 'insee_b' => '97199', 'distance_m' => 1000,
        ]);
        config(['portail.abc_api.enabled' => true]);
        Http::fake(function ($request) {
            if (str_contains($request->url(), 'observatoire-abc.fr')) {
                return Http::response(['features' => [
                    ['properties' => ['code_commune' => '27375']],
                ]]);
            }

            return Http::response([
                ['code' => '27375', 'codesPostaux' => ['27400']],
                ['code' => '97199', 'codesPostaux' => ['99999']],
            ]);
        });

        $retour = app(CommunesService::class)->refresh('27', null, avecGeojson: false, avecCodesPostaux: true, avecAbc: true);

        $this->assertSame(3, $retour['communes']);
        $this->assertSame(1, $retour['supprimees']);
        $this->assertSame(5, $retour['total']);
        $this->assertDatabaseMissing('communes', ['insee' => '27999']);
        $this->assertDatabaseHas('communes', ['insee' => '97101', 'has_abc' => true, 'codes_postaux' => '97100']);
        $this->assertDatabaseHas('communes', ['insee' => '97199', 'has_abc' => true, 'codes_postaux' => '97100']);
        $this->assertDatabaseHas('communes', ['insee' => '27375', 'has_abc' => true, 'codes_postaux' => '27400']);
        $this->assertDatabaseHas('commune_communes', ['insee_a' => '97101', 'insee_b' => '97199', 'distance_m' => 1000]);
    }

    public function test_absent_reference_est_refuse_sans_aucune_cascade_ni_upsert(): void
    {
        $this->semerCommune('27375', '27', ['population' => 1]);
        $this->semerCommune('27999', '27');
        DB::table('commune_communes')->insert([
            'insee_a' => '27375', 'insee_b' => '27999', 'distance_m' => 1000,
        ]);

        $exception = null;
        try {
            app(CommunesService::class)->refresh(null, null, avecGeojson: false, avecCodesPostaux: false, avecAbc: false);
        } catch (RuntimeException $e) {
            $exception = $e;
        }

        $this->assertInstanceOf(RuntimeException::class, $exception);
        $this->assertStringContainsString('27999', $exception->getMessage());
        $this->assertStringContainsString('commune_communes', $exception->getMessage());
        $this->assertDatabaseHas('communes', ['insee' => '27375', 'population' => 1]);
        $this->assertDatabaseHas('communes', ['insee' => '27999']);
        $this->assertDatabaseHas('commune_communes', ['insee_a' => '27375', 'insee_b' => '27999']);
        $this->assertDatabaseCount('referentiel_imports', 0);
    }

    #[DataProvider('sourcesInvalides')]
    public function test_source_vide_ou_tronquee_ne_supprime_rien(string $fixture, ?string $dept): void
    {
        config(['portail.inpn.admin_express_dir' => base_path('tests/fixtures/'.$fixture)]);
        $this->semerCommune('27999', '27');

        $exception = null;
        try {
            app(CommunesService::class)->refresh($dept, null, avecGeojson: false, avecCodesPostaux: false, avecAbc: false);
        } catch (RuntimeException $e) {
            $exception = $e;
        }

        $this->assertInstanceOf(RuntimeException::class, $exception);
        $this->assertDatabaseHas('communes', ['insee' => '27999']);
        $this->assertDatabaseCount('communes', 1);
        $this->assertDatabaseCount('referentiel_imports', 0);
    }

    public function test_erreur_apres_suppression_annule_toute_la_transaction(): void
    {
        $this->semerCommune('27999', '27');
        ReferentielImport::creating(function (): void {
            throw new RuntimeException('Journal indisponible pour le test.');
        });

        $exception = null;
        try {
            app(CommunesService::class)->refresh(null, null, avecGeojson: false, avecCodesPostaux: false, avecAbc: false);
        } catch (RuntimeException $e) {
            $exception = $e;
        } finally {
            ReferentielImport::flushEventListeners();
        }

        $this->assertInstanceOf(RuntimeException::class, $exception);
        $this->assertStringContainsString('Journal indisponible', $exception->getMessage());
        $this->assertDatabaseHas('communes', ['insee' => '27999']);
        $this->assertDatabaseCount('communes', 1);
        $this->assertDatabaseCount('referentiel_imports', 0);
    }

    /** @return array<string, array{string, string|null}> */
    public static function sourcesInvalides(): array
    {
        return [
            'national vide' => ['adminexpress-vide', null],
            'département vide' => ['adminexpress-vide', '27'],
            'national tronqué' => ['adminexpress-tronque', null],
            'DROM hors emprise' => ['adminexpress-emprise-invalide', null],
        ];
    }

    /** @param array<string, mixed> $attributs */
    private function semerCommune(string $insee, string $dept, array $attributs = []): void
    {
        DB::table('communes')->insert(array_merge([
            'insee' => $insee,
            'slug' => 'commune-'.$insee,
            'nom' => 'Commune '.$insee,
            'dept' => $dept,
            'dept_nom' => (string) config('portail.departements.'.$dept, $dept),
            'reg_code' => '28',
            'reg_nom' => 'Normandie',
            'population' => 1,
            'superficie_ha' => 1,
            'has_abc' => false,
        ], $attributs));
    }
}
