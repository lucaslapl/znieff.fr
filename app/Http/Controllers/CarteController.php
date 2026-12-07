<?php

namespace App\Http\Controllers;

use App\Models\Commune;
use App\Models\Zonage;
use App\Support\Croisements;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CarteController extends Controller
{
    /**
     * Carte interactive : surcouches précalculées par département (jamais
     * de calcul en ligne — les fichiers GeoJSON sont générés à l'import).
     * La carte est toujours affichée (vue France sans surcouche tant
     * qu'aucun territoire n'est choisi) ; le sélecteur envoie
     * ?territoire=dept-XX ou ?territoire=region-XX (?dept= reste accepté
     * pour les liens existants). Une région charge les surcouches de
     * tous ses départements présents en base.
     */
    public function index(Request $request): Response
    {
        $dept = null;
        $region = null;
        $territoire = (string) $request->query('territoire', '');
        if ($territoire !== '') {
            if (str_starts_with($territoire, 'dept-')) {
                $dept = strtoupper(substr($territoire, 5));
            } elseif (str_starts_with($territoire, 'region-')) {
                $region = strtoupper(substr($territoire, 7));
            } else {
                abort(404);
            }
        } else {
            $dept = $request->query('dept') !== null ? strtoupper((string) $request->query('dept')) : null;
            $region = $request->query('region') !== null ? strtoupper((string) $request->query('region')) : null;
        }
        if ($dept !== null && $region !== null) {
            abort(404); // un seul territoire à la fois
        }

        $departements = $this->departements();
        if ($dept !== null && ! array_key_exists($dept, $departements)) {
            abort(404);
        }
        $regions = $this->regionsPresentes($departements);
        if ($region !== null && ! array_key_exists($region, $regions)) {
            abort(404);
        }

        $deptsActifs = $dept !== null ? [$dept] : ($region !== null ? $regions[$region]['depts'] : []);

        return Inertia::render('Cartes/Index', $this->props($dept, $region, $deptsActifs, null, 'Carte interactive du patrimoine naturel'));
    }

    /**
     * Cadrage sur un zonage : /carte/znieff/{id} — le département (et
     * donc les surcouches) est résolu par la commune la plus touchée du
     * croisement précalculé. L'ancien numéro régional est accepté et
     * redirigé en 301 (cohérence avec /znieff/num/{num}).
     */
    public function znieff(string $id): Response|RedirectResponse
    {
        $zonage = Zonage::query()->find($id);
        if ($zonage === null || ($zonage->famille !== 'z1' && $zonage->famille !== 'z2')) {
            // Repli : numéro régional saisi comme identifiant.
            $parNumero = Zonage::query()->where('num_regional', $id)->first(['id']);
            if ($parNumero === null) {
                abort(404);
            }

            return redirect()->to(route('carte.znieff', $parNumero->id), 301);
        }
        $communes = Croisements::communesZonage($zonage->id);
        if ($communes === []) {
            abort(404, 'Aucun croisement communal pour ce zonage.');
        }
        $dept = (string) $communes[0]['dept'];

        $props = $this->props(
            $dept,
            null,
            [$dept],
            ['famille' => $zonage->famille, 'cle' => $zonage->id],
            sprintf('Carte de la ZNIEFF « %s » (%s)', $zonage->nom, $zonage->id),
            route('carte.znieff', $zonage->id)
        );

        return Inertia::render('Cartes/Index', $props);
    }

    /**
     * Cadrage sur une commune : /carte/commune/{slug}.
     */
    public function commune(string $slug): Response
    {
        $commune = Commune::query()->where('slug', $slug)->firstOrFail();

        $props = $this->props(
            $commune->dept,
            null,
            [(string) $commune->dept],
            ['famille' => 'commune', 'cle' => $commune->slug],
            sprintf('Carte du patrimoine naturel de %s', $commune->nom),
            route('carte.commune', $commune->slug)
        );

        return Inertia::render('Cartes/Index', $props);
    }

    // ------------------------------------------------------------------

    /**
     * « 104 départements » du référentiel COG (config portail), restreints
     * aux départements présents en base. L'import --dept est destructif :
     * en local la base ne couvre qu'un périmètre partiel — proposer hors
     * carte un département sans données exposerait les GeoJSON statiques
     * résiduels et des fiches introuvables. En production (France entière
     * importée) la liste est complète.
     *
     * @return array<string, string>
     */
    private function departements(): array
    {
        $config = array_change_key_case((array) config('portail.departements'), CASE_UPPER);
        $presents = Commune::query()->select('dept')->distinct()
            ->pluck('dept')
            ->map(fn ($dept) => (string) $dept)
            ->all();

        return array_intersect_key($config, array_flip($presents));
    }

    /**
     * Régions ayant au moins un département présent en base, avec la
     * liste de ces départements. Le rattachement département → région
     * vient du référentiel communal (colonne reg_code, AdminExpress COG).
     *
     * @param  array<string, string>  $departements
     * @return array<string, array{code: string, nom: string, depts: list<string>}>
     */
    private function regionsPresentes(array $departements): array
    {
        $config = array_change_key_case((array) config('portail.regions'), CASE_UPPER);
        $regParDept = Commune::query()->select('dept', 'reg_code')->distinct()
            ->get()
            ->mapWithKeys(fn ($ligne) => [(string) $ligne->dept => strtoupper((string) $ligne->reg_code)])
            ->all();

        $regions = [];
        foreach ($departements as $code => $nom) {
            $reg = $regParDept[$code] ?? null;
            if ($reg === null || ! isset($config[$reg])) {
                continue;
            }
            if (! isset($regions[$reg])) {
                $regions[$reg] = ['code' => $reg, 'nom' => $config[$reg], 'depts' => []];
            }
            $regions[$reg]['depts'][] = (string) $code;
        }
        ksort($regions);
        foreach ($regions as &$region) {
            sort($region['depts']);
        }

        return $regions;
    }

    /**
     * @param  list<string>  $deptsActifs
     * @param  array{famille: string, cle: string}|null  $focus
     * @return array<string, mixed>
     */
    private function props(?string $dept, ?string $region, array $deptsActifs, ?array $focus, string $titre, ?string $canonical = null): array
    {
        $departements = $this->departements();
        $canonical ??= $dept !== null
            ? route('carte.index', ['dept' => $dept])
            : ($region !== null ? route('carte.index', ['region' => $region]) : route('carte.index'));

        return [
            'meta' => [
                'title' => $titre,
                'description' => 'Carte interactive du patrimoine naturel officiel : ZNIEFF I et II, sites Natura 2000, aires protégées et contours communaux (surcouches INPN précalculées, fonds OpenStreetMap ou Plan IGN v2, sans clé).',
                'canonical' => $canonical,
            ],
            'dept' => $dept,
            'deptNom' => $dept !== null ? ($departements[$dept] ?? null) : null,
            'region' => $region,
            'departements' => $departements,
            'regions' => $this->regionsPresentes($departements),
            'deptsActifs' => $deptsActifs,
            'focus' => $focus,
        ];
    }
}
