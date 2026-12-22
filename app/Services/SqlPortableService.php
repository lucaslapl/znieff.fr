<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Dump SQL data-only en pur PHP (sans pg_dump, donc sans proc_open) :
 * généré en local après l'import, à importer côté hébergeur (Plesk, MySQL
 * sans PostGIS — cf. portail:export-sql). Le dump REMPLACE les données
 * existantes (DELETE avant chaque INSERT, ordre inverse des FK), aucune
 * géométrie ne quitte le conteneur local.
 *
 * Deux pilotes :
 * - mysql (production mutualisée) : booléens 1/0, SET NAMES utf8mb4,
 *   identifiants non quotés ;
 * - pgsql (repli local) : booléens true/false, client_encoding UTF8.
 *
 * FIXES 7 : le contenu minimal est validé AVANT toute écriture et les lectures
 * partagent un snapshot REPEATABLE READ (PostgreSQL/MySQL). Le dump est publié
 * par rename atomique depuis un temporaire après commit ; un échec laisse
 * l'éventuel ancien dump intact.
 */
class SqlPortableService
{
    /**
     * Ordre d'insertion respecté (parents avant enfants) + FK
     * auto-référente zonages.id_parent réglée à part (UPDATE après).
     */
    private array $tables = [
        'referentiel_imports',
        'communes',
        'zonages',            // id_parent omis des INSERT (voir ci-dessous)
        'natura_sites',
        'natura_docob',
        'aires_protegees',
        'sensibilite_mtd',    // parent de sensibilite_especes (cd_sens_mtd)
        'sensibilite_especes',
        'taxons_ref',
        'espece_statuts',
        'znieff_especes',
        'znieff_pdfs',
        'commune_communes',
        'zonage_communes',
        'natura_communes',
        'natura_especes',
        'natura_habitats',
        'ap_communes',
        'ap_zonages',
        'ap_natura',
        'habref_habitats',
        'habref_corresp',
        'habref_taxons',
        'inpg_sites',         // parent des 12 tables inpg_* (site_id)
        'inpg_accessibilites',
        'inpg_biblio',
        'inpg_cartes',
        'inpg_communes',
        'inpg_documents',
        'inpg_interets',
        'inpg_lieudits',
        'inpg_notes',
        'inpg_strati',
        'inpg_typologies',
        'inpg_zonage_ref',
        'organismes',
    ];

    /** Familles métier dont au moins une doit être présente (exports --dept acceptés). */
    private const FAMILLES_METIER = ['zonages', 'natura_sites', 'aires_protegees', 'inpg_sites'];

    /**
     * Colonnes booléennes par table : le pilote SQLite (tests) stringifie
     * tout ('1'/'0'), Postgres rend de vrais booléens — sans cette carte,
     * un « 1 » textuel serait dumpé '1' au lieu de 1 (pilote mysql).
     */
    private array $booleens = [
        'communes' => ['has_abc'],
        'aires_protegees' => ['doc_gestion'],
        'znieff_especes' => ['determinante', 'confidentielle'],
        'natura_especes' => ['annexe_ii', 'annexe_1', 'prioritaire'],
        'natura_habitats' => ['prioritaire'],
        'taxons_ref' => ['present_om'],
        'habref_habitats' => ['france'],
    ];

