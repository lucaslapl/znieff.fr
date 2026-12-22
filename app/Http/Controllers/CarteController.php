<?php

namespace App\Http\Controllers;

use App\Models\AireProtegee;
use App\Models\Commune;
use App\Models\NaturaSite;
use App\Models\Zonage;
use App\Support\ApiCache;
use App\Support\Referentiels;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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
        $territoire = $request->query('territoire', '');
        if (! is_string($territoire)) {
            abort(404); // ?territoire[]=… : paramètre tableau — requête malformée, jamais un 500
        }
        if ($territoire !== '') {
            if (str_starts_with($territoire, 'dept-')) {
                $dept = strtoupper(substr($territoire, 5));
            } elseif (str_starts_with($territoire, 'region-')) {
                $region = strtoupper(substr($territoire, 7));
            } else {
                abort(404);
            }
        } else {
            $deptQuery = $request->query('dept');
            $regionQuery = $request->query('region');
            if (($deptQuery !== null && ! is_string($deptQuery)) || ($regionQuery !== null && ! is_string($regionQuery))) {
                abort(404); // ?dept[]=… / ?region[]=… : paramètres tableau
            }
            $dept = $deptQuery !== null ? strtoupper($deptQuery) : null;
            $region = $regionQuery !== null ? strtoupper($regionQuery) : null;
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
     * Cadrage sur un zonage : /carte/znieff/{id}. Le pivot REF_COM ne
     * portant que des clés (pas de surface), « la commune la plus
     * touchée » n'est pas calculable : le département de cadrage
     * (sélecteur et titre) est celui de la commune la plus PEUPLÉE de la
     * zone (égalité → plus petit code INSEE, déterministe), et les
     * surcouches de TOUS ses départements sont chargées (une ZNIEFF
     * interdépartementale ne perd pas sa moitié hors du dept de cadrage).
     * L'ancien numéro régional est accepté et redirigé en 301 (cohérence
     * avec /znieff/num/{num}).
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
        $communes = DB::table('zonage_communes as p')
            ->join('communes as c', 'c.insee', '=', 'p.insee')
            ->where('p.zonage_id', $zonage->id)
            ->get(['c.insee', 'c.dept', 'c.population']);
        if ($communes->isEmpty()) {
            abort(404, 'Aucun croisement communal pour ce zonage.');
        }

        // Département de cadrage : commune la plus peuplée (égalité →
        // plus petit code INSEE). Surcouches : tous les départements de
        // la zone, triés.
        $cadrage = null;
        foreach ($communes as $commune) {
            if ($cadrage === null
                || (int) $commune->population > (int) $cadrage->population
                || ((int) $commune->population === (int) $cadrage->population
                    && strcmp((string) $commune->insee, (string) $cadrage->insee) < 0)) {
                $cadrage = $commune;
            }
        }
        $dept = (string) $cadrage->dept;
        $deptsActifs = $communes->pluck('dept')
            ->map(fn ($d) => (string) $d)
            ->unique()->sort()->values()->all();

        $props = $this->props(
            $dept,
            null,
            $deptsActifs,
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
        $regions = $this->regionsPresentes($departements);
        $canonical ??= $dept !== null
            ? route('carte.index', ['dept' => $dept])
            : ($region !== null ? route('carte.index', ['region' => $region]) : route('carte.index'));

        // Page pilier SEO « carte ZNIEFF » : /carte seul, sans territoire
        // ni cadrage. Les variantes (?dept=, ?region=, /carte/znieff/{id},
        // /carte/commune/{slug}) gardent leurs title/description et leur
        // structure actuels — seul /carte reçoit le contenu éditorial.
        $pilier = $dept === null && $region === null && $focus === null;

        $props = [
            'meta' => [
                'title' => $titre,
                'description' => 'Carte interactive du patrimoine naturel officiel : ZNIEFF I et II, sites Natura 2000, aires protégées et contours communaux (surcouches INPN précalculées, fonds OpenStreetMap ou Plan IGN v2, sans clé).',
                'canonical' => $canonical,
            ],
            'pilier' => $pilier,
            'dept' => $dept,
            'deptNom' => $dept !== null ? ($departements[$dept] ?? null) : null,
            'region' => $region,
            'departements' => $departements,
            'regions' => $regions,
            'deptsActifs' => $deptsActifs,
            'focus' => $focus,
        ];

        if ($pilier) {
            // Title exact, SANS le suffixe « · Portail ZNIEFF » que le
            // Layout ajoute à toute prop `titre` : la vue passe titre=null
            // sur la page pilier (mécanisme déjà utilisé par l'accueil) et
            // le Layout reprend meta.title tel quel. Description dédiée à
            // la requête « carte ZNIEFF » (reprise aussi en og:/twitter:).
            $props['meta']['title'] = 'Carte des ZNIEFF en France : Natura 2000, aires protégées';
            $props['meta']['description'] = 'Carte interactive des ZNIEFF, sites Natura 2000 et aires protégées de France, à partir des données officielles INPN/MNHN. Cliquez un zonage pour ouvrir sa fiche.';
            $props['chiffres'] = $this->chiffres();
            $props['liensTerritoires'] = $this->liensTerritoires($departements, $regions);
        }

        return $props;
    }

    /**
     * Chiffres réels affichés sur la page pilier /carte (cache 1 h,
     * invalidé à chaque import via ApiCache::invalidate(), comme les
     * compteurs de l'accueil — l'hébergement mutualisé ne compte les
     * tables qu'une fois par heure).
     *
     * Les totaux ZNIEFF / Natura 2000 / aires protégées reprennent le
     * nb_entites du référentiel importé — la même source que les versions
     * affichées en pied de page (props site.referentiels.*) — avec repli
     * sur le compte en base si le référentiel n'a pas enregistré de
     * compteur. La répartition type I / type II n'existe pas dans le
     * référentiel : compteurs en base. Pas de repli à zéro sur erreur
     * SQL (M3) : une base indisponible doit se voir, pas masquer des
     * zéros mensongers.
     *
     * @return array{znieff: int, znieff_type1: int, znieff_type2: int, natura: int, aires: int}
     */
    private function chiffres(): array
    {
        return Cache::remember(ApiCache::CARTE_CHIFFRES_KEY, 3600, function (): array {
            $versions = Referentiels::versions();

            return [
                'znieff' => (int) ($versions['znieff']['nb_entites'] ?? Zonage::query()->count()),
                'znieff_type1' => Zonage::query()->where('famille', 'z1')->count(),
                'znieff_type2' => Zonage::query()->where('famille', 'z2')->count(),
                'natura' => (int) ($versions['natura']['nb_entites'] ?? NaturaSite::query()->count()),
                'aires' => (int) ($versions['aires']['nb_entites'] ?? AireProtegee::query()->count()),
            ];
        });
    }

    /**
     * Maillage interne de la page pilier : un lien HTML crawlable par
     * département présent en base, vers sa liste ZNIEFF filtrée
     * (/znieff?dept=XX — URL existante, déjà référencée au sitemap).
     * Les régions n'ont PAS de page dédiée sur le portail (aucune route,
     * aucun filtre ?region= sur les listes) : elles servent de titres de
     * groupe SANS lien — jamais de lien mort. Le <select> de la carte
     * reste l'outil de cadrage ; ce bloc est une sur-couche sous la carte.
     *
     * @param  array<string, string>  $departements
     * @param  array<string, array{code: string, nom: string, depts: list<string>}>  $regions
     * @return list<array{code: string, nom: string, departements: list<array{code: string, nom: string, url: string}>}>
     */
    private function liensTerritoires(array $departements, array $regions): array
    {
        $liens = [];
        foreach ($regions as $region) {
            $depts = [];
            foreach ($region['depts'] as $code) {
                $depts[] = [
                    'code' => $code,
                    'nom' => $departements[$code] ?? $code,
                    'url' => route('znieff.index', ['dept' => $code]),
                ];
            }
            $liens[] = [
                'code' => $region['code'],
                'nom' => $region['nom'],
                'departements' => $depts,
            ];
        }

        return $liens;
    }
}
