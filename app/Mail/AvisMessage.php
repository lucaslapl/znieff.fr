<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Avis reçu via le formulaire /avis — transmis tel quel par courriel
 * à l'éditeur (config portail.avis.email). L'avis peut être anonyme :
 * l'e-mail de l'expéditeur n'est mis en « répondre à » que s'il a été
 * renseigné (il ne sert qu'à pouvoir répondre). Rien n'est stocké en
 * base (RGPD : voir la politique de confidentialité).
 */
class AvisMessage extends Mailable
{
    use Queueable, SerializesModels;

    public const LIBELLES_TYPES = [
        'suggestion' => 'Suggestion',
        'bug' => 'Bug / problème technique',
        'donnee' => 'Donnée à signaler',
        'autre' => 'Autre',
    ];

    /**
     * @param  array{type: string, message: string, email: ?string}  $donnees
     */
    public function __construct(
        public readonly array $donnees,
    ) {}

    public function envelope(): Envelope
    {
        $type = self::LIBELLES_TYPES[$this->donnees['type']] ?? $this->donnees['type'];

        $replyTo = $this->donnees['email']
            ? [new Address($this->donnees['email'])]
            : [];

        return new Envelope(
            to: [new Address(
                (string) config('portail.avis.email', 'contact@lucaslaplanche.fr'),
                (string) config('app.name', 'Portail ZNIEFF'),
            )],
            replyTo: $replyTo,
            subject: config('portail.avis.objet_prefixe', 'Avis Portail ZNIEFF').' - '.$type,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.avis',
            text: 'emails.avis-text',
        );
    }
}
