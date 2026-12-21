<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * Watchdog du serveur SSR Inertia (calqué sur l'Observatoire des ABC) :
 * vérifie le endpoint /health du bundle node et relance le processus
 * s'il ne répond pas. À appeler toutes les 5 min par le cron système
 * (planificateur Plesk) — avec le binaire PHP absolu du domaine
 * (/opt/plesk/php/8.4/bin/php artisan ssr:watchdog), le « php » du PATH
 * système pouvant être une vieille version.
 *
 * --restart : tue le processus existant puis relance (après chaque
 * déploiement, le bundle change de hash).
 */
class SsrWatchdogCommand extends Command
{
    protected $signature = 'ssr:watchdog
        {--restart : Tue le processus SSR existant puis le relance (à utiliser après chaque déploiement)}';

    protected $description = 'Vérifie que le serveur SSR répond et le relance si besoin';

    public function handle(): int
    {
        $url = rtrim((string) config('inertia.ssr.url', 'http://127.0.0.1:13714'), '/');

        if ($this->option('restart')) {
            $this->stopProcess();
            $this->attendrePortLibre($url);

            return $this->startProcess($url);
        }

        if ($this->isHealthy($url)) {
            $this->info('SSR : serveur opérationnel.');

            return self::SUCCESS;
        }

        $this->warn('SSR : serveur injoignable, relance en cours…');

        // m11 : arrêter l'ancien processus non sain avant de relancer —
        // sinon il peut garder le port (EADDRINUSE) et répondre encore
        // au health-check avec l'ancien bundle.
        $this->stopProcess();
        $this->attendrePortLibre($url);

        return $this->startProcess($url);
    }

    private function isHealthy(string $url): bool
    {
        try {
            return Http::timeout(3)->get($url.'/health')->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    private function startProcess(string $url): int
    {
        $nodeBin = $this->nodeBin();
        if ($nodeBin === null) {
            $this->error('Binaire node introuvable. Renseignez INERTIA_SSR_NODE_BIN dans le .env '
                .'(ex. /opt/plesk/node/24/bin/node — voir /opt/plesk/node/ dans le gestionnaire de fichiers).');

            return self::FAILURE;
        }
        $bundle = base_path('bootstrap/ssr/ssr.js');
        $pidFile = storage_path('app/ssr.pid');
        $logDir = storage_path('logs');
        $log = $logDir.'/ssr.log';

        $this->line('SSR : racine = '.base_path());

        if (! is_file($bundle)) {
            $this->error('Bundle SSR introuvable ('.$bundle.'). Lancez « npm run build ».');

            return self::FAILURE;
        }

        if (! is_dir($logDir)) {
            @mkdir($logDir, 0775, true);
        }

        // Détache complètement le processus : stdin/err détournés vers le log,
        // stdin fermé (</dev/null) pour que la commande ne « bloque » jamais.
        // nohup est absent de certains hébergements mutualisés (PATH minimal du
        // cron/PHP-FPM) : il n'est utilisé que s'il est résolvable.
        $nohupPath = [];
        exec('command -v nohup 2>/dev/null', $nohupPath);
        $nohup = trim((string) ($nohupPath[0] ?? '')) !== '' ? 'nohup ' : '';

        // Le port du bundle SSR suit INERTIA_SSR_URL : le défaut Inertia
        // (13714) est partagé par toutes les applications de la machine et
        // deux vhosts Inertia sur le même serveur se renvoient leurs rendus.
        // putenv transmet la variable au processus node fils.
        putenv('SSR_PORT='.$this->ssrPort());

        $cmd = sprintf(
            'cd %s && %s%s %s >> %s 2>&1 < /dev/null & echo $!',
            escapeshellarg(base_path()),
            $nohup,
            escapeshellarg($nodeBin),
            escapeshellarg($bundle),
            escapeshellarg($log)
        );

        $output = [];
        exec($cmd, $output);
        $pid = trim((string) ($output[0] ?? ''));

        if ($pid !== '') {
            file_put_contents($pidFile, $pid);
        }

        $this->info('SSR : processus lancé (pid '.$pid.', log '.$log.').');

        // m11 : vérifier que le processus répond réellement sur /health
        // avant de rendre SUCCESS — un exec() qui « réussit » ne garantit
        // pas que node a démarré ni que le bundle répond.
        for ($i = 0; $i < 20; $i++) {
            usleep(500_000); // 500 ms × 20 = 10 s max
            if ($this->isHealthy($url)) {
                $this->info('SSR : serveur opérationnel après relance.');

                return self::SUCCESS;
            }
            // Si le PID est mort, inutile d'attendre davantage.
            if ($pid !== '' && ! $this->pidVivant((int) $pid)) {
                break;
            }
        }

        $this->error('SSR : le processus ne répond pas sur /health après 10 s.');
        if (is_file($log) && filesize($log) > 0) {
            $this->line('--- fin du log ---');
            $this->line(implode(PHP_EOL, array_slice(file($log), -12)));
            $this->line('--- fin du log ---');
        }

        return self::FAILURE;
    }

    /**
     * m11 : le PID est-il toujours vivant ?
     */
    private function pidVivant(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }
        exec(sprintf('kill -0 %d 2>/dev/null', $pid), $output, $code);

        return $code === 0;
    }

    private function stopProcess(): void
    {
        $pidFile = storage_path('app/ssr.pid');

        // Le watchdog est le propriétaire exclusif du SSR : on tue tout
        // processus du bundle, pas seulement le PID du fichier (un restart
        // raté peut laisser un orphelin tenant le port — EADDRINUSE — et
        // répondant encore au health-check).
        $bundle = base_path('bootstrap/ssr/ssr.js');
        exec('pkill -f '.escapeshellarg($bundle).' 2>/dev/null || true');

        if (! is_file($pidFile)) {
            $this->warn('SSR : aucun fichier PID, rien à arrêter.');

            return;
        }

        $pid = (int) trim((string) file_get_contents($pidFile));
        if ($pid > 0) {
            exec(sprintf('kill %d 2>/dev/null || true', $pid));
            $this->info('SSR : processus '.$pid.' arrêté.');
        }

        @unlink($pidFile);
    }

    /**
     * Binaire node : INERTIA_SSR_NODE_BIN d'abord, puis « node » du PATH,
     * puis les emplacements usuels de Plesk (node installé par le
     * gestionnaire d'extensions, hors PATH du processus PHP-FPM/cron).
     */
    private function nodeBin(): ?string
    {
        $explicite = (string) (config('inertia.ssr.node_bin') ?? '');
        if ($explicite !== '' && is_executable($explicite)) {
            return $explicite;
        }

        $dansPath = [];
        exec('command -v node 2>/dev/null', $dansPath);
        if (trim((string) ($dansPath[0] ?? '')) !== '') {
            return trim((string) $dansPath[0]);
        }

        foreach (['/opt/plesk/node/*/bin/node', '/opt/plesk/nodejs/*/bin/node', '/usr/local/bin/node', '/usr/bin/node'] as $pattern) {
            $trouves = glob($pattern) ?: [];
            if ($trouves !== []) {
                rsort($trouves); // version la plus récente d'abord

                return $trouves[0];
            }
        }

        return null;
    }

    /**
     * Port du serveur SSR, tiré de l'URL configurée (INERTIA_SSR_URL).
     */
    private function ssrPort(): int
    {
        $parts = parse_url((string) config('inertia.ssr.url'));

        return (int) ($parts['port'] ?? 13714);
    }

    /**
     * Après le kill, le socket met un instant à être libéré : relancer
     * immédiatement provoque un EADDRINUSE.
     */
    private function attendrePortLibre(string $url): void
    {
        $parts = parse_url($url);
        $host = $parts['host'] ?? '127.0.0.1';
        $port = (int) ($parts['port'] ?? 13714);

        for ($i = 0; $i < 50; $i++) {
            $socket = @fsockopen($host, $port, $errno, $errstr, 0.2);
            if ($socket === false) {
                return; // connexion refusée : le port est libre
            }
            fclose($socket);
            usleep(100_000);
        }

        $this->warn("SSR : le port {$host}:{$port} reste occupé après 5 s — processus orphelin suspect.");
    }
}
