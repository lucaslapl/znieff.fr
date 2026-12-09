<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Client de l'API publique de data.gouv.fr : métadonnées des jeux de
 * données INPN (ressources + last_modified + checksum « analysis: »).
 * Sert UNIQUEMENT à détecter les mises à jour (portail:check-inpn-
 * updates) — les données brutes restent importées depuis le dossier
 * local INPN (bind mount), jamais téléchargées ici.
 */
class DatagouvClient
{
    /**
     * Métadonnées d'un jeu de données data.gouv.fr, ou null si l'API est
     * indisponible (le portail continue alors sans détection).
     *
     * @return array{modified: ?string, resources: array<int, array{id: string, title: string, url: string, last_modified: ?string, checksum: ?string}>}|null
     */
    public function dataset(string $slug): ?array
    {
        $url = rtrim((string) config('portail.datagouv.api'), '/').'/datasets/'.$slug.'/';

        $reponse = Http::timeout(30)
            ->connectTimeout(10)
            ->acceptJson()
            ->retry(2, 200, throw: false)
            ->get($url);

        if ($reponse->failed()) {
            Log::warning('data.gouv.fr indisponible (détection des mises à jour INPN ignorée).', [
                'slug' => $slug,
                'status' => $reponse->status(),
            ]);

            return null;
        }

        $json = $reponse->json();
        if (! is_array($json)) {
            return null;
        }

        $resources = [];
        foreach (($json['resources'] ?? []) as $r) {
            if (! is_array($r) || empty($r['id'])) {
                continue;
            }
            $extras = is_array($r['extras'] ?? null) ? $r['extras'] : [];
            $resources[] = [
                'id' => (string) $r['id'],
                'title' => (string) ($r['title'] ?? ''),
                'url' => (string) ($r['url'] ?? ''),
                'last_modified' => isset($r['last_modified']) ? (string) $r['last_modified'] : null,
                'checksum' => isset($extras['analysis:checksum']) ? (string) $extras['analysis:checksum'] : null,
            ];
        }

        return [
            'modified' => isset($json['modified']) ? (string) $json['modified'] : null,
            'resources' => $resources,
        ];
    }
}
