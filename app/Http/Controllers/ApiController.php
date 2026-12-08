<?php

namespace App\Http\Controllers;

use App\Support\Chapeaux;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Page descriptive « API publique » (/api) : présentation de l'API v1,
 * conditions de réutilisation INPN/MNHN (jamais Licence Ouverte 2.0) et
 * renvoi vers la documentation interactive (/api/doc, générée par Scribe).
 * Le chemin /api/v1/* est géré par routes/api.php.
 */
class ApiController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Api/Index', [
            'meta' => [
                'title' => 'API publique & conditions d’utilisation',
                'description' => Chapeaux::meta(
                    'API publique v1 du Portail ZNIEFF en lecture seule : communes, ZNIEFF, sites Natura 2000, aires protégées, espèces et habitats. Données INPN · MNHN rediffusées sous leurs conditions de réutilisation — documentation OpenAPI sur /api/doc.'
                ),
                'canonical' => route('api-publique'),
            ],
        ]);
    }
}
