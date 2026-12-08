<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Message reçu via le formulaire de contact (/contact) — transmis tel
 * quel par courriel à l'éditeur (config portail.contact.email), avec
 * l'expéditeur en « répondre à » pour faciliter la réponse. Rien
 * n'est stocké en base (RGPD : voir la politique de confidentialité).
 */
class ContactMessage extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array{nom: string, email: string, objet: string, message: string}  $donnees
     */
    public function __construct(
        public readonly array $donnees,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            to: [new Address(
                (string) config('portail.contact.email', 'contact@lucaslaplanche.fr'),
                (string) config('app.name', 'Portail ZNIEFF'),
            )],
            replyTo: [new Address($this->donnees['email'], $this->donnees['nom'])],
            subject: config('portail.contact.objet_prefixe', 'Contact Portail ZNIEFF').' - '.$this->donnees['objet'],
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.contact',
            text: 'emails.contact-text',
        );
    }
}
