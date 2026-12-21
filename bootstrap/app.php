<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Support\Referentiels;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tighten\Ziggy\Ziggy;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Derrière un reverse proxy TLS (nginx, Plesk…) : TRUSTED_PROXIES
        // liste les adresses du frontal (IPs ou CIDRs) ou « * » quand l'IP
        // du frontal n'est pas publiée (hébergement mutualisé : compromis
        // assumé). Sans confiance accordée, request()->getScheme() reste
        // « http » et tout ce qui dérive de url('/') — sitemap, canonicals —
        // est généré en http://.
        $proxies = trim((string) env('TRUSTED_PROXIES', ''));
        if ($proxies !== '') {
            $middleware->trustProxies(at: $proxies);
        }

        $middleware->web(append: [
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // RGPD (M16) : une erreur de validation redirige avec l'input
        // flashé (withInput) — or le driver de session par défaut est
        // « database » : nom, e-mail, objet et message des formulaires
        // publics /contact et /avis atterriraient dans la table
        // `sessions`, alors que la politique de confidentialité promet
        // « aucune donnée conservée ». Ces champs ne sont jamais flashés ;
        // les pages Vue (useForm Inertia) conservent la saisie côté client
        // et ne lisent de toute façon pas l'old input. Seuls ces deux
        // formulaires POST existent dans l'application.
        $exceptions->dontFlash(['nom', 'email', 'objet', 'message']);

        // Les routes /api/* rendent toujours du JSON (404, 429…), même
        // sans en-tête Accept: application/json.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request, Throwable $e): bool => $request->is('api/*') || $request->expectsJson()
        );

        // Pages d'erreur personnalisées (Inertia Error.vue) pour les
        // visites directes ; les navigations Inertia (XHR) et l'API
        // rendent Error.vue côté client / du JSON côté serveur.
        $exceptions->render(function (Throwable $e, Request $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return null;
            }

            // La ValidationException a son propre traitement par Laravel
            // (redirection avec erreurs flashées pour une requête navigateur,
            // 422 JSON sinon) : hors debug, ne pas la transformer en page
            // d'erreur 500 — sinon tout formulaire soumis avec un champ
            // invalide (contact, avis…) affiche une 500 en production.
            if ($e instanceof ValidationException) {
                return null;
            }

            $status = $e instanceof HttpExceptionInterface
                ? $e->getStatusCode()
                : 500;

            if (! in_array($status, [403, 404, 419, 429, 500, 503], true)) {
                return null;
            }

            if ($status === 500 && config('app.debug')) {
                return null;
            }

            // Sur une URL sans route, le middleware HandleInertiaRequests
            // n'a pas tourné (le routeur lève le 404 avant les middlewares
            // de groupe) : les props partagées (ziggy, site…) manquent et
            // route() planterait côté client dans le Layout (page blanche).
            // On les repasse donc explicitement au rendu de la page d'erreur.
            $reponse = Inertia::render('Error', [
                'site' => [
                    'name' => config('app.name'),
                    'referentiels' => Referentiels::versions(),
                ],
                'ziggy' => array_merge((new Ziggy)->toArray(), ['location' => $request->url()]),
                'status' => $status,
                'url' => $request->url(),
            ])
                ->toResponse($request)
                ->setStatusCode($status);

            // Le mode maintenance (php artisan down --retry=…) pose un
            // en-tête Retry-After sur l'exception : on le conserve.
            if ($e instanceof HttpExceptionInterface) {
                $reponse->headers->add($e->getHeaders());
            }

            return $reponse;
        });
    })->create();
