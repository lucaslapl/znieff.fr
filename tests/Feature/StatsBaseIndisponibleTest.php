<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * M3 : quand le calcul des compteurs échoue (base indisponible), on ne
 * sert JAMAIS de faux zéros en 200 — et l'erreur n'est pas mise en cache.
 *
 * Volontairement SANS RefreshDatabase : chaque test y dispose d'une base
 * SQLite :memory: vierge et isolée (nouvelle connexion par test), donc
 * « sans tables » — la panne SQL est naturelle et réaliste (c'est le cas
 * d'un début de déploiement avant migrate). On la « répare » en cours de
 * test via migrate pour vérifier que la réponse est ensuite recalculée.
 *
 * Ne pas simuler la panne par un swap de PDO dans les tests
 * RefreshDatabase : cela désynchronise le compteur de transactions de
 * Laravel et casse les tests SUIVANTS (« There is already an active
 * transaction ») — la CI exécute toute la suite dans un process unique.
 */
class StatsBaseIndisponibleTest extends TestCase
{
    public function test_api_ne_sert_pas_de_faux_zeros_et_ne_figure_pas_en_cache(): void
    {
        // Base sans tables : le comptage lève une erreur SQL.
        $this->getJson('/api/v1/stats')->assertStatus(500);

        // La base redevient disponible : la réponse est recalculée avec
        // les vraies valeurs — preuve que le 500 n'a rien figé en cache
        // (ni Cache::remember, ni le middleware CacheApiResponse).
        Artisan::call('migrate', ['--force' => true]);
        DB::table('communes')->insert([
            'insee' => '27375', 'slug' => 'louviers', 'nom' => 'Louviers', 'dept' => '27',
        ]);

        $this->getJson('/api/v1/stats')
            ->assertOk()
            ->assertJsonPath('data.communes', 1);
    }

    public function test_accueil_ne_sert_pas_de_faux_zeros(): void
    {
        $this->get('/')->assertStatus(500);

        Artisan::call('migrate', ['--force' => true]);
        DB::table('communes')->insert([
            'insee' => '27375', 'slug' => 'louviers', 'nom' => 'Louviers', 'dept' => '27',
        ]);

        $this->get('/')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('stats.communes', 1));
    }
}