    /**
     * @return array<string, int> lignes écrites par table
     */
    public function dump(string $out, string $driver = 'mysql'): array
    {
        if (! in_array($driver, ['mysql', 'pgsql'], true)) {
            throw new \InvalidArgumentException("Pilote inattendu : {$driver} (mysql|pgsql)");
        }

        // Aucun mkdir/fopen/tempnam avant ces contrôles : une base vide ou
        // un schéma incomplet ne doit jamais tronquer un bon dump existant.
        $this->verifierExportViable($this->comptagesGarde());

        $dossier = dirname($out);
        if (! is_dir($dossier) && ! @mkdir($dossier, 0777, true) && ! is_dir($dossier)) {
            throw new RuntimeException("Répertoire d'export impossible à créer : {$dossier}");
        }
        $dossierReel = realpath($dossier);
        if ($dossierReel === false) {
            throw new RuntimeException("Répertoire d'export introuvable : {$dossier}");
        }

        $temp = @tempnam($dossier, '.portail-export-');
        if ($temp === false) {
            throw new RuntimeException("Fichier temporaire impossible à créer dans {$dossier}");
        }
        // tempnam peut retomber sur le répertoire système : dans ce cas le
        // rename final ne serait pas atomique (autre volume), on refuse.
        if (realpath(dirname($temp)) !== $dossierReel) {
            @unlink($temp);
            throw new RuntimeException("Le fichier temporaire n'est pas sur le volume de destination : {$dossier}");
        }

        $handle = @fopen($temp, 'wb');
        if ($handle === false) {
            @unlink($temp);
            throw new RuntimeException("Impossible d'ouvrir le fichier temporaire : {$temp}");
        }

        try {
            // Toutes les lectures partagent le même snapshot. La transaction
            // est committed AVANT la publication du fichier temporaire.
            $counts = DB::transaction(function () use ($handle, $driver): array {
                $this->configurerSnapshot();
                $avant = $this->comptagesGarde();
                $this->verifierExportViable($avant);

                $counts = $this->ecrireDump($handle, $driver);
                $this->verifierExportViable($counts);
                $this->verifierComptagesInchanges($avant, $counts);

                return $counts;
            });

            if (! fflush($handle)) {
                throw new RuntimeException("Vidage du fichier temporaire impossible : {$temp}");
            }
            if (! fclose($handle)) {
                throw new RuntimeException("Fermeture du fichier temporaire impossible : {$temp}");
            }
            $handle = null;

            $taille = filesize($temp);
            if ($taille === false || $taille === 0) {
                throw new RuntimeException("Dump temporaire vide ou illisible : {$temp}");
            }

            $this->publier($temp, $out);

            return $counts;
        } catch (Throwable $e) {
            if (is_resource($handle)) {
                @fclose($handle);
            }
            if (is_file($temp)) {
                @unlink($temp);
            }

            throw $e;
        }
    }

