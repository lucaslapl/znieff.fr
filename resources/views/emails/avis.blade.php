<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>Avis — {{ \App\Mail\AvisMessage::LIBELLES_TYPES[$donnees['type']] ?? $donnees['type'] }}</title>
</head>
<body style="font-family: Arial, Helvetica, sans-serif; color: #1f2a1f; line-height: 1.5;">
    <p><strong>Nouvel avis depuis le Portail ZNIEFF</strong> (znieff.fr/avis) :</p>

    <p>
        <strong>Type :</strong> {{ \App\Mail\AvisMessage::LIBELLES_TYPES[$donnees['type']] ?? $donnees['type'] }}<br>
        <strong>E-mail :</strong> {{ $donnees['email'] ?? '— (avis anonyme)' }}
    </p>

    <hr>

    <p style="white-space: pre-wrap;">{{ $donnees['message'] }}</p>

    <hr>

    <p style="font-size: 0.85em; color: #666;">
        Avis transmis sans être enregistré par le site (formulaire conforme RGPD :
        consentement explicite, aucune donnée conservée en base).
        @if($donnees['email']) Répondre directement à ce courriel pour répondre à l'expéditeur. @endif
    </p>
</body>
</html>
