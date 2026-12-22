<?php

namespace App\Console\Commands;

use App\Services\InpnImportService;
use App\Services\SpatialService;
use App\Support\ApiCache;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Import des référentiels INPN (data/inpn-data/) vers les tables du
 * portail. À lancer EN LOCAL UNIQUEMENT (conteneur Docker + PostGIS) :
 * la production reçoit ensuite le SQL portable généré par
 * portail:export-sql et les GeoJSON précalculés (public/geo).
 *
 * FIXES 8 : la commande refuse toute exécution hors environnement local et
 * toute base sans PostgreSQL/PostGIS, AVANT la première écriture. Les
 * dépendants des parents conservés sont préservés par le service (FIXES 3).
 * Le référentiel communal doit être à jour (portail:refresh-communes).
 *
 * IMPORTANT : le mode --dept restreint le PÉRIMÈTRE DE LA TABLE de façon
 * destructive (mode test d'itération : la table zonages ne contient plus
 * que les zones du département). Sans --dept : France entière.
 */
class PortailImportInpnCommand extends Command
{
    protected $signature = 'portail:import-inpn
        {--source=all : znieff|natura|aires|sensibilite|bdc|inpg|pdf|docob|habref|organismes|all}
        {--dept= : un seul département (mode test, ex. 27) — périmètre de table destructif}
        {--skip-geojson : ne pas (ré)générer les surcouches GeoJSON}';

    protected $description = 'Importe les référentiels INPN (ZNIEFF, Natura 2000, aires protégées, sensibilité SINP, statuts BDC) et précalcule les croisements';

    private bool $spatialIndisponible = false;

