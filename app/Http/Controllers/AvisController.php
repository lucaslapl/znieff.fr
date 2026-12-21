<?php

namespace App\Http\Controllers;

use App\Http\Requests\AvisRequest;
use App\Mail\AvisMessage;
use App\Support\Chapeaux;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Formulaire d'avis public (/avis) : suggestion, bug, donnée à signaler…
 * L'avis peut être ANONYME (e-mail facultatif, uniquement pour répondre).
 * Le message est transmis par courriel à l'éditeur (config portail.avis.email,
 * objet « Avis Portail ZNIEFF - {type} »), avec l'e-mail de l'expéditeur en
 * « répondre à » quand il est renseigné. RGPD : consentement explicite requis,
 * honeypot anti-spam, aucune donnée conservée en base — seule la session
 * transporte le message de confirmation. La route POST est throttlée.
 */
class AvisController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Avis/Index', [
            'meta' => [
                'title' => 'Donnez votre avis',
                'description' => Chapeaux::meta(
                    'Une idée pour améliorer le Portail ZNIEFF, un bug, une donnée à signaler ? Donnez votre avis — anonymement si vous le souhaitez. Formulaire conforme RGPD, aucune donnée conservée.',
                ),
                'canonical' => route('avis.index'),
            ],
            'typesAvis' => AvisRequest::TYPES,
        ]);
    }

    public function store(AvisRequest $request): RedirectResponse
    {
        // Un échec d'envoi (SMTP injoignable, mauvaise config serveur…)
        // ne doit jamais produire une 500 pour le visiteur : on logue
        // l'exception et on renvoie le formulaire avec un message d'erreur.
        try {
            Mail::send(new AvisMessage($request->donneesAvis()));
        } catch (\Throwable $e) {
            // RGPD (M16) : jamais l'e-mail du visiteur dans les logs (ils
            // sont conservés) ; le type d'avis est une énumération, sans
            // donnée personnelle.
            Log::error('Formulaire d\'avis : échec de l\'envoi du courriel.', [
                'exception' => $e,
                'type' => $request->donneesAvis()['type'],
            ]);

            return redirect()
                ->route('avis.index')
                ->with('flash.erreur', 'Une erreur est survenue lors de l\'envoi de votre avis (problème de serveur de courriel). Merci de réessayer dans quelques minutes.');
        }

        // Envoi réussi : retour à l'accueil avec la confirmation en flash.
        return redirect()
            ->route('home')
            ->with('flash.avis', 'Merci pour votre avis ! Il a bien été transmis à l\'éditeur du site'.($request->donneesAvis()['email'] ? ' — vous recevrez une réponse à l\'adresse indiquée' : '').'.');
    }
}
