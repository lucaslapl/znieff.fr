<?php

namespace App\Http\Controllers;

use App\Support\Chapeaux;
use Inertia\Inertia;
use Inertia\Response;

/**
 * FAQ publique : présentation du portail, glossaire des termes
 * techniques (ZNIEFF, Natura 2000, ABC…) et questions pratiques.
 * Le contenu rédactionnel vit dans la page Vue (Faq/Index.vue),
 * éditable indépendamment du code.
 */
class FaqController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Faq/Index', [
            'meta' => [
                'title' => 'FAQ — questions fréquentes',
                'description' => Chapeaux::meta(
                    'FAQ du Portail ZNIEFF : qu\'est-ce qu\'une ZNIEFF, un site Natura 2000, un ABC ? D\'où viennent les données INPN/MNHN, quelles sont les licences, pourquoi certaines espèces sont masquées.',
                ),
                'canonical' => route('faq.index'),
            ],
        ]);
    }
}
