<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validation du formulaire de contact (RGPD) :
 *
 * - consentement explicite obligatoire (case cochée, règle « accepted ») ;
 * - champ « société » en pot de miel (honeypot) : jamais rempli par un
 *   humain, rejeté s'il l'est (bots) ;
 * - rien n'est conservé en base : le message n'est transmis que par
 *   courriel à l'éditeur (voir config portail.contact).
 */
class ContactRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'nom' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
            'objet' => ['required', 'string', 'max:150'],
            'message' => ['required', 'string', 'min:10', 'max:'.(int) config('portail.contact.message_max', 5000)],
            'consentement' => ['accepted'],
            // Honeypot : doit être absent ou vide.
            'societe' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'nom.required' => 'Merci d\'indiquer votre nom.',
            'nom.max' => 'Le nom ne doit pas dépasser 100 caractères.',
            'email.required' => 'Merci d\'indiquer votre adresse e-mail (elle servira uniquement à vous répondre).',
            'email.email' => 'Cette adresse e-mail ne semble pas valide.',
            'email.max' => 'L\'adresse e-mail ne doit pas dépasser 255 caractères.',
            'objet.required' => 'Merci d\'indiquer l\'objet de votre message.',
            'objet.max' => 'L\'objet ne doit pas dépasser 150 caractères.',
            'message.required' => 'Merci d\'écrire votre message.',
            'message.min' => 'Votre message est un peu court (10 caractères minimum).',
            'message.max' => 'Votre message dépasse la longueur maximale autorisée (:max caractères).',
            'consentement.accepted' => 'Merci de cocher la case de consentement pour envoyer votre message (RGPD).',
            'societe.prohibited' => 'Requête invalide.',
        ];
    }

    /**
     * Données nettoyées transmises au mailable (jamais le honeypot).
     *
     * @return array{nom: string, email: string, objet: string, message: string}
     */
    public function donneesContact(): array
    {
        $v = $this->validated();

        return [
            'nom' => trim((string) $v['nom']),
            'email' => trim((string) $v['email']),
            'objet' => trim((string) $v['objet']),
            'message' => trim((string) $v['message']),
        ];
    }
}
