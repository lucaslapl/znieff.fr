<?php

namespace App\Http\Controllers;

use App\Http\Requests\ContactRequest;
use App\Mail\ContactMessage;
use App\Support\Chapeaux;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Mail;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Formulaire de contact public (/contact) : le message est transmis
 * par courriel à l'éditeur (config portail.contact.email, objet
 * « Contact Portail ZNIEFF - {objet} ») avec l'expéditeur en
 * « répondre à ». RGPD : consentement explicite requis, honeypot
 * anti-spam, aucune donnée conservée en base — seule la session
 * transporte le message de confirmation. La route POST est throttlée.
 */
class ContactController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Contact/Index', [
            'meta' => [
                'title' => 'Contact',
                'description' => Chapeaux::meta(
                    'Contactez l\'éditeur du Portail ZNIEFF : question sur une fiche, une donnée INPN/MNHN, une erreur ou une demande RGPD. Formulaire conforme RGPD, aucune donnée conservée.',
                ),
                'canonical' => route('contact.index'),
            ],
        ]);
    }

    public function store(ContactRequest $request): RedirectResponse
    {
        Mail::send(new ContactMessage($request->donneesContact()));

        return redirect()
            ->route('contact.index')
            ->with('flash.contact', 'Merci ! Votre message a bien été envoyé — vous recevrez une réponse à l\'adresse indiquée.');
    }
}
