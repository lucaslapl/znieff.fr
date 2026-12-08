<?php

namespace App\Http\Controllers;

use App\Models\AireProtegee;
use App\Models\Commune;
use App\Models\NaturaSite;
use App\Models\Zonage;
use App\Support\Chapeaux;
use App\Support\Especes;
use App\Support\Recherche;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Recherche transverse (searchbar de l'accueil, itération d) : un
 * terme peut désigner une commune (nom exact — redirection directe
 * vers sa fiche, la promesse « par commune » du portail), un zonage
 * ZNIEFF (identifiant national ou ancien numéro régional : 8526 →
 * 230009093), un site Natura 2000, une aire protégée, une espèce
 * (cd_ref TAXREF ou nom exact — jamais une espèce sensible ni
 * confidentielle, filtre posé côté requête dans App\Support\Especes)
 * ou un département (« Eure », « 27 »). Sinon : page de résultats
 * par section, reprenant les mêmes clauses indexées que les listes.
 *
 * Page fonctionnelle, hors sitemap, noindex (pas de contenu dupliqué
 * pour les moteurs). Aucun calcul spatial : uniquement les pivots.
 */
class RechercheController extends Controller
{
    private const PAR_SECTION = 12;

    /** Autocomplétion : seuil de lettres et nombre de suggestions par section. */
    private const SUGGEST_MIN = 3;

    private const PAR_SUGGESTION = 5;

    /** Types de suggestions possibles (liste blanche du paramètre ?types=). */
    private const TYPES_SUGGESTION = ['dept', 'commune', 'espece', 'espece_sensible', 'znieff', 'natura', 'ap'];

    /**
     * Autocomplétion de la searchbar (liste déroulante dynamique) : JSON
     * borné (5 suggestions par section) dès 3 lettres, mis en cache 5 min
     * et throttlé côté route. Mêmes clauses que la page de résultats ; les
     * espèces passent par Especes::rechercheEspeces (filtre absolu
     * sensibilités/confidentielles posé côté requête) et les espèces
     * sensibles SINP par Especes::rechercheEspecesSensibles (nom public
     * uniquement, lien externe INPN, jamais de donnée de présence).
     *
     * ?types=espece,espece_sensible restreint la prévisualisation aux
     * sections demandées (barres des pages de liste : /especes ne suggère
     * que des espèces, /communes que des communes…). Sans le paramètre :
     * toutes les sections (searchbar transverse de l'accueil).
     */
    public function suggestions(Request $request): JsonResponse
    {
        $q = Recherche::terme($request->query('q'));

        if (mb_strlen($q) < self::SUGGEST_MIN) {
            return response()->json(['q' => $q, 'sections' => []]);
        }

        $types = $this->typesDemandes($request->query('types'));

        // Cache PAR SECTION (clé = terme + type) : une recherche restreinte
        // (?types=espece de la barre /especes) réutilise les entrées déjà
        // calculées par la searchbar transverse de l'accueil, et inversement.
        $inclus = fn (string $t): bool => $types === null || in_array($t, $types, true);
        $cle = fn (string $t): string => 'portail:suggest:'.md5(mb_strtolower($q).'|'.$t);
        $parSection = fn (string $t, callable $calcul): array => Cache::remember($cle($t), 300, $calcul) ?? [];

        /** @var array<int, array{type: string, label: string, sous: string, url: string}> $sections */
        $sections = [];

        if ($inclus('dept')) {
            // Calcul local (boucle sur la config des départements), hors cache.
            $dept = Recherche::deptDuTerme($q);
            if ($dept !== null) {
                $sections[] = ['type' => 'dept', 'label' => $dept['nom'].' ('.$dept['code'].')', 'sous' => 'Département — voir ses communes', 'url' => '/communes?dept='.$dept['code']];
            }
        }

        if ($inclus('commune')) {
            foreach ($parSection('commune', fn () => $this->communes($q, self::PAR_SUGGESTION)) as $c) {
                $sections[] = ['type' => 'commune', 'label' => $c['nom'], 'sous' => $c['dept'].($c['reg_nom'] !== null ? ' · '.$c['reg_nom'] : '').' · INSEE '.$c['insee'], 'url' => route('commune.show', $c['slug'])];
            }
        }

        if ($inclus('espece')) {
            foreach ($parSection('espece', fn () => Especes::rechercheEspeces($q, self::PAR_SUGGESTION)) as $e) {
                $sections[] = [
                    'type' => 'espece',
                    'label' => $e['nom'],
                    'sous' => trim(($e['vern'] !== null ? $e['vern'].' · ' : '').($e['groupe'] ?? '').' · '.$e['nbZonages'].' ZNIEFF'),
                    'url' => route('espece.show', $e['cd_ref']),
                ];
            }
        }

        // Espèce sensible (SINP v18) : le NOM est public, on le suggère
        // avec renvoi vers la fiche INPN (lien externe) — jamais de
        // donnée de présence (pas de compteur, pas de fiche interne).
        // Jamais un taxon `confidentielle` (filtre côté requête).
        if ($inclus('espece_sensible')) {
            foreach ($parSection('espece_sensible', fn () => Especes::rechercheEspecesSensibles($q, self::PAR_SUGGESTION)) as $e) {
                $sections[] = [
                    'type' => 'espece_sensible',
                    'label' => $e['nom'].($e['vern'] !== null ? ' · '.$e['vern'] : ''),
                    'sous' => trim(($e['groupe'] ?? '').' · espèce sensible — données de présence non diffusées · fiche INPN ↗'),
                    'url' => $e['url_inpn'],
                    'externe' => true,
                ];
            }
        }

        if ($inclus('znieff')) {
            foreach ($parSection('znieff', fn () => $this->zonages($q, self::PAR_SUGGESTION)) as $z) {
                $sections[] = ['type' => 'znieff', 'label' => $z['nom'], 'sous' => 'ZNIEFF '.($z['famille'] === 'z1' ? 'I' : 'II').' · '.$z['id'], 'url' => route('znieff.show', $z['id'])];
            }
        }

        if ($inclus('natura')) {
            foreach ($parSection('natura', fn () => $this->natura($q, self::PAR_SUGGESTION)) as $s) {
                $sections[] = ['type' => 'natura', 'label' => $s['nom'], 'sous' => 'Natura 2000 '.$s['type'].' · '.$s['code'], 'url' => route('natura.show', $s['code'])];
            }
        }

        if ($inclus('ap')) {
            foreach ($parSection('ap', fn () => $this->aires($q, self::PAR_SUGGESTION)) as $a) {
                $sections[] = ['type' => 'ap', 'label' => $a['nom'], 'sous' => 'Aire protégée '.$a['type_code'].' · '.$a['id'], 'url' => route('ap.show', $a['id'])];
            }
        }

        // Cache navigateur 5 min (par URL = terme + types) : les termes
        // déjà saisis reviennent instantanément, sans spinner ni requête.
        return response()->json(['q' => $q, 'sections' => $sections])
            ->header('Cache-Control', 'private, max-age=300');
    }

    /**
     * Types de suggestions demandés (?types=a,b) : intersectés avec la
     * liste blanche et triés (clé de cache stable). Null si le paramètre
     * est absent (toutes les sections) ; tableau vide si présent mais
     * sans aucun type valide (aucune section).
     *
     * @return array<int, string>|null
     */
    private function typesDemandes(mixed $types): ?array
    {
        if (! is_string($types)) {
            return null;
        }

        $demandes = array_values(array_intersect(
            self::TYPES_SUGGESTION,
            array_map('trim', explode(',', $types)),
        ));
        sort($demandes);

        return $demandes;
    }

    public function index(Request $request): Response|RedirectResponse
    {
        $q = Recherche::terme($request->query('q'));

        if ($q === '') {
            return $this->page('', null, [], [], [], [], [], [], 0);
        }

        // ?tous=1 (« Tous les résultats » de l'autocomplétion de la
        // searchbar) : JAMAIS de redirection vers une fiche, même sur
        // correspondance exacte — l'utilisateur demande explicitement
        // la liste de tous les résultats.
        $tous = $request->boolean('tous');

        if (! $tous) {
            // Correspondance exacte → la fiche (commune d'abord : c'est
            // l'entrée principale du portail).
            $commune = $this->communeExacte($q);
            if ($commune !== null) {
                return redirect()->route('commune.show', $commune->slug);
            }

            if (Recherche::estIdentifiantZnieff($q)) {
                /** @var Zonage|null $zonage */
                $zonage = Zonage::query()
                    ->where(fn ($w) => $w->where('id', $q)->orWhere('num_regional', $q))
                    ->first(['id']);

                if ($zonage !== null) {
                    return redirect()->route('znieff.show', $zonage->id);
                }
            }

            if (Recherche::estCodeInpn($q)) {
                $code = strtoupper($q);

                /** @var NaturaSite|null $site */
                $site = NaturaSite::query()->where('code', $code)->first(['code']);
                if ($site !== null) {
                    return redirect()->route('natura.show', $site->code);
                }

                /** @var AireProtegee|null $aire */
                $aire = AireProtegee::query()->where('id', $code)->first(['id']);
                if ($aire !== null) {
                    return redirect()->route('ap.show', $aire->id);
                }
            }

            // Espèce : cd_ref TAXREF exact ou nom exact (vernaculaire compris).
            // Jamais de redirection vers une espèce sensible (SINP v18) ni
            // confidentielle : le filtre est posé côté requête dans
            // Especes::especeExacte (la page de résultats affiche alors le
            // nom de l'espèce sensible avec renvoi INPN, sans donnée de
            // présence).
            $cdRef = Especes::especeExacte($q);
            if ($cdRef !== null) {
                return redirect()->route('espece.show', $cdRef);
            }
        }

        // Résultats par section (mêmes clauses que les listes).
        $dept = Recherche::deptDuTerme($q);

        $communes = $this->communes($q, self::PAR_SECTION + 1);
        $zonages = $this->zonages($q, self::PAR_SECTION + 1);
        $natura = $this->natura($q, self::PAR_SECTION + 1);
        $aires = $this->aires($q, self::PAR_SECTION + 1);
        $especes = Especes::rechercheEspeces($q, self::PAR_SECTION + 1);
        $especesSensibles = Especes::rechercheEspecesSensibles($q, self::PAR_SECTION + 1);

        $total = count($communes) + count($zonages) + count($natura) + count($aires) + count($especes) + count($especesSensibles) + ($dept !== null ? 1 : 0);

        return $this->page($q, $dept, $communes, $zonages, $natura, $aires, $especes, $especesSensibles, $total);
    }

    // ------------------------------------------------------------------
    // Sections
    // ------------------------------------------------------------------

    /** Commune dont le slug normalisé correspond exactement au terme. */
    private function communeExacte(string $q): ?Commune
    {
        $slug = Recherche::slug($q);
        if ($slug === '' || is_numeric($slug)) {
            return null;
        }

        /** @var Commune|null $commune */
        $commune = Commune::query()->where('slug', $slug)->first(['slug']);

        return $commune;
    }

    /**
     * Communes correspondantes (nom sans accents ni casse, code INSEE,
     * code postal), triées par nom. Colonnes de la liste complète.
     *
     * @return array<int, array{insee: string, slug: string, nom: string, dept: string, reg_nom: ?string, population: ?string, nbZonages: int, nbNatura: int, nbAp: int, has_abc: bool}>
     */
    private function communes(string $q, int $limite): array
    {
        $slug = Recherche::slug($q);
        $insee = str_replace(' ', '', $q);

        // Page de résultats d'abord (LIMIT), compteurs agrégés ENSUITE sur
        // ce petit jeu (whereIn) — jamais une sous-requête scalaire withCount
        // évaluée pour chaque ligne filtrée de la table communes.
        $query = Commune::query()
            ->where(function ($w) use ($q, $slug, $insee) {
                Recherche::nomContient($w, 'nom', $q);
                $w->orWhere('slug', 'like', '%'.$slug.'%')
                    ->orWhere('insee', 'like', $insee.'%')
                    ->orWhere('codes_postaux', 'like', $insee.'%')
                    ->orWhere('codes_postaux', 'like', '%,'.$insee.'%');
            });
        // « cour » : les communes commençant par le terme d'abord.
        Recherche::ordreCommencePar($query, ['nom', 'slug'], $q);
        $rows = $query->orderBy('nom')
            ->limit($limite)
            ->get(['insee', 'slug', 'nom', 'dept', 'reg_nom', 'population', 'has_abc']);

        if ($rows->isEmpty()) {
            return [];
        }

        $insees = $rows->pluck('insee')->all();
        $nbZonages = DB::table('zonage_communes')->whereIn('insee', $insees)
            ->groupBy('insee')
            ->select('insee', DB::raw('count(distinct zonage_id) as n'))
            ->pluck('n', 'insee');
        $nbNatura = DB::table('natura_communes')->whereIn('insee', $insees)
            ->groupBy('insee')
            ->select('insee', DB::raw('count(distinct site_code) as n'))
            ->pluck('n', 'insee');
        $nbAp = DB::table('ap_communes')->whereIn('insee', $insees)
            ->groupBy('insee')
            ->select('insee', DB::raw('count(distinct ap_id) as n'))
            ->pluck('n', 'insee');

        return $rows->map(fn (Commune $c) => [
            'insee' => $c->insee,
            'slug' => $c->slug,
            'nom' => $c->nom,
            'dept' => $c->dept,
            'reg_nom' => $c->reg_nom,
            'population' => $c->population !== null ? Chapeaux::nombre($c->population, 0) : null,
            'nbZonages' => (int) ($nbZonages[$c->insee] ?? 0),
            'nbNatura' => (int) ($nbNatura[$c->insee] ?? 0),
            'nbAp' => (int) ($nbAp[$c->insee] ?? 0),
            'has_abc' => (bool) $c->has_abc,
        ])->all();
    }

    /**
     * ZNIEFF correspondantes (identifiant exact ou nom), par superficie.
     *
     * @return array<int, array{id: string, famille: string, badge: string, nom: string, num_regional: ?string, superficie_ha: ?string, nbCommunes: int, maj: ?string}>
     */
    private function zonages(string $q, int $limite): array
    {
        $query = Zonage::query()
            ->where(function ($w) use ($q) {
                if (Recherche::estIdentifiantZnieff($q)) {
                    $w->where('id', $q)->orWhere('num_regional', $q);
                }
                Recherche::nomContient($w, 'nom', $q);
            });
        Recherche::ordreCommencePar($query, ['nom'], $q);
        $rows = $query->orderByDesc('superficie_ha')
            ->limit($limite)
            ->get(['id', 'famille', 'nom', 'num_regional', 'superficie_ha', 'date_modif_geo']);

        if ($rows->isEmpty()) {
            return [];
        }

        // Compteur agrégé une fois pour la page (voir communes()).
        $nbCommunes = DB::table('zonage_communes')
            ->whereIn('zonage_id', $rows->pluck('id')->all())
            ->groupBy('zonage_id')
            ->select('zonage_id', DB::raw('count(*) as n'))
            ->pluck('n', 'zonage_id');

        return $rows->map(fn (Zonage $z) => [
            'id' => $z->id,
            'famille' => $z->famille,
            'badge' => $z->badgeClasse(),
            'nom' => $z->nom,
            'num_regional' => $z->num_regional,
            'superficie_ha' => $z->superficie_ha !== null ? Chapeaux::ha($z->superficie_ha) : null,
            'nbCommunes' => (int) ($nbCommunes[$z->id] ?? 0),
            'maj' => Chapeaux::date($z->date_modif_geo?->toDateString()),
        ])->all();
    }

    /**
     * Sites Natura 2000 correspondants (code exact ou nom).
     *
     * @return array<int, array{code: string, type: string, nom: string, superficie_ha: ?string, nbCommunes: int, maj: ?string}>
     */
    private function natura(string $q, int $limite): array
    {
        $query = NaturaSite::query()
            ->where(function ($w) use ($q) {
                if (Recherche::estCodeInpn($q)) {
                    $w->where('code', strtoupper($q));
                }
                Recherche::nomContient($w, 'nom', $q);
            });
        Recherche::ordreCommencePar($query, ['nom'], $q);
        $rows = $query->orderByDesc('superficie_ha')
            ->limit($limite)
            ->get(['code', 'type', 'nom', 'superficie_ha', 'date_modif_geo']);

        if ($rows->isEmpty()) {
            return [];
        }

        $nbCommunes = DB::table('natura_communes')
            ->whereIn('site_code', $rows->pluck('code')->all())
            ->groupBy('site_code')
            ->select('site_code', DB::raw('count(*) as n'))
            ->pluck('n', 'site_code');

        return $rows->map(fn (NaturaSite $s) => [
            'code' => $s->code,
            'type' => strtoupper((string) $s->type),
            'nom' => $s->nom,
            'superficie_ha' => $s->superficie_ha !== null ? Chapeaux::ha($s->superficie_ha) : null,
            'nbCommunes' => (int) ($nbCommunes[$s->code] ?? 0),
            'maj' => Chapeaux::date($s->date_modif_geo?->toDateString()),
        ])->all();
    }

    /**
     * Aires protégées correspondantes (identifiant exact ou nom).
     *
     * @return array<int, array{id: string, type_code: string, type_nom: ?string, nom: string, superficie_ha: ?string, nbCommunes: int, maj: ?string}>
     */
    private function aires(string $q, int $limite): array
    {
        $query = AireProtegee::query()
            ->where(function ($w) use ($q) {
                if (Recherche::estCodeInpn($q)) {
                    $w->where('id', strtoupper($q));
                }
                Recherche::nomContient($w, 'nom', $q);
            });
        Recherche::ordreCommencePar($query, ['nom'], $q);
        $rows = $query->orderByDesc('superficie_ha')
            ->limit($limite)
            ->get(['id', 'type_code', 'type_nom', 'nom', 'superficie_ha', 'date_modif_geo']);

        if ($rows->isEmpty()) {
            return [];
        }

        $nbCommunes = DB::table('ap_communes')
            ->whereIn('ap_id', $rows->pluck('id')->all())
            ->groupBy('ap_id')
            ->select('ap_id', DB::raw('count(*) as n'))
            ->pluck('n', 'ap_id');

        return $rows->map(fn (AireProtegee $a) => [
            'id' => $a->id,
            'type_code' => (string) $a->type_code,
            'type_nom' => (string) $a->type_nom,
            'nom' => $a->nom,
            'superficie_ha' => $a->superficie_ha !== null ? Chapeaux::ha($a->superficie_ha) : null,
            'nbCommunes' => (int) ($nbCommunes[$a->id] ?? 0),
            'maj' => Chapeaux::date($a->date_modif_geo?->toDateString()),
        ])->all();
    }

    // ------------------------------------------------------------------
    // Rendu
    // ------------------------------------------------------------------

    /**
     * Page de résultats (ou formulaire si terme vide).
     *
     * @param  array<int, array{insee: string, slug: string, nom: string, dept: string, reg_nom: ?string, population: ?string, nbZonages: int, nbNatura: int, nbAp: int, has_abc: bool}>  $communes
     * @param  array<int, array{id: string, famille: string, badge: string, nom: string, num_regional: ?string, superficie_ha: ?string, nbCommunes: int, maj: ?string}>  $zonages
     * @param  array<int, array{code: string, type: string, nom: string, superficie_ha: ?string, nbCommunes: int, maj: ?string}>  $natura
     * @param  array<int, array{id: string, type_code: string, type_nom: string, nom: string, superficie_ha: ?string, nbCommunes: int, maj: ?string}>  $aires
     * @param  array<int, array{cd_ref: int, nom: string, vern: ?string, groupe: ?string, nbZonages: int, nbSites: int}>  $especes
     * @param  array<int, array{cd_ref: int, nom: string, vern: ?string, groupe: ?string, url_inpn: string}>  $especesSensibles
     */
    private function page(
        string $q,
        ?array $dept,
        array $communes,
        array $zonages,
        array $natura,
        array $aires,
        array $especes,
        array $especesSensibles,
        int $total,
    ): Response {
        return Inertia::render('Recherche/Index', [
            'meta' => [
                'title' => $q !== '' ? sprintf('Recherche « %s »', $q) : 'Rechercher sur le portail',
                'description' => 'Rechercher une commune, une ZNIEFF, un site Natura 2000, une aire protégée, une espèce ou un département — inventaire ZNIEFF et patrimoine naturel par commune.',
                'noindex' => true,
            ],
            'q' => $q,
            'dept' => $dept,
            'communes' => array_slice($communes, 0, self::PAR_SECTION),
            'zonages' => array_slice($zonages, 0, self::PAR_SECTION),
            'natura' => array_slice($natura, 0, self::PAR_SECTION),
            'aires' => array_slice($aires, 0, self::PAR_SECTION),
            'especes' => array_slice($especes, 0, self::PAR_SECTION),
            // espèces sensibles (SINP v18) : nom uniquement, renvoi fiche INPN,
            // aucune donnée de présence — pas de lien « tous les résultats »
            // (la liste /especes les exclut volontairement)
            'especesSensibles' => array_slice($especesSensibles, 0, self::PAR_SECTION),
            // une section qui dépasse 12 résultats : lien vers la liste complète filtrée
            'plus' => [
                'communes' => count($communes) > self::PAR_SECTION,
                'zonages' => count($zonages) > self::PAR_SECTION,
                'natura' => count($natura) > self::PAR_SECTION,
                'aires' => count($aires) > self::PAR_SECTION,
                'especes' => count($especes) > self::PAR_SECTION,
            ],
            'total' => $total,
        ]);
    }
}
