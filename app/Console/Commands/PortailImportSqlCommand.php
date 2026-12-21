<?php

namespace App\Console\Commands;

use App\Support\ApiCache;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Importe en production le dump portable généré en local
 * (portail:export-sql), SANS accès SSH ni client psql/mysql : utile sur
 * l'hébergement Plesk où l'on ne dispose que du Laravel Toolkit
 * (artisan/composer/npm).
 *
 * Le fichier est lu par buffer et découpé sur les fins d'instruction
 * (« ;\n ») : jamais chargé en mémoire d'un bloc (dump France entière
 * ≈ 370 Mo). Chaque instruction est exécutée via DB::unprepared().
 *
 * --detach : relance la commande elle-même en arrière-plan
 * (nohup … &) et rend la main immédiatement — l'import continue même si
 * la session du toolkit se ferme ; suivi via storage/logs/import-sql.log.
 *
 * --dry-run : compte les instructions sans rien exécuter.
 */
class PortailImportSqlCommand extends Command
{
    protected $signature = 'portail:import-sql
        {fichier : chemin du dump SQL portable (ex. storage/app/portail/deploy/portail-deploy-pgsql.sql)}
        {--detach : relancer en arrière-plan (nohup) et rendre la main}
        {--dry-run : compter les instructions sans exécuter}';

    protected $description = 'Importe le dump SQL portable de déploiement dans la base de production (sans client SQL externe)';

    private const TAILLE_TAMPON = 4 * 1024 * 1024; // 4 Mo

    public function handle(): int
    {
        $fichier = (string) $this->argument('fichier');

        if (! is_file($fichier)) {
            $this->error("Fichier introuvable : {$fichier}");

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        if ($this->option('detach')) {
            $log = storage_path('logs/import-sql.log');
            // PHP_BINARY : le binaire qui exécute CETTE commande (8.4 en prod
            // via le toolkit) — jamais « php » du PATH, qui peut être une
            // vieille version système (8.1) et planter au platform_check.
            // --dry-run est TRANSMIS à la commande enfant : un detach +
            // dry-run ne doit jamais exécuter le moindre DELETE/INSERT.
            $cmd = sprintf(
                'cd %s && nohup %s %s portail:import-sql %s%s >> %s 2>&1 &',
                escapeshellarg(base_path()),
                escapeshellarg(PHP_BINARY),
                escapeshellarg(base_path('artisan')),
                escapeshellarg($fichier),
                $dryRun ? ' --dry-run' : '',
                escapeshellarg($log),
            );
            exec($cmd);
            $this->info("Import lancé en arrière-plan — suivi : tail de {$log}");

            return self::SUCCESS;
        }
        $flux = fopen($fichier, 'rb');
        if ($flux === false) {
            $this->error("Impossible d'ouvrir : {$fichier}");

            return self::FAILURE;
        }

        $tampon = '';
        $nb = 0;
        $debut = microtime(true);
        $this->info(sprintf('Import de %s (%s octets)%s…', $fichier, number_format(filesize($fichier)), $dryRun ? ' (dry-run)' : ''));

        while (! feof($flux)) {
            $tampon .= fread($flux, self::TAILLE_TAMPON);
            // Découpe sur « ;\n » suivi d'un début d'instruction SQL : les
            // valeurs textuelles (descriptions INPG…) peuvent contenir un
            // « ;\n » interne — on ne coupe que devant un mot-clé.
            $offset = 0;
            while (($pos = strpos($tampon, ";\n", $offset)) !== false) {
                $suite = substr($tampon, $pos + 2, 16);
                if (! preg_match('/^(INSERT INTO|DELETE FROM|UPDATE |SET |COMMIT|BEGIN|CREATE|DROP|ALTER|--|\/\*)/i', ltrim($suite))) {
                    $offset = $pos + 2;

                    continue;
                }
                $instruction = substr($tampon, 0, $pos);
                $tampon = substr($tampon, $pos + 2);
                $offset = 0;
                $instruction = $this->retirerCommentaires(trim($instruction));
                if ($instruction === '') {
                    continue;
                }
                $nb++;
                if (! $dryRun) {
                    DB::unprepared($instruction);
                }
                if ($nb % 500 === 0) {
                    $this->line(sprintf('  %s instructions… (%.0f s)', number_format($nb), microtime(true) - $debut));
                }
            }
            // Le tampon garde tel quel : les « ;\n » non suivis d'un mot-clé
            // appartiennent à l'instruction en cours (valeurs textuelles).
        }
        fclose($flux);

        // Dernière instruction éventuelle (fin de fichier sans « ;\n »).
        $reste = $this->retirerCommentaires(trim($tampon));
        if ($reste !== '') {
            $nb++;
            if (! $dryRun) {
                DB::unprepared($reste);
            }
        }

        $this->info(sprintf('%s terminé : %s instructions en %.0f s.', $dryRun ? 'Dry-run' : 'Import', number_format($nb), microtime(true) - $debut));

        // Données publiées rechargées : invalide le cache de l'API v1.
        ApiCache::invalidate();

        return self::SUCCESS;
    }

    /**
     * Retire les commentaires en TÊTE d'instruction (M14) : le dump
     * commence par « -- Export… » suivi de SET NAMES / client_encoding —
     * sans ce retrait, le test « commence par -- » skipperait
     * l'instruction ENTIÈRE, y compris le SET qui suit le commentaire,
     * et l'import se ferait avec un encodage dégradé. Seuls les
     * commentaires de tête sont retirés : un « -- » en fin d'instruction
     * SQL est laissé tel quel (commentaire de fin de ligne valable).
     */
    private function retirerCommentaires(string $instruction): string
    {
        while ($instruction !== '') {
            if (str_starts_with($instruction, '--')) {
                $fin = strpos($instruction, "\n");
                $instruction = $fin === false ? '' : ltrim(substr($instruction, $fin + 1));

                continue;
            }
            if (str_starts_with($instruction, '/*')) {
                $fin = strpos($instruction, '*/');
                $instruction = $fin === false ? '' : ltrim(substr($instruction, $fin + 2));

                continue;
            }
            break;
        }

        return $instruction;
    }
}
