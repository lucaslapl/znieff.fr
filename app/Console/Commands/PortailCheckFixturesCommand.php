<?php

namespace App\Console\Commands;

use App\Models\Commune;
use App\Models\Zonage;
use App\Models\ZonageCommune;
use Illuminate\Console\Command;

/**
 * Validation des surfaces précalculées sur l'échantillon de référence
 * (Eure, secteur Louviers / Acquigny) : critères d'acceptation du MVP.
 *
 *   ZNIEFF II 230009093 (« 8526 », forêts de Bord–Louviers) :
 *     - superficie calculée ≈ 6 515 ha (mesure géométrique au 1/25 000,
 *       SU_ZN INPN de référence 6 557,68 ha) ;
 *     - rattachement communal depuis REF_COM.csv (référentiel officiel
 *       INPN, comme l'Observatoire des ABC) : Louviers (27375) rattachée,
 *       19 communes du département 27 (20 au niveau national, dont une
 *       en Seine-Maritime hors --dept=27).
 *   ZNIEFF II 230009110 (« 8401 », vallée de l'Eure) :
 *     - Acquigny (27003) rattachée par REF_COM.csv.
 *   ZNIEFF I 230030467 (« 85260005 », les Longues Rais) : SU_ZN 338,31 ha.
 *
 * Toute valeur hors tolérance affiche un ÉCART (exit 1) : le pipeline ne
 * « tombe pas juste » par accident — l'écart de mesure documenté est
 * −0,3 à −0,7 % (affiché « ≈ ± 1 % » sur le site).
 */
class PortailCheckFixturesCommand extends Command
{
    protected $signature = 'portail:check
        {--tolerance-surfaces=1.5 : tolérance en % sur les superficies}';

    protected $description = 'Vérifie les surfaces précalculées sur l\'échantillon de référence (Eure, Louviers/Acquigny)';

    public function handle(): int
    {
        $toleranceSurfaces = (float) $this->option('tolerance-surfaces');

        $echecs = 0;

        // --- ZNIEFF II 8526 : superficie géométrique -------------------
        $z2 = Zonage::query()->find('230009093');
        if ($z2 === null) {
            $this->failMissing('Zonage ZNIEFF II 230009093 (« 8526 ») absent de la base.');
        }
        $superficie = (float) ($z2->superficie_ha ?? 0);
        $echecs += $this->comparer(
            'ZNIEFF II 230009093 : superficie calculée ≈ 6 515 ha (réf. INPN 6 557,68 ha)',
            $superficie, 6515.0, $toleranceSurfaces, 'ha'
        );

        // --- Louviers × 8526 : rattachement REF_COM ---------------------
        $louviers = Commune::query()->find('27375');
        if ($louviers === null) {
            $this->failMissing('Commune 27375 (Louviers) absente de la base.');
        }
        $pivotLouviers = ZonageCommune::query()->where('zonage_id', '230009093')->where('insee', '27375')->first();
        if ($pivotLouviers === null) {
            $this->error('  ÉCART : Louviers (27375) non rattachée à la 8526 dans zonage_communes (REF_COM.csv).');
            $echecs++;
        } else {
            $this->line('  Louviers (27375) rattachée à la 8526 (REF_COM.csv).');
        }

        // --- Communes de la 8526 (référentiel INPN, pas de géométrie) ---
        // m10 : compter uniquement les communes du dept 27 — le total
        // national (20, dont une en Seine-Maritime) ferait échouer le
        // contrôle sur un import France entière. La valeur attendue (19)
        // est celle du périmètre de référence --dept=27.
        $nbCommunes = $z2->communes()->where('dept', '27')->count();
        $nbNational = $z2->communes()->count();
        $this->line(sprintf('  8526 : %d communes dans le 27 (attendu 19), %d au national (REF_COM.csv).', $nbCommunes, $nbNational));
        $echecs += $this->comparer('8526 : 19 communes du dept 27 rattachées (REF_COM.csv)', (float) $nbCommunes, 19.0, 0.0, 'communes');

        // --- Acquigny × 8401 --------------------------------------------
        $z8401 = Zonage::query()->find('230009110');
        if ($z8401 === null) {
            $this->failMissing('Zonage ZNIEFF II 230009110 (« 8401 ») absent de la base.');
        }
        $pivotAcquigny = ZonageCommune::query()->where('zonage_id', '230009110')->where('insee', '27003')->first();
        if ($pivotAcquigny === null) {
            $this->error('  ÉCART : Acquigny (27003) non rattachée à la 8401 dans zonage_communes (REF_COM.csv).');
            $echecs++;
        } else {
            $this->line('  Acquigny (27003) rattachée à la 8401 (REF_COM.csv).');
        }

        // --- ZNIEFF I 85260005 : référence INPN --------------------------
        $z1 = Zonage::query()->find('230030467');
        if ($z1 === null) {
            $this->failMissing('Zonage ZNIEFF I 230030467 (« 85260005 ») absent de la base.');
        }
        $echecs += $this->comparer('ZNIEFF I 230030467 : superficie calculée ≈ 338,31 ha (SU_ZN INPN)', (float) ($z1->superficie_ha ?? 0), 338.31, $toleranceSurfaces, 'ha');

        // --- Superficies du référentiel : écart INSEE --------------------
        // Informationnel (l'écart AdminExpress ↔ INSEE varie d'une commune
        // à l'autre, cf. moyenne département Eure : +0,65 %).
        $ecartLouviers = $this->ecartRelatif((float) ($louviers->superficie_ha ?? 0), (float) ($louviers->superficie_calc_ha ?? 0));
        $this->line(sprintf('  Louviers : superficie INSEE %s ha vs géométrie %s ha (écart %s %%, documenté « ≈ ± 1 %% »).',
            number_format((float) $louviers->superficie_ha, 2, ',', ' '),
            number_format((float) $louviers->superficie_calc_ha, 2, ',', ' '),
            number_format($ecartLouviers * 100, 2, ',', ' '),
        ));

        if ($echecs > 0) {
            $this->error("{$echecs} écart(s) au-delà de la tolérance.");

            return self::FAILURE;
        }

        $this->info('Échantillon de référence conforme (tolérance superficies ±'.$toleranceSurfaces.' % ; rattachements REF_COM exacts).');

        return self::SUCCESS;
    }

    private function comparer(string $libelle, float $mesure, float $attendu, float $tolerance, string $unite): int
    {
        $ecart = abs($mesure - $attendu);
        $ok = $ecart <= ($unite === '%' ? $tolerance : max($tolerance / 100 * $attendu, 0.75));
        $this->line(sprintf('  %s : %s %s (attendu %s ± %s, écart %s)',
            $libelle,
            number_format($mesure, 2, ',', ' '),
            $unite,
            number_format($attendu, 2, ',', ' '),
            $unite === '%' ? $tolerance.' pt' : $tolerance.' %',
            $ok ? '<info>OK</info>' : '<error>ÉCART</error>',
        ));

        return $ok ? 0 : 1;
    }

    private function ecartRelatif(float $reference, float $mesure): float
    {
        return $reference === 0.0 ? 0.0 : ($mesure - $reference) / $reference;
    }

    private function failMissing(string $message): int
    {
        $this->error($message);

        exit(1);
    }
}
