<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * portail:import-sql : lecture par buffers du dump portable (M14) —
 * les commentaires en tête d'instruction (en-tête « -- Export… ») ne
 * doivent plus faire sauter l'instruction qui les suit (SET NAMES,
 * premier DELETE…), sinon l'import se fait avec un encodage dégradé
 * ou des données obsolètes conservées.
 */
class PortailImportSqlTest extends TestCase
{
    use RefreshDatabase;

    private string $fichier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fichier = storage_path('framework/testing/import-sql-test.sql');
        @unlink($this->fichier);
    }

    protected function tearDown(): void
    {
        @unlink($this->fichier);
        parent::tearDown();
    }

    /**
     * M14 : le dump commence par « -- Export… » puis SET NAMES — le
     * parseur ne doit pas skipper le SET NAMES avec le commentaire.
     * Dry-run : on compte les instructions sans les exécuter (SET NAMES
     * n'existe pas sous SQLite).
     */
    public function test_le_set_names_apres_le_commentaire_d_entete_est_compte(): void
    {
        file_put_contents($this->fichier,
            "-- Export portable Portail ZNIEFF (pilote mysql, sans géométrie) — 2026-01-01 00:00:00\n"
            ."SET NAMES utf8mb4;\n"
            ."SET FOREIGN_KEY_CHECKS = 0;\n"
            ."BEGIN;\n"
            ."\n"
            ."DELETE FROM communes;\n"
            ."\n"
            ."COMMIT;\n");

        $code = Artisan::call('portail:import-sql', ['fichier' => $this->fichier, '--dry-run' => true]);

        $this->assertSame(0, $code);
        // 5 instructions : SET NAMES, SET FOREIGN_KEY_CHECKS, BEGIN, DELETE, COMMIT.
        $this->assertStringContainsString('5 instructions', Artisan::output());
    }

    /**
     * M14 : en exécution réelle, le premier DELETE qui suit le
     * commentaire d'en-tête doit être exécuté — sinon les anciennes
     * données survivent à l'import (le dump REMPLACE les données).
     */
    public function test_le_premier_delete_apres_le_commentaire_est_execute(): void
    {
        DB::table('communes')->insert([
            'insee' => '99999', 'slug' => 'ancienne', 'nom' => 'Ancienne commune', 'dept' => '99',
        ]);

        file_put_contents($this->fichier,
            "-- Export portable Portail ZNIEFF (pilote pgsql, sans géométrie) — 2026-01-01 00:00:00\n"
            ."DELETE FROM communes;\n"
            ."INSERT INTO communes (insee, slug, nom, dept) VALUES ('27375', 'louviers', 'Louviers', '27');\n");

        $code = Artisan::call('portail:import-sql', ['fichier' => $this->fichier]);

        $this->assertSame(0, $code);
        $this->assertSame(0, DB::table('communes')->where('insee', '99999')->count(), 'le DELETE initial a bien été exécuté');
        $this->assertSame(1, DB::table('communes')->where('insee', '27375')->count());
    }
}
