<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validation du formulaire d'avis (/avis) — RGPD, anonymat possible :
 *
 * - type d'avis obligatoire (suggestion, bug, donnée, autre) ;
 * - message obligatoire (min 10 caractères) ;
 * - e-mail FACULTATIF : l'avis peut être anonyme ; l'e-mail ne sert que
 *   si l'utilisateur souhaite recevoir une réponse ;
 * - consentement explicite obligatoire (case cochée, règle « accepted ») ;
 * - champ « société » en pot de miel (honeypot) : jamais rempli par un
 *   humain, rejeté s'il l'est (bots) ;
 * - rien n'est conservé en base : l'avis n'est transmis que par
 *   courriel à l'éditeur (voir config portail.avis).
 */
class AvisRequest extends FormRequest
{
    public const TYPES = ['suggestion', 'bug', 'donnee', 'autre'];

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
            'type' => ['required', 'string', Rule::in(self::TYPES)],
            'message' => ['required', 'string', 'min:10', 'max:'.(int) config('portail.avis.message_max', 5000)],
            'email' => ['nullable', 'string', 'email:rfc', 'max:255'],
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
            'type.required' => 'Merci de choisir le type de votre avis.',
            'type.in' => 'Le type d\'avis n\'est pas reconnu.',
            'message.required' => 'Merci d\'écrire votre avis.',
            'message.min' => 'Votre avis est un peu court (10 caractères minimum).',
            'message.max' => 'Votre avis dépasse la longueur maximale autorisée (:max caractères).',
            'email.email' => 'Cette adresse e-mail ne semble pas valide.',
            'email.max' => 'L\'adresse e-mail ne doit pas dépasser 255 caractères.',
            'consentement.accepted' => 'Merci de cocher la case de consentement pour envoyer votre avis (RGPD).',
            'societe.prohibited' => 'Requête invalide.',
        ];
    }

    /**
     * Données nettoyées transmises au mailable (jamais le honeypot).
     *
     * @return array{type: string, message: string, email: ?string}
     */
    public function donneesAvis(): array
    {
        $v = $this->validated();
        $email = trim((string) ($v['email'] ?? ''));

        return [
            'type' => (string) $v['type'],
            'message' => trim((string) $v['message']),
            'email' => $email !== '' ? $email : null,
        ];
    }
}
