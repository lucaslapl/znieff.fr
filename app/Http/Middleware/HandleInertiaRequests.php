<?php

namespace App\Http\Middleware;

use App\Support\Referentiels;
use Illuminate\Http\Request;
use Inertia\Middleware;
use Tighten\Ziggy\Ziggy;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'site' => [
                'name' => config('app.name'),
                // Versions des référentiels, affichées en pied de page
                // (rafraîchies annuellement — cache 1 heure, partagé avec
                // les réponses de l'API v1 via App\Support\Referentiels).
                'referentiels' => Referentiels::versions(),
            ],
            // Configuration Ziggy partagée : les composants rendus côté
            // serveur (SSR) comme client appellent route() avec cette
            // configuration — plus besoin du script @routes en inline
            // dans le gabarit (sobriété : un seul exemplaire des routes).
            'ziggy' => function () use ($request): array {
                return array_merge((new Ziggy)->toArray(), ['location' => $request->url()]);
            },
            // Messages flash (ex. confirmation d'envoi du formulaire de
            // contact ou d'avis) — consommés à l'affichage, jamais persistés.
            'flash' => [
                'contact' => $request->session()->get('flash.contact'),
                'avis' => $request->session()->get('flash.avis'),
                'erreur' => $request->session()->get('flash.erreur'),
            ],
        ];
    }
}
