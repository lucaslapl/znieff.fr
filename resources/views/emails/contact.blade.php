<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>{{ $donnees['objet'] }}</title>
</head>
<body style="font-family: Arial, Helvetica, sans-serif; color: #1f2a1f; line-height: 1.5;">
    <p><strong>Nouveau message depuis le formulaire de contact du Portail ZNIEFF</strong> (znieff.fr/contact) :</p>

    <p>
        <strong>Nom :</strong> {{ $donnees['nom'] }}<br>
        <strong>E-mail :</strong> {{ $donnees['email'] }}<br>
        <strong>Objet :</strong> {{ $donnees['objet'] }}
    </p>

    <hr>

    <p style="white-space: pre-wrap;">{{ $donnees['message'] }}</p>

    <hr>

    <p style="font-size: 0.85em; color: #666;">
        Message transmis sans être enregistré par le site (formulaire conforme RGPD :
        consentement explicite, aucune donnée conservée en base). Répondre directement
        à ce courriel pour répondre à l'expéditeur.
    </p>
</body>
</html>
