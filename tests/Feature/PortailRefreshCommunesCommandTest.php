<?php

namespace Tests\Feature;

use App\Services\CommunesService;
use App\Support\ApiCache;
use RuntimeException;
use Tests\TestCase;

class PortailRefreshCommunesCommandTest extends TestCase
{
    public function test_blocage_cog_renvoie_echec_sans_invalider_le_cache(): void
    {
        ApiCache::invalidate();
        $epoch = ApiCache::epoch();
        $service = \Mockery::mock(CommunesService::class);
        $service->shouldReceive('refresh')->once()->andThrow(new RuntimeException('COG bloqué : absent référencé.'));
        $this->app->instance(CommunesService::class, $service);

        $this->artisan('portail:refresh-communes', [
            '--skip-geojson' => true,
            '--skip-codes-postaux' => true,
            '--skip-abc' => true,
        ])->expectsOutput('COG bloqué : absent référencé.')
            ->assertExitCode(1);

        $this->assertSame($epoch, ApiCache::epoch());
    }

    public function test_commande_affiche_le_nombre_de_communes_supprimees(): void
    {
        $epoch = ApiCache::epoch();
        $service = \Mockery::mock(CommunesService::class);
        $service->shouldReceive('refresh')->once()->andReturn([
            'communes' => 4,
            'ignores' => 1,
            'total' => 4,
            'supprimees' => 1,
            'voisines' => 0,
            'codes_postaux' => 0,
            'abc' => -1,
            'geojson' => 0,
            'spatial' => false,
        ]);
        $this->app->instance(CommunesService::class, $service);

        $this->artisan('portail:refresh-communes', [
            '--skip-geojson' => true,
            '--skip-codes-postaux' => true,
            '--skip-abc' => true,
        ])->expectsOutput('  communes disparues du COG supprimées : 1')
            ->assertExitCode(0);

        $this->assertSame($epoch + 1, ApiCache::epoch());
    }
}