    public function handle(InpnImportService $inpn, SpatialService $spatial): int
    {
        // Import one-shot en local : les shapefiles nationaux contiennent des
        // polygones à plusieurs centaines de milliers de sommets (ZNIEFF II
        // marines notamment). Le PHP-FPM public reste à sa limite standard.
        ini_set('memory_limit', '2G');

        // FIXES 8 : aucun import destructeur sur la production MySQL, sur une base
        // de test ou sur un PostgreSQL sans PostGIS. SpatialService::disponible()
        // vérifie À LA FOIS le pilote pgsql et l'extension PostGIS.
        if (! app()->environment('local')) {
            $this->error('Import refusé : portail:import-inpn est réservé à l’environnement local Docker.');

            return self::FAILURE;
        }
        if (! $spatial->disponible()) {
            $this->error('Import refusé : PostgreSQL avec l’extension PostGIS est requise (aucun mode attributaire destructeur).');

            return self::FAILURE;
        }

        $source = (string) $this->option('source');
        $dept = $this->option('dept') !== null ? (string) $this->option('dept') : null;
        $avecGeojson = ! $this->option('skip-geojson');

        if (! in_array($source, ['znieff', 'natura', 'aires', 'sensibilite', 'bdc', 'inpg', 'pdf', 'docob', 'habref', 'organismes', 'all'], true)) {
            $this->error("Source inconnue : {$source} (znieff|natura|aires|sensibilite|bdc|inpg|pdf|docob|all)");

            return self::FAILURE;
        }
        if ($dept !== null && ! preg_match('/^([0-9]{2}|2A|2B|97[1-6])$/', $dept)) {
            $this->error("Département invalide : {$dept} (ex. 27, 2A, 971)");

            return self::FAILURE;
        }
        if ($dept !== null) {
            $comptees = (int) DB::table('communes')->where('dept', $dept)->count();
            if ($comptees === 0) {
                $this->error("Aucune commune du département {$dept} : lancez d'abord `portail:refresh-communes --dept={$dept}`.");

                return self::FAILURE;
            }
            if ((int) DB::table('communes')->count() > 0) {
                $this->warn('Mode départemental ('.$dept.') : périmètre de table destructif — la table ne contiendra plus que ce département.');
            }
        }

        $tick = fn () => null;
        $progression = function (int $pas): void {};

        if (in_array($source, ['znieff', 'all'], true)) {
            $this->info('ZNIEFF…');
            $retour = $inpn->importZnieff($dept, $progression, $avecGeojson);
            $this->afficher('znieff', $retour, ['zones', 'especes', 'geometries', 'intersections']);
        }

        if (in_array($source, ['natura', 'all'], true)) {
            $this->info('Natura 2000…');
            $retour = $inpn->importNatura($dept, $progression, $avecGeojson);
            $this->afficher('natura', $retour, ['sites', 'especes', 'habitats', 'geometries', 'intersections']);
        }

        if (in_array($source, ['aires', 'all'], true)) {
            $this->info('Aires protégées…');
            $retour = $inpn->importAires($dept, $progression, $avecGeojson);
            $this->afficher('aires', $retour, ['aires', 'geometries', 'intersections']);
        }

        // Référentiel de sensibilité SINP : référentiel national, hors
        // périmètre --dept (il filtre les affichages, ne décrit pas un
        // territoire importé).
        if (in_array($source, ['sensibilite', 'all'], true)) {
            $this->info('Référentiel de sensibilité SINP v18…');
            $retour = $inpn->importSensibilite($progression);
            $this->afficher('sensibilite', $retour, ['lignes', 'taxons', 'mtd']);
        }

        // Statuts BDC v18 + fiches taxons TAXREF v18 : filtrés aux cd_ref du
        // périmètre courant (znieff_especes ∪ natura_especes), donc à
        // relancer après znieff/natura (ou --dept).
        if (in_array($source, ['bdc', 'all'], true)) {
            $this->info('Statuts BDC v18 + taxons TAXREF v18 (périmètre)…');
            $retour = $inpn->importBdc($progression);
            $this->afficher('bdc', $retour, ['statuts', 'taxons', 'synonymes', 'lignes_resolues']);
        }

        if (in_array($source, ['inpg', 'all'], true)) {
            $this->info('INPG — patrimoine géologique…');
            $retour = $inpn->importInpg($dept, $progression, $avecGeojson);
            $this->afficher('inpg', $retour, ['sites', 'interets', 'geometries', 'intersections']);
        }

        // Fiches PDF ZNIEFF (INPN) : métadonnées + copie locale hors public/,
        // servies via la route filtrée /znieff/{id}/fiche.pdf. À relancer
        // après znieff (périmètre des zonages).
        if (in_array($source, ['pdf', 'all'], true)) {
            $this->info('Fiches PDF ZNIEFF (INPN)…');
            $retour = $inpn->importPdf($dept, $progression);
            $this->afficher('pdf', $retour, ['zones', 'pdf', 'octets', 'manquants']);
        }

        // DOCOB Natura 2000 (INPN/MNHN, fichiers de l'Observatoire des ABC) :
        // métadonnées + copie locale hors public/, servis via la route
        // filtrée /natura/{code}/docob.pdf. À relancer après natura (périmètre).
        if (in_array($source, ['docob', 'all'], true)) {
            $this->info('DOCOB Natura 2000 (INPN/MNHN)…');
            $retour = $inpn->importDocob($dept, $progression);
            $this->afficher('docob', $retour, ['sites', 'docob', 'octets', 'manquants']);
        }

        // HABREF v7.0 : unités HIC du périmètre + correspondances EUNIS/CORINE
        // + espèces caractéristiques — à relancer après natura (périmètre).
        if (in_array($source, ['habref', 'all'], true)) {
            $this->info('HABREF v7.0 — référentiel habitats (MNHN)…');
            $retour = $inpn->importHabref($dept, $progression);
            $this->afficher('habref', $retour, ['hic', 'unites', 'corresp', 'taxons', 'taxons_sans_cdref']);
        }

        // Référentiel des organismes adhérents au SINP : national, hors
        // périmètre --dept (page /organismes « producteurs de données »).
        if (in_array($source, ['organismes', 'all'], true)) {
            $this->info('Organismes adhérents au SINP…');
            $retour = $inpn->importOrganismes($progression);
            $this->afficher('organismes', $retour, ['organismes']);
        }

        // Les données publiées changent : invalide le cache des réponses
        // de l'API publique v1 (les anciennes clés expirent seules après
        // le TTL, l'epoch rend l'invalidation immédiate).
        ApiCache::invalidate();

        if ($this->spatialIndisponible) {
            $this->error('Import incomplet : PostGIS est devenu indisponible pendant le traitement.');

            return self::FAILURE;
        }

        $this->info('Import INPN terminé.');
        $this->line('SQL portable : `php artisan portail:export-sql`.');

        return self::SUCCESS;
    }

    /**
     * @param  array<string, int|bool>  $retour
     * @param  array<int, string>  $cles
     */
    private function afficher(string $source, array $retour, array $cles): void
    {
        foreach ($cles as $cle) {
            $this->line(sprintf('  %s : %s', $cle, number_format((float) ($retour[$cle] ?? 0))));
        }
        if (array_key_exists('spatial', $retour) && $retour['spatial'] === false) {
            $this->spatialIndisponible = true;
            $this->error("  PostGIS indisponible pendant l'import {$source} : résultat attributaire incomplet.");
        }
        if (($retour['geojson'] ?? 0) > 0) {
            $this->line(sprintf('  geojson : %s fichiers', number_format((float) $retour['geojson'])));
        }
        if (($retour['communes_manquantes'] ?? 0) > 0) {
            $this->warn(sprintf('  %s communes AdminExpress absentes du référentiel base.', (int) $retour['communes_manquantes']));
        }
        $this->line(sprintf('  journal « %s » : %s', $source, (string) config("portail.inpn.versions.{$source}")));
    }
}
