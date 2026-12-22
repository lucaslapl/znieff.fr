<?php

namespace Tests\Feature;

use App\Services\InpnImportService;
use App\Services\SpatialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * FIXES 8 : portail:import-inpn est destructeur et ne doit jamais tourner
 * hors du conteneur local PostgreSQL/PostGIS, même en mode « attributs ».
 */
class PortailImportInpnCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_refuse_hors_environnement_local_avant_toute_ecriture(): void
    {
        $this->app['env'] = 'production';
        $this->insererCommuneSentinelle();

        $code = Artisan::call('portail:import-inpn', ['--source' => 'znieff']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('environnement local', Artisan::output());
        $this->assertSame(1, DB::table('communes')->count());
        $this->assertSame('Sentinelle', DB::table('communes')->value('nom'));
    }

    public function test_refuse_l_absence_de_postgis_meme_en_local(): void
    {
        $this->app['env'] = 'local';
        $this->insererCommuneSentinelle();

        // La base de test est SQLite : SpatialService::disponible() refuse
        // à la fois le pilote non pgsql et l'absence de l'extension PostGIS.
        $code = Artisan::call('portail:import-inpn', ['--source' => 'znieff']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('PostGIS', Artisan::output());
        $this->assertSame(1, DB::table('communes')->count());
        $this->assertSame('Sentinelle', DB::table('communes')->value('nom'));
    }

    public function test_le_garde_fou_laisse_passer_local_avec_postgis(): void
    {
        $this->app['env'] = 'local';
        $spatial = \Mockery::mock(SpatialService::class);
        $spatial->shouldReceive('disponible')->once()->andReturnTrue();
        $this->app->instance(SpatialService::class, $spatial);

        // Source invalide : on vérifie que le garde-fou est franchi sans
        // lancer un vrai import ni écrire en base.
        $code = Artisan::call('portail:import-inpn', ['--source' => 'invalide']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Source inconnue', Artisan::output());
        $this->assertSame(0, DB::table('communes')->count());
    }

    public function test_refuse_un_departement_sans_commune_meme_si_la_base_est_vide(): void
    {
        $this->app['env'] = 'local';
        $spatial = \Mockery::mock(SpatialService::class);
        $spatial->shouldReceive('disponible')->once()->andReturnTrue();
        $this->app->instance(SpatialService::class, $spatial);
        $inpn = \Mockery::mock(InpnImportService::class);
        $inpn->shouldNotReceive('importZnieff');
        $this->app->instance(InpnImportService::class, $inpn);

        $code = Artisan::call('portail:import-inpn', ['--source' => 'znieff', '--dept' => '27']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Aucune commune du département 27', Artisan::output());
        $this->assertSame(0, DB::table('communes')->count());
    }

    public function test_retourne_failure_si_postgis_devient_indisponible_pendant_l_import(): void
    {
        $this->app['env'] = 'local';
        $spatial = \Mockery::mock(SpatialService::class);
        $spatial->shouldReceive('disponible')->once()->andReturnTrue();
        $this->app->instance(SpatialService::class, $spatial);
        $inpn = \Mockery::mock(InpnImportService::class);
        $inpn->shouldReceive('importZnieff')->once()->andReturn([
            'zones' => 1, 'especes' => 0, 'geometries' => 0, 'intersections' => 0, 'spatial' => false,
        ]);
        $this->app->instance(InpnImportService::class, $inpn);

        $code = Artisan::call('portail:import-inpn', ['--source' => 'znieff']);
        $output = Artisan::output();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Import incomplet', $output);
        $this->assertStringNotContainsString('Import INPN terminé', $output);
    }

    private function insererCommuneSentinelle(): void
    {
        DB::table('communes')->insert([
            'insee' => '27375',
            'slug' => 'sentinelle',
            'nom' => 'Sentinelle',
            'dept' => '27',
        ]);
    }
}
