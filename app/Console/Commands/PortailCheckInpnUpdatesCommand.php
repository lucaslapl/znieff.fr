<?php

namespace App\Console\Commands;

use App\Models\ReferentielImport;
use App\Services\DatagouvClient;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Détection des mises à jour des jeux de données INPN publiés sur
 * data.gouv.fr (API publique : last_modified + checksum des ressources).
 *
 * L'état de référence est enregistré dans un JSON local
 * (portail.datagouv.fichier_etat) : au premier lancement, sans état
 * local, la référence est la date du dernier import (referentiel_imports)
 * — les ressources publiées depuis sont signalées « en attente » ;
 * --reset force une baseline sans aucun signalement. Les nouveautés détectées sont
 * affichées et journalisées (Log::warning) — l'import proprement dit
 * reste manuel : `portail:import-inpn --source=all` en local (un seul
 * import à la fois), puis export SQL déployé via Plesk (pas de shell
 * SSH en production).
 *
 * Planifiée chaque jour à 6 h (routes/console.php) ; en production Plesk,
 * appeler plutôt la commande directement par le cron système :
 *   /opt/plesk/php/8.4/bin/php artisan portail:check-inpn-updates
 */
class PortailCheckInpnUpdatesCommand extends Command
{
    protected $signature = 'portail:check-inpn-updates
        {--reset : réinitialise l\'état de référence (baseline, aucun signalement)}';

    protected $description = 'Détecte les mises à jour des jeux de données INPN sur data.gouv.fr (API publique)';

    public function handle(DatagouvClient $client): int
    {
        $fichier = (string) config('portail.datagouv.fichier_etat');
        $reset = (bool) $this->option('reset');

        $etat = [];
        if (! $reset && is_file($fichier)) {
            $lu = json_decode((string) file_get_contents($fichier), true);
            $etat = is_array($lu) ? $lu : [];
        }

        $nouvelEtat = $etat;
        $changements = [];
        $indisponibles = [];

        foreach ((array) config('portail.datagouv.datasets', []) as $source => $slug) {
            $dataset = $client->dataset((string) $slug);
            if ($dataset === null) {
                $indisponibles[] = $source;

                continue; // on garde l'ancien état pour cette source
            }

            // Premier lancement (ou --reset) sans état local : la référence
            // devient la date du DERNIER IMPORT de la source (referentiel_imports)
            // — les ressources publiées depuis sont signalées « en attente ».
            $avaitEtat = (bool) (! $reset && is_array($etat[$source]['resources'] ?? null));
            $avant = [];
            if ($avaitEtat) {
                foreach ($etat[$source]['resources'] as $id => $r) {
                    $avant[(string) $id] = is_array($r) ? $r : [];
                }
            }
            $dernierImport = $avaitEtat || $reset
                ? null
                : ReferentielImport::query()->where('source', $source)->value('importe_le');

            $apres = [];
            foreach ($dataset['resources'] as $r) {
                $apres[$r['id']] = [
                    'title' => $r['title'],
                    'url' => $r['url'],
                    'last_modified' => $r['last_modified'],
                    'checksum' => $r['checksum'],
                ];

                $ancien = $avant[$r['id']] ?? null;
                if ($avaitEtat) {
                    if ($ancien === null) {
                        $changements[] = ['source' => $source, 'type' => 'nouveau', 'r' => $r];
                    } elseif (($ancien['last_modified'] ?? null) !== $r['last_modified']
                        || ($ancien['checksum'] ?? null) !== $r['checksum']) {
                        $changements[] = ['source' => $source, 'type' => 'modifie', 'r' => $r];
                    }
                } elseif ($dernierImport instanceof Carbon
                    && $r['last_modified'] !== null
                    && Carbon::parse($r['last_modified'])->gt($dernierImport)) {
                    // Publié depuis le dernier import : en attente de réimport.
                    $changements[] = ['source' => $source, 'type' => 'modifie', 'r' => $r];
                }
            }

            if ($avaitEtat) {
                foreach ($avant as $id => $r) {
                    if (! isset($apres[$id])) {
                        $changements[] = ['source' => $source, 'type' => 'supprime', 'r' => array_merge(['id' => $id], $r)];
                    }
                }
            }

            $nouvelEtat[$source] = [
                'vu_le' => now()->toIso8601String(),
                'modified' => $dataset['modified'],
                'resources' => $apres,
            ];

            $this->line(sprintf('  %s (%s) : %d ressource(s) suivie(s).', $source, $slug, count($apres)));
        }

        if ($this->ecrireEtat($fichier, $nouvelEtat)) {
            $this->line('  État de référence enregistré : '.$fichier);
        } else {
            $this->error('  Impossible d\'écrire l\'état de référence : '.$fichier);

            return self::FAILURE;
        }

        if ($changements !== []) {
            $this->warn(sprintf('%d mise(s) à jour détectée(s) sur data.gouv.fr :', count($changements)));
            foreach ($changements as $c) {
                $this->line(sprintf(
                    '    [%s] %s %s — %s (%s)',
                    $c['source'],
                    $c['type'] === 'nouveau' ? '+' : ($c['type'] === 'modifie' ? '~' : '-'),
                    $c['r']['title'] !== '' ? $c['r']['title'] : $c['r']['id'],
                    $c['r']['url'] ?? '',
                    $c['r']['last_modified'] ?? 'date inconnue',
                ));
            }
            $this->warn('  Lancer en local : docker compose exec app php artisan portail:import-inpn --source=all (un seul import à la fois), puis portail:export-sql --driver=pgsql et déploiement manuel via Plesk.');
            Log::warning('data.gouv.fr : mises à jour INPN détectées.', [
                'nb' => count($changements),
                'sources' => array_values(array_unique(array_column($changements, 'source'))),
            ]);
        } else {
            $this->info('Aucune mise à jour détectée sur data.gouv.fr.');
        }

        if ($indisponibles !== []) {
            $this->error('  Jeu(x) de données indisponible(s) : '.implode(', ', $indisponibles).' (état local conservé pour ceux-là).');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $etat
     */
    private function ecrireEtat(string $fichier, array $etat): bool
    {
        $dossier = dirname($fichier);
        if (! is_dir($dossier) && ! @mkdir($dossier, 0775, true) && ! is_dir($dossier)) {
            return false;
        }

        return file_put_contents($fichier, json_encode($etat, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) !== false;
    }
}
