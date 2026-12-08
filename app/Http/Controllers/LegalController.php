<?php

namespace App\Http\Controllers;

use App\Support\Chapeaux;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Pages légales (mentions légales, politique de confidentialité) —
 * sur le modèle de l'Observatoire des ABC, adapté à un portail en
 * lecture seule : pas de compte, pas de contribution. Seul le
 * formulaire de contact (/contact) échange des données personnelles,
 * sur consentement explicite et sans conservation en base. La mesure
 * d'audience anonyme (Matomo autohébergé) est décrite côté données
 * personnelles.
 */
class LegalController extends Controller
{
    public function mentionsLegales(): Response
    {
        return Inertia::render('Legal/MentionsLegales', [
            'meta' => [
                'title' => 'Mentions légales',
                'description' => Chapeaux::meta(
                    'Mentions légales du Portail ZNIEFF : éditeur, hébergement, données INPN/MNHN rediffusées sous leurs licences, code source AGPL-3.0.',
                ),
                'canonical' => route('legal.mentions'),
            ],
        ]);
    }

    public function confidentialite(): Response
    {
        return Inertia::render('Legal/Confidentialite', [
            'meta' => [
                'title' => 'Politique de confidentialité',
                'description' => Chapeaux::meta(
                    'Politique de confidentialité du Portail ZNIEFF : aucune donnée personnelle collectée, mesure d\'audience anonyme Matomo autohébergé, cookies techniques.',
                ),
                'canonical' => route('legal.confidentialite'),
            ],
        ]);
    }
}