    /**
     * Doit être appelé en premier dans la transaction de dump. SQLite utilise
     * son isolation native ; sur PostgreSQL/MySQL on fige un snapshot REPEATABLE
     * READ pour éviter un dump mélangé si une autre session écrit pendant l'export.
     */
    private function configurerSnapshot(): void
    {
        if (DB::transactionLevel() === 1 && in_array(DB::connection()->getDriverName(), ['pgsql', 'mysql'], true)) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }
    }

    /**
     * Vérifie le schéma complet puis compte uniquement les tables de garde.
     *
     * @return array<string, int>
     */
    private function comptagesGarde(): array
    {
        foreach ($this->tables as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("Table absente, export SQL refusé : {$table}");
            }
        }

        $counts = ['communes' => (int) DB::table('communes')->count()];
        foreach (self::FAMILLES_METIER as $table) {
            $counts[$table] = (int) DB::table($table)->count();
        }

        return $counts;
    }

    /** @param array<string, int> $counts */
    private function verifierExportViable(array $counts): void
    {
        $communes = $counts['communes'] ?? 0;
        $familles = 0;
        foreach (self::FAMILLES_METIER as $table) {
            $familles += $counts[$table] ?? 0;
        }

        // Une base avec seulement des métadonnées ou quelques communes ne
        // doit pas remplacer un dump complet. Une seule famille suffit en
        // revanche pour ne pas casser les exports départementaux/partiels.
        if ($communes < 1 || $familles < 1) {
            throw new RuntimeException(
                'Export SQL refusé : la table communes et au moins une famille métier '
                .'(zonages, natura_sites, aires_protegees ou inpg_sites) doivent contenir des lignes.',
            );
        }
    }

    /**
     * @param  array<string, int>  $avant
     * @param  array<string, int>  $counts
     */
    private function verifierComptagesInchanges(array $avant, array $counts): void
    {
        foreach ($avant as $table => $count) {
            if (($counts[$table] ?? null) !== $count) {
                throw new RuntimeException("La table {$table} a changé pendant l'export SQL ; dump non publié.");
            }
        }
    }

    /**
     * @param  resource  $handle
     * @return array<string, int>
     */
    private function ecrireDump($handle, string $driver): array
    {
        $this->ecrire($handle, '-- Export portable Portail ZNIEFF (pilote '.$driver.', sans géométrie) — '.now()->toDateTimeString()."\n");
        if ($driver === 'mysql') {
            $this->ecrire($handle, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n");
        } else {
            $this->ecrire($handle, "SET client_encoding = 'UTF8';\nSET statement_timeout = 0;\n");
        }
        $this->ecrire($handle, "BEGIN;\n\n");

        foreach (array_reverse($this->tables) as $table) {
            $this->ecrire($handle, "DELETE FROM {$table};\n");
        }
        $this->ecrire($handle, "\n");

        $counts = [];
        foreach ($this->tables as $table) {
            $counts[$table] = $this->dumpTable($handle, $table, $driver);
            $this->ecrire($handle, "\n");
        }

        // FK auto-référente : les liens ZNIEFF I → ZNIEFF II sont posés en
        // second passage (pas de FK deferrable en MySQL).
        $counts['zonages.id_parent'] = $this->dumpParents($handle, $driver);

        if ($driver === 'mysql') {
            $this->ecrire($handle, "SET FOREIGN_KEY_CHECKS = 1;\n");
        }
        $this->ecrire($handle, "COMMIT;\n");

        return $counts;
    }

    /**
     * Publication atomique sur le même volume. Si la plateforme refuse le
     * remplacement, on échoue SANS déplacer ni supprimer l'ancien dump :
     * il n'existe ainsi aucune fenêtre où la cible serait absente.
     */
    private function publier(string $temp, string $out): void
    {
        if (! @rename($temp, $out)) {
            throw new RuntimeException("Publication atomique impossible : {$out} ; ancien dump inchangé.");
        }
    }

    /**
     * Écrit la totalité d'une chaîne et détecte les erreurs disque.
     *
     * @param  resource  $handle
     */
    private function ecrire($handle, string $sql): void
    {
        $longueur = strlen($sql);
        $offset = 0;
        while ($offset < $longueur) {
            $ecrit = fwrite($handle, substr($sql, $offset));
            if ($ecrit === false || $ecrit === 0) {
                throw new RuntimeException('Écriture du dump SQL impossible (disque plein ou flux indisponible).');
            }
            $offset += $ecrit;
        }
    }

    /** @param resource $handle */
    private function dumpTable($handle, string $table, string $driver): int
    {
        // zonages : id_parent inséré à part (ordre topologique inconnu
        // au dump — la colonne reste NULL puis est mise à jour).
        $exclure = $table === 'zonages' ? ['id_parent'] : [];

        $columns = array_values(array_diff(
            Schema::getColumnListing($table),
            $exclure
        ));
        $bools = $this->booleens[$table] ?? [];

        $batch = [];
        $count = 0;
        foreach (DB::table($table)->select($columns)->cursor() as $row) {
            $batch[] = '('.implode(', ', array_map(
                fn ($c) => $this->sqlValue($row->{$c}, $driver, in_array($c, $bools, true)),
                $columns
            )).')';
            $count++;
            if (count($batch) >= 500) {
                $this->writeBatch($handle, $table, $columns, $batch);
                $batch = [];
            }
        }
        if ($batch !== []) {
            $this->writeBatch($handle, $table, $columns, $batch);
        }

        return $count;
    }

    /** @param resource $handle */
    private function dumpParents($handle, string $driver): int
    {
        $count = 0;
        foreach (DB::table('zonages')->whereNotNull('id_parent')->select(['id', 'id_parent'])->cursor() as $row) {
            $this->ecrire($handle, 'UPDATE zonages SET id_parent = '.$this->sqlValue($row->id_parent, $driver)
                .' WHERE id = '.$this->sqlValue($row->id, $driver).";\n");
            $count++;
        }
        if ($count > 0) {
            $this->ecrire($handle, "\n");
        }

        return $count;
    }

    /**
     * @param  resource  $handle
     * @param  array<int, string>  $columns
     * @param  array<int, string>  $batch
     */
    private function writeBatch($handle, string $table, array $columns, array $batch): void
    {
        $this->ecrire($handle, 'INSERT INTO '.$table.' ('.implode(', ', $columns).") VALUES\n"
            .implode(",\n", $batch).";\n");
    }

    private function sqlValue(mixed $v, string $driver, bool $booleen = false): string
    {
        if ($v === null) {
            return 'NULL';
        }
        if ($v === true || $v === 't') {
            return $driver === 'mysql' ? '1' : 'true';
        }
        if ($v === false || $v === 'f') {
            return $driver === 'mysql' ? '0' : 'false';
        }
        // SQLite (tests) : booléens stringifiés '1'/'0'
        if ($booleen && ($v === '1' || $v === 1)) {
            return $driver === 'mysql' ? '1' : 'true';
        }
        if ($booleen && ($v === '0' || $v === 0)) {
            return $driver === 'mysql' ? '0' : 'false';
        }

        // M12 : MySQL interprète les backslashes dans les littéraux
        // ('\n', '\t', \'…) par défaut — ils sont doublés pour le pilote
        // mysql, AVANT le doublement des quotes. Sans ça, une valeur
        // terminant par '\' échappera le quote fermant et corrompra
        // l'import. PostgreSQL (standard_conforming_strings = on) traite
        // les backslashes comme littéraux : rien à changer côté pgsql.
        $texte = (string) $v;
        if ($driver === 'mysql') {
            $texte = str_replace('\\', '\\\\', $texte);
        }

        return "'".str_replace("'", "''", $texte)."'";
    }
}
