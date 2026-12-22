<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Ssr\Gateway;
use Inertia\Ssr\Response as SsrResponse;
use Tests\Concerns\SemeFiches;
use Tests\TestCase;

/**
 * Non-régression « double <title> » (bug constaté en production sur
 * toutes les pages) : le gabarit app.blade.php émettait le <title> du
 * head SSR (@inertiaHead) PUIS son fallback statique
 * <title inertia>{{ config('app.name') }}</title> dans tous les cas —
 * deux balises <title> dans le HTML servi, les moteurs lisant la
 * première (le title de la page était donc doublé d'un title générique).
 * Désormais le fallback n'est émis QUE si le SSR n'a rendu aucun head.
 */
class SsrHeadTitleTest extends TestCase
{
    use RefreshDatabase;
    use SemeFiches;

    protected function setUp(): void
    {
        parent::setUp();
        $this->semeFiches();
    }

    public function test_ssr_actif_un_seul_title_le_head_ssr_fait_foi(): void
    {
        // Gateway SSR simulé : le vrai service de rendu renvoie un head
        // contenant le <title> de la page (porté par le Layout Inertia).
        $this->app->bind(Gateway::class, function () {
            return new class implements Gateway
            {
                public function dispatch(array $page): SsrResponse
                {
                    return new SsrResponse(
                        '<title inertia>Titre rendu par le SSR</title>',
                        '<div id="app" data-page="{}"></div>',
                    );
                }
            };
        });

        $html = (string) $this->get('/carte')->getContent();

        $this->assertSame(1, substr_count($html, '<title'), 'Un seul <title> dans le HTML quand le SSR rend le head.');
        $this->assertStringContainsString('<title inertia>Titre rendu par le SSR</title>', $html);
        $this->assertStringNotContainsString('<title inertia>'.config('app.name').'</title>', $html);
    }

    public function test_ssr_indisponible_le_fallback_title_est_emis_une_seule_fois(): void
    {
        // SSR désactivé en test (INERTIA_SSR_ENABLED absent) : le gateway
        // renvoie null → le fallback du gabarit doit être présent, une fois.
        $html = (string) $this->get('/carte')->getContent();

        $this->assertSame(1, substr_count($html, '<title'));
        $this->assertStringContainsString('<title inertia>'.config('app.name').'</title>', $html);
    }

    /**
     * Le correctif vit dans le gabarit racine : il vaut pour toutes les
     * pages, pas seulement /carte (spot-check de l'accueil).
     */
    public function test_ssr_actif_un_seul_title_sur_les_autres_pages_aussi(): void
    {
        $this->app->bind(Gateway::class, function () {
            return new class implements Gateway
            {
                public function dispatch(array $page): SsrResponse
                {
                    return new SsrResponse(
                        '<title inertia>Accueil rendu par le SSR</title>',
                        '<div id="app" data-page="{}"></div>',
                    );
                }
            };
        });

        $html = (string) $this->get('/')->getContent();

        $this->assertSame(1, substr_count($html, '<title'));
        $this->assertStringContainsString('<title inertia>Accueil rendu par le SSR</title>', $html);
    }
}
