<?php

namespace App\Support;

use App\Models\ReferentielImport;
use Illuminate\Support\Facades\Cache;

/**
 * Versions datées des référentiels importés (table referentiel_imports),
 * affichées en pied de page, sur la page /donnees et dans les réponses de
 * l'API publique v1 (attribution INPN/MNHN + version de la base sur chaque
 * réponse). Repli : versions configurées, affichées même sans base peuplée.
 * Une seule source de vérité, mise en cache 1 h (clé partagée pied de page
 * et API).
 */
final class Referentiels
{
    /**
     * @return array<string, array{version: string, importe_le: ?string, nb_entites: ?int}>
     */
    public static function versions(): array
    {
        $configuees = (array) config('portail.inpn.versions');

        return Cache::remember(ApiCache::REFERENTIELS_KEY, 3600, function () use ($configuees) {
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
