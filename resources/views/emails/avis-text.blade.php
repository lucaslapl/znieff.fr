Nouvel avis depuis le Portail ZNIEFF (znieff.fr/avis) :

Type : {{ \App\Mail\AvisMessage::LIBELLES_TYPES[$donnees['type']] ?? $donnees['type'] }}
E-mail : {{ $donnees['email'] ?? '— (avis anonyme)' }}

---

{{ $donnees['message'] }}

---
Avis transmis sans être enregistré par le site (formulaire conforme RGPD :
consentement explicite, aucune donnée conservée en base).
@if($donnees['email']) Répondre directement à ce courriel pour répondre à l'expéditeur. @endif
