<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * La FAQ rend sa page Inertia (contenu rédactionnel dans la page Vue).
 */
class FaqTest extends TestCase
{
    use RefreshDatabase;

    public function test_la_faq_rend_la_page_inertia(): void
    {
        $reponse = $this->get('/faq');

        $reponse->assertOk();
        $reponse->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Faq/Index')
            ->where('meta.title', 'FAQ — questions fréquentes')
            ->where('meta.canonical', route('faq.index'))
            ->has('meta.description'));
    }
}
