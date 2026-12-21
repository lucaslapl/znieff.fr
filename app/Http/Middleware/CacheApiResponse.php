<?php

namespace App\Http\Middleware;

use App\Support\ApiCache;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cache applicatif des réponses GET de l'API v1 : chaque réponse est mise
 * en cache en entier (statut, type, corps) pendant 1 h, clé = méthode +
 * route + query string. Un hit est servi sans requête SQL ni sérialisation
 * JSON — indispensable sur l'hébergement mutualisé (même stack que
 * l'Observatoire des ABC, qui tourne déjà avec ce middleware en prod).
 *
 * Toutes les réponses portent un ETag (SHA-256 du corps, stable tant que
 * les données ne changent pas) et Cache-Control ; un If-None-Match
 * correspondant répond 304 sans corps.
 *
 * Seul GET est mis en cache : un HEAD est routé comme un GET mais Symfony
 * vide son corps dans Router::toResponse (Response::prepare, RFC 2616
 * § 14.13) AVANT que ce middleware ne le voie — le mettre en cache
 * empoisonnerait l'entrée du GET avec un corps vide et un ETag erroné.
 * Un HEAD ne lit donc ni n'écrit jamais ce cache.
 */
class CacheApiResponse
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // m5 : HEAD reçoit ETag + Cache-Control (mêmes en-têtes que le GET
        // correspondant) mais n'est ni lu ni écrit dans le cache — Symfony
        // vide son corps avant ce middleware, le stocker empoisonnerait
        // l'entrée du GET.
        if ($request->isMethod('HEAD')) {
            $response = $next($request);
            $ttl = (int) config('portail.api.cache_ttl', 3600);
            $response->setEtag('"'.hash('sha256', (string) $response->getContent()).'"');
            $response->headers->set('Cache-Control', 'public, max-age='.$ttl.', must-revalidate');

            return $response;
        }

        if (! $request->isMethod('GET')) {
            return $next($request);
        }

        $key = ApiCache::key($request);
        $cached = Cache::get($key);

        if (is_array($cached)) {
            $response = response($cached['content'], $cached['status'], [
                'Content-Type' => $cached['content_type'],
            ]);

            return $this->finalize($response, $request, $key, store: false);
        }

        return $this->finalize($next($request), $request, $key, store: true);
    }

    /**
     * Poser ETag + Cache-Control, répondre 304 sur If-None-Match, et
     * mettre en cache la réponse si elle vient d'être calculée.
     *
     * m5 : If-None-Match est évalué par Response::isNotModified() (gère
     * les listes d'ETags, les formes faibles W/"…" et « * »), plus par
     * une égalité stricte maison. Cache-Control porte must-revalidate :
     * après une invalidation d'epoch (import), navigateurs et proxies
     * revalident au lieu de servir une réponse périmée jusqu'à 1 h.
     *
     * Une réponse au corps vide n'est jamais stockée : un point d'entrée
     * de cette API renvoie toujours au moins {"data":[]} — un corps vide
     * signale un problème, on le sert sans le figer en cache.
     */
    private function finalize(Response $response, Request $request, string $key, bool $store): Response
    {
        $ttl = (int) config('portail.api.cache_ttl', 3600);
        $content = (string) $response->getContent();

        $etag = '"'.hash('sha256', $content).'"';

        $response->setEtag($etag);
        $response->headers->set('Cache-Control', 'public, max-age='.$ttl.', must-revalidate');

        if ($response->isNotModified($request)) {
            // 304 sans corps : jamais stocké (le cache ne contient que la
            // réponse complète, il reste tel quel pour les requêtes futures).
            $response->setContent('');
            $response->setStatusCode(304);

            return $response;
        }

        if ($store && $response->isSuccessful() && $content !== '') {
            Cache::put($key, [
                'status' => $response->getStatusCode(),
                'content_type' => $response->headers->get('Content-Type'),
                'content' => $content,
            ], $ttl);
        }

        return $response;
    }
}
