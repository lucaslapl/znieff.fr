<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Cache applicatif des réponses de l'API publique v1.
 *
 * Chaque réponse GET est mise en cache en entier, sous une clé dérivée de
 * la méthode + route + query string normalisée, préfixée par un « epoch ».
 * Toute mise à jour des données (import INPN, rafraîchissement des
 * communes) incrémente l'epoch : les clés de l'epoch précédent deviennent
 * inaccessibles et expirent seules après le TTL (1 h). Cela évite de
 * dépendre des tags de cache, indisponibles sur file/database.
 */
class ApiCache
{
    private const EPOCH_KEY = 'portail:apiv1:epoch';

    /** Clé du cache des compteurs d'accueil (HomeController et StatsController API). */
    public const STATS_KEY = 'portail:accueil:stats';

    /** Clé du cache des versions de référentiels (pied de page, page /donnees, meta API). */
    public const REFERENTIELS_KEY = 'portail:referentiels';

    /** Clé du cache des chiffres de la page pilier /carte (CarteController::chiffres). */
    public const CARTE_CHIFFRES_KEY = 'portail:carte:chiffres';

    public static function epoch(): int
    {
        return (int) Cache::get(self::EPOCH_KEY, 0);
    }

    /**
     * Clé de cache d'une requête GET : epoch + host + méthode + chemin +
     * query string triée (l'ordre des paramètres ne doit pas multiplier
     * les clés). Le host fait partie de la clé : les corps contiennent
     * des URLs absolues générées par route() — une réponse mise en cache
     * pour znieff.fr ne doit jamais être servie sur www.znieff.fr.
     * La méthode fait partie de la clé : un HEAD ne doit jamais
     * partager l'entrée d'un GET.
     */
    public static function key(Request $request): string
    {
        $params = $request->query();
        ksort($params);

        return 'portail:apiv1:'.self::epoch().':'
            .md5($request->getHost().' '.$request->getMethod().' '.$request->getPathInfo().'?'.http_build_query($params));
    }

    /**
     * Invalide tout le cache de réponses : import INPN, rafraîchissement
     * du référentiel communal, import SQL de déploiement.
     */
    public static function invalidate(): void
    {
        Cache::forever(self::EPOCH_KEY, self::epoch() + 1);

        // M4 : l'epoch ne préfixe que les réponses API v1. Les compteurs
        // d'accueil et les versions des référentiels ont leurs propres
        // clés à TTL 1 h — les vider explicitement, sinon ils resteraient
        // obsolètes jusqu'à 1 h après chaque import/déploiement.
        Cache::forget(self::STATS_KEY);
        Cache::forget(self::REFERENTIELS_KEY);
        Cache::forget(self::CARTE_CHIFFRES_KEY);
    }
}
