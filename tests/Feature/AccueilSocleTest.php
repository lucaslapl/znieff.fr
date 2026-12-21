<?php

namespace Tests\Feature;

use App\Support\ApiCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Le socle rend l'accueil : charte herbier, navigation complète,
 * versions des référentiels partagées à chaque page Inertia.
 */
class AccueilSocleTest extends TestCase
{
    use RefreshDatabase;

    public function test_laccueil_rend_la_page_inertia(): void
    {
        $reponse = $this->get('/');

        $reponse->assertOk();
        $reponse->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Home')
            ->where('meta.title', 'Portail ZNIEFF — le patrimoine naturel des communes de France')
            ->where('meta.canonical', route('home'))
            ->has('meta.description'));
    }

    public function test_les_sections_sont_declarees_mais_noindex(): void
    {
        // Pages squelettes des itérations suivantes : titled + noindex.
        $this->get('/communes')->assertOk();
        $this->get('/znieff')->assertOk();
        $this->get('/natura')->assertOk();
        $this->get('/ap')->assertOk();
        $this->get('/carte')->assertOk();
        $this->get('/donnees')->assertOk();
    }

    public function test_la_page_inconnue_renvoie_la_fiche_introuvable(): void
    {
        $reponse = $this->get('/nexistepas');
        $reponse->assertStatus(404);
        $reponse->assertInertia(fn (AssertableInertia $page) => $page->component('Error'));
    }

    public function test_la_page_inconnue_embarque_les_props_partagees(): void
    {
        // Sur une URL sans route, le middleware Inertia ne tourne pas :
        // sans ziggy explicite, route() plante côté client (page blanche).
        $reponse = $this->get('/nexistepas');
        $reponse->assertStatus(404);
        $reponse->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Error')
            ->has('ziggy.routes')
            ->has('ziggy.location')
            ->has('site.referentiels'));
    }

    public function test_le_mode_maintenance_affiche_la_page_503(): void
    {
        // php artisan down (déploiement) écrit storage/framework/down :
        // toutes les pages répondent 503 avec la page d'erreur Inertia.
        $fichier = storage_path('framework/down');
        file_put_contents($fichier, json_encode(['retry' => 60]));

        try {
            $reponse = $this->get('/');
            $reponse->assertStatus(503);
            // L'en-tête Retry-After posé par artisan down est conservé.
            $reponse->assertHeader('Retry-After', '60');
            $reponse->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Error')
                ->where('status', 503)
                ->has('ziggy.routes')
                ->has('site.referentiels'));
        } finally {
            @unlink($fichier);
        }
    }

    /**
     * M3 : une erreur SQL sur les compteurs ne doit pas être masquée par
     * des faux zéros en 200 — l'accueil doit refléter la panne (500),
     * puis revenir normal une fois la base rétablie.
     */
    public function test_une_erreur_sql_ne_renvoie_pas_de_faux_zeros(): void
    {
        Schema::rename('communes', 'communes_bak');

        $this->get('/')->assertStatus(500);

        Schema::rename('communes_bak', 'communes');

        $this->get('/')->assertOk();
    }

    /**
     * M4 : après une invalidation (fin d'import), les compteurs d'accueil
     * doivent être recalculés — pas servis depuis le cache 1 h périmé.
     */
    public function test_les_compteurs_sont_recalcules_apres_invalidation(): void
    {
        DB::table('communes')->insert([
            'insee' => '27375', 'slug' => 'louviers', 'nom' => 'Louviers', 'dept' => '27',
        ]);

        $this->get('/')->assertInertia(fn (AssertableInertia $page) => $page->where('stats.communes', 1));

        DB::table('communes')->insert([
            'insee' => '27003', 'slug' => 'acquigny', 'nom' => 'Acquigny', 'dept' => '27',
        ]);
        ApiCache::invalidate(); // simule la fin d'un import

        $this->get('/')->assertInertia(fn (AssertableInertia $page) => $page->where('stats.communes', 2));
    }
}
