<?php

namespace App\Http\Middleware;

use App\Models\ReferentielImport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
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
                // (rafraîchies annuellement — cache 1 heure).
                'referentiels' => $this->referentiels(),
            ],
            // Configuration Ziggy partagée : les composants rendus côté
            // serveur (SSR) comme client appellent route() avec cette
            // configuration — plus besoin du script @routes en inline
            // dans le gabarit (sobriété : un seul exemplaire des routes).
            'ziggy' => function () use ($request): array {
                return array_merge((new Ziggy)->toArray(), ['location' => $request->url()]);
            },
            // Messages flash (ex. confirmation d'envoi du formulaire de
            // contact) — consommés à l'affichage, jamais persistés.
            'flash' => [
                'contact' => $request->session()->get('flash.contact'),
                'erreur' => $request->session()->get('flash.erreur'),
            ],
        ];
    }

    /**
     * Versions datées des référentiels importés (repli : versions
     * configurées, affichées même sans base peuplée).
     *
     * @return array<string, array{version: string, importe_le: ?string, nb_entites: ?int}>
     */
    private function referentiels(): array
    {
        $configuees = (array) config('portail.inpn.versions');

        return Cache::remember('portail:referentiels', 3600, function () use ($configuees) {
            try {
                $lignes = ReferentielImport::query()->get()->keyBy('source');
            } catch (\Throwable) {
                $lignes = collect();
            }

            $versions = [];
            foreach ($configuees as $source => $libelle) {
                $ligne = $lignes->get($source);
                $versions[$source] = [
                    'version' => (string) ($ligne?->version_source ?: $libelle),
                    'importe_le' => $ligne?->importe_le?->toDateString(),
                    'nb_entites' => $ligne?->nb_entites,
                ];
            }

            return $versions;
        });
    }
}
