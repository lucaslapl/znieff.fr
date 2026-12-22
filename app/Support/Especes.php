<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Lecture des données naturalistes INPN pour les fiches (paginées serveur,
 * convention AGENTS.md : jamais de liste complète envoyée au client).
 *
 * RÈGLE ABSOLUE (politique INPN/MNHN, identique à l'Observatoire des ABC) :
 * les espèces ZNIEFF marquées `confidentielle` (flag REF_ESPECE) OU présentes
 * dans le référentiel de sensibilité SINP v18 (`sensibilite_especes`, pour
 * le département de la zone affichée — pré-liste nationale comprise) ne
 * sont JAMAIS affichées ni comptées. Les filtres sont posés ICI, côté
 * requête — pas côté affichage — et s'appliquent aux listes comme aux
 * compteurs. Toute lecture de `znieff_especes` du site passe par cette
 * classe.
 *
 * NUANCE (recherche transverse uniquement) : le NOM d'un taxon sensible
 * SINP v18 est une donnée publique (TAXREF) — il peut apparaître dans la
 * recherche (suggestions + page de résultats) via rechercheEspecesSensibles,
 * avec renvoi vers la fiche INPN, mais JAMAIS avec une donnée de présence
 * (pas de compteur, pas de zonage, pas de commune, pas de lien interne
 * /espece/{cd_ref}). Un taxon flagué `confidentielle` n'apparaît nulle part,
 * même pas son nom.
 *
 * Les valeurs sont re-mappées en tableaux PHP typés : les fiches Inertia ne
 * reçoivent jamais de modèles.
 */
final class Especes
{
    /**
     * Espèces déterminantes d'une ZNIEFF, paginées, triées par groupe
     * taxonomique puis nom — hors espèces confidentielles (filtre absolu).
     * Filtre optionnel par groupe taxonomique (sous-onglets de la fiche :
     * le filtre reste posé côté serveur, la pagination avec).
     * `vern` : nom vernaculaire officiel TAXREF (MNHN) ; null quand le
     * référentiel n'en a pas — la fiche retombe alors sur le latin.
     * `fiche` : le taxon a-t-il une page publique /espece/{cd_ref} ? Non
     * quand il est sensible dans un AUTRE département (masqué globalement,
     * pas de localisation indirecte) ou absent de taxons_ref : la liste ne
     * rend pas de lien mort.
     *
     * @return array{total: int, page: int, derniere: int, items: array<int, array{cd_ref: int, nom: string, vern: ?string, groupe: string, fiche: bool}>}
     */
    public static function especesZonagePagine(string $zonageId, int $page, int $parPage, ?string $groupe = null): array
    {
        $query = self::znieffVisibles(self::deptsZonage($zonageId))
            ->where('zonage_id', $zonageId)
            ->where('determinante', true)
            ->when($groupe !== null && $groupe !== '' && $groupe !== 'Tous', function ($q) use ($groupe) {
                // M11 : même normalisation que les onglets (groupesZonage) —
                // « Autres » couvre NULL, vide et libellé « Autres », et le
                // compteur de l'onglet égale le résultat du clic.
                $q->whereRaw(self::groupeNormaliseSql().' = ?', [$groupe]);
            });

        // Une espèce citée peut apparaître sur plusieurs lignes REF_ESPECE
        // (synonymes résolus vers le même cd_ref) : on compte et on liste
        // les taxons DISTINCTS, sur la même clé (voir cleTaxon) — la liste
        // ne doit jamais afficher plus de lignes que le compteur.
        $total = (int) (clone $query)
            ->selectRaw('COUNT(DISTINCT '.self::cleTaxon().') AS aggregate')
            ->value('aggregate');
        $derniere = max(1, (int) ceil($total / $parPage));
        $page = min(max(1, $page), $derniere);

        // Un taxon = une ligne : GROUP BY sur la clé avec une valeur
        // déterministe par colonne (MIN), équivalent portable d'un
        // DISTINCT ON — un simple DISTINCT sur les 4 colonnes afficherait
        // un même taxon plusieurs fois (noms cités différents).
        $items = (clone $query)
            ->groupByRaw(self::cleTaxon())
            ->selectRaw('MIN(cd_ref) AS cd_ref, MIN(nom_cite) AS nom_cite, MIN(nom_vernaculaire) AS nom_vernaculaire, MIN(groupe_taxo) AS groupe_taxo')
            ->orderByRaw('MIN(groupe_taxo)')
            ->orderByRaw('MIN(nom_cite)')
            ->forPage($page, $parPage)
            ->get()
            ->map(fn ($r) => (object) [
                'cd_ref' => (int) $r->cd_ref,
                'nom' => self::textePur((string) $r->nom_cite),
                'vern' => $r->nom_vernaculaire !== null && $r->nom_vernaculaire !== '' ? (string) $r->nom_vernaculaire : null,
                'groupe' => self::groupe($r->groupe_taxo),
            ])
            ->all();

        // Fiches publiques : une seule requête pour la page (25 cd_ref) —
        // hors taxons sensibles (référentiel SINP, tous départements) et
        // confidentiels ; ces espèces restent listées mais non cliquables.
        $fiches = $items === [] ? [] : array_flip(
            self::requeteVisibles()
                ->whereIn('cd_ref', array_map(fn ($r) => $r->cd_ref, $items))
                ->pluck('cd_ref')
                ->map(fn ($v) => (int) $v)
                ->all(),
        );
        $items = array_map(fn ($r) => (array) $r + ['fiche' => isset($fiches[$r->cd_ref])], $items);

        return [
            'total' => $total,
            'page' => $page,
            'derniere' => $derniere,
            'items' => $items,
        ];
    }

    /**
     * Groupes taxonomiques des espèces déterminantes visibles d'une ZNIEFF,
     * avec leur nombre — alimentent les sous-onglets de la fiche.
     *
     * @return array<int, array{groupe: string, n: int}>
     */
    public static function groupesZonage(string $zonageId): array
    {
        // M11 : GROUP BY sur la valeur NORMALISÉE (voir groupeNormaliseSql)
        // — NULL, '' et le libellé « Autres » ne font plus qu'UN onglet,
        // et son compteur est identique au résultat du clic (avant :
        // jusqu'à 3 onglets « Autres » dupliqués, clés Vue en double).
        $groupeSql = self::groupeNormaliseSql();

        return self::znieffVisibles(self::deptsZonage($zonageId))
            ->where('zonage_id', $zonageId)
            ->where('determinante', true)
            ->groupByRaw($groupeSql)
            // Même clé de dédoublonnage que especesZonagePagine (voir cleTaxon).
            ->selectRaw($groupeSql.' AS groupe, COUNT(DISTINCT '.self::cleTaxon().') AS n')
            ->orderBy('groupe')
            ->get()
            ->map(fn ($r) => ['groupe' => (string) $r->groupe, 'n' => (int) $r->n])
            ->all();
    }

    /**
     * Nombre total d'espèces déterminantes visibles d'une ZNIEFF (taxons
     * distincts, hors confidentielles/sensibles) : alimente le chapeau
     * « N espèces déterminantes » et le bouton « Tous ». Calculé
     * directement (et non par somme des compteurs par groupe) : un taxon
     * présent dans plusieurs groupes taxonomiques n'y est compté qu'une fois.
     */
    public static function compteEspecesZonage(string $zonageId): int
    {
        return (int) self::znieffVisibles(self::deptsZonage($zonageId))
            ->where('zonage_id', $zonageId)
            ->where('determinante', true)
            ->selectRaw('COUNT(DISTINCT '.self::cleTaxon().') AS aggregate')
            ->value('aggregate');
    }

    /**
     * Espèces du formulaire standard (FSD) d'un site Natura 2000, paginées,
     * triées par nom scientifique. Le groupe optionnel distingue les espèces
     * des directives (Habitats annexe II / Oiseaux annexe I) des autres
     * espèces FSD ; null conserve la liste complète pour l'API existante.
     * Hors taxons sensibles (SINP v18, appréciée aux départements du site)
     * et confidentiels : mêmes filtres absolus que les listes ZNIEFF, posés
     * côté requête (liste ET compteur) dans naturaVisibles.
     *
     * @param  string|null  $groupe  « directives », « autres » ou null pour toutes
     * @return array{total: int, page: int, derniere: int, items: array<int, array{code_n2000: string, nom_scientifique: ?string, nom_vernaculaire: ?string, taxgroup: ?string, annexe_ii: bool, annexe_1: bool, prioritaire: bool, presences: ?string}>}
     */
    public static function especesNaturaPagine(string $siteCode, int $page, int $parPage, ?string $groupe = null): array
    {
        $query = self::naturaVisibles(self::deptsSiteNatura($siteCode))
            ->where('site_code', $siteCode);

        if ($groupe === 'directives') {
            $query->where(function (Builder $q): void {
                $q->where('annexe_ii', true)->orWhere('annexe_1', true);
            });
        } elseif ($groupe === 'autres') {
            $query->where('annexe_ii', false)->where('annexe_1', false);
        } elseif ($groupe !== null) {
            throw new \InvalidArgumentException("Groupe d'espèces Natura inconnu : {$groupe}");
        }

        return self::paginer($query, $page, $parPage, [
            'code_n2000', 'nom_scientifique', 'nom_vernaculaire', 'taxgroup',
            'annexe_ii', 'annexe_1', 'prioritaire', 'presences',
        ], function ($r): array {
            return [
                'code_n2000' => (string) $r->code_n2000,
                'nom_scientifique' => $r->nom_scientifique !== null ? (string) $r->nom_scientifique : null,
                'nom_vernaculaire' => $r->nom_vernaculaire !== null && $r->nom_vernaculaire !== '' ? (string) $r->nom_vernaculaire : null,
                'taxgroup' => $r->taxgroup !== null ? (string) $r->taxgroup : null,
                'annexe_ii' => (bool) $r->annexe_ii,
                'annexe_1' => (bool) $r->annexe_1,
                'prioritaire' => (bool) $r->prioritaire,
                'presences' => $r->presences !== null ? (string) $r->presences : null,
            ];
        }, ['nom_scientifique', 'code_n2000']);
    }

    /**
     * Habitats d'intérêt communautaire d'un site Natura 2000, paginés,
     * triés par code EUR.
     *
     * @return array{total: int, page: int, derniere: int, items: array<int, array{cd_ue: string, nom: ?string, prioritaire: bool, cd_hab: ?string, representativite: ?string, conservation: ?string, evaluation_globale: ?string, cover: ?float, area: ?float}>}
     */
    public static function habitatsNaturaPagine(string $siteCode, int $page, int $parPage): array
    {
        $query = DB::table('natura_habitats')->where('site_code', $siteCode);

        return self::paginer($query, $page, $parPage, [
            'cd_ue', 'nom', 'prioritaire', 'cd_hab', 'representativite',
            'conservation', 'evaluation_globale', 'cover', 'area',
        ], function ($r): array {
            return [
                'cd_ue' => (string) $r->cd_ue,
                'nom' => $r->nom !== null && $r->nom !== '' ? (string) $r->nom : null,
                'prioritaire' => (bool) $r->prioritaire,
                'cd_hab' => $r->cd_hab !== null && $r->cd_hab !== '' ? (string) $r->cd_hab : null,
                'representativite' => $r->representativite !== null ? (string) $r->representativite : null,
                'conservation' => $r->conservation !== null ? (string) $r->conservation : null,
                'evaluation_globale' => $r->evaluation_globale !== null ? (string) $r->evaluation_globale : null,
                'cover' => $r->cover !== null ? (float) $r->cover : null,
                'area' => $r->area !== null ? (float) $r->area : null,
            ];
        }, ['cd_ue']);
    }

    /**
     * Compteurs d'une commune (fiche commune) : nombre d'espèces
     * déterminantes par ZNIEFF touchant la commune et nombres d'espèces /
     * habitats par site Natura 2000 — tous hors taxons sensibles SINP v18
     * et confidentiels (filtres absolus posés côté requête, comptage
     * compris, dans znieffVisibles / naturaVisibles).
     *
     * M10 : alignés sur les listes des fiches zone/site — sensibilité
     * appréciée sur les départements de la ZONE (ou du site), pas ceux de
     * la commune consultée (une zone interdépartementale avait un compteur
     * différent selon la commune depuis laquelle on la regardait) ; même
     * clé de comptage que les listes (compteEspecesZonage / cleTaxon pour
     * les ZNIEFF, lignes brutes comme paginer() pour Natura).
     *
     * @return array{znieff: array<array-key, int>, natura_especes: array<array-key, int>, natura_habitats: array<array-key, int>}
     */
    public static function compteursCommune(string $insee): array
    {
        $znieff = [];
        foreach (DB::table('zonage_communes')->where('insee', $insee)->pluck('zonage_id') as $zid) {
            // Même compteur que le chapeau « N espèces déterminantes » de
            // la fiche zone (compteEspecesZonage) — filtres inclus.
            $n = self::compteEspecesZonage($zid);
            if ($n > 0) {
                $znieff[$zid] = $n;
            }
        }

        $naturaEsp = [];
        $naturaHab = [];
        foreach (DB::table('natura_communes')->where('insee', $insee)->pluck('site_code') as $sid) {
            // Même total que la liste du site (especesNaturaPagine via
            // paginer() : lignes brutes, pas de DISTINCT code_n2000).
            $n = (int) self::naturaVisibles(self::deptsSiteNatura($sid))
                ->where('site_code', $sid)
                ->count();
            if ($n > 0) {
                $naturaEsp[$sid] = $n;
            }
            // Idem pour les habitats (habitatsNaturaPagine : lignes brutes).
            $h = (int) DB::table('natura_habitats')->where('site_code', $sid)->count();
            if ($h > 0) {
                $naturaHab[$sid] = $h;
            }
        }

        return [
            'znieff' => $znieff,
            'natura_especes' => $naturaEsp,
            'natura_habitats' => $naturaHab,
        ];
    }

    // ------------------------------------------------------------------
    // Fiche espèce (statuts BDC v18 + référentiel TAXREF v18)
    // ------------------------------------------------------------------

    /**
     * Requête des taxons ayant une fiche publique : présents dans taxons_ref,
     * JAMAIS dans le référentiel de sensibilité v18 et jamais flaggés
     * `confidentielle` dans znieff_especes. Une espèce sensible n'a donc
     * aucune page dédiée (pas de localisation indirecte), où que ce soit.
     */
    public static function requeteVisibles(): Builder
    {
        return DB::table('taxons_ref as t')
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('sensibilite_especes as s')
                    ->whereColumn('s.cd_ref', 't.cd_ref');
            })
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('znieff_especes as e')
                    ->whereColumn('e.cd_ref', 't.cd_ref')
                    ->where('e.confidentielle', true);
            });
    }

    /** Le taxon a-t-il une fiche publique (/espece/{cd_ref}) ? */
    public static function especeVisible(int $cdRef): bool
    {
        return self::requeteVisibles()->where('t.cd_ref', $cdRef)->exists();
    }

    /**
     * Nom cited / vernaculaire / groupe d'un taxon, repli depuis
     * znieff_especes quand taxons_ref ne le couvre pas (hors périmètre
     * TAXREF). Hors espèces confidentielles.
     *
     * @return array{nom: string, vern: ?string, groupe: string}|null
     */
    public static function nomDepuisZnieff(int $cdRef): ?array
    {
        $r = DB::table('znieff_especes')
            ->where('cd_ref', $cdRef)
            ->where('confidentielle', false)
            ->orderBy('zonage_id')
            ->first(['nom_cite', 'nom_vernaculaire', 'groupe_taxo']);
        if ($r === null) {
            return null;
        }

        return [
            'nom' => self::textePur((string) $r->nom_cite),
            'vern' => $r->nom_vernaculaire !== null && $r->nom_vernaculaire !== '' ? (string) $r->nom_vernaculaire : null,
            'groupe' => self::groupe($r->groupe_taxo),
        ];
    }

    /**
     * Fiche TAXREF v18 d'un taxon (null si hors périmètre importé).
     *
     * @return array{cd_ref: int, nom_valide: ?string, groupe1: ?string, groupe2: ?string, habitat: ?string, presence_fr: ?string, present_om: bool, url_inpn: ?string}|null
     */
    public static function taxonRef(int $cdRef): ?array
    {
        $r = DB::table('taxons_ref')->where('cd_ref', $cdRef)->first();
        if ($r === null) {
            return null;
        }

        return [
            'cd_ref' => (int) $r->cd_ref,
            'nom_valide' => $r->nom_valide !== null && $r->nom_valide !== '' ? (string) $r->nom_valide : null,
            'groupe1' => $r->groupe1_inpn !== null && $r->groupe1_inpn !== '' ? (string) $r->groupe1_inpn : null,
            'groupe2' => $r->groupe2_inpn !== null && $r->groupe2_inpn !== '' ? (string) $r->groupe2_inpn : null,
            'habitat' => $r->habitat_libelle !== null && $r->habitat_libelle !== '' ? (string) $r->habitat_libelle : null,
            'presence_fr' => $r->presence_fr !== null && $r->presence_fr !== '' ? (string) $r->presence_fr : null,
            'present_om' => (bool) $r->present_om,
            'url_inpn' => $r->url_inpn !== null && $r->url_inpn !== '' ? (string) $r->url_inpn : null,
        ];
    }

    /**
     * Statuts de protection/réglementation (BDC v18) d'un taxon, groupés par
     * type de regroupement INPN (Protection, Liste rouge, Directives
     * européennes, Conventions…), triés par territoire puis type.
     *
     * @return array<int, array{regroupement: string, statuts: array<int, array{type: string, type_label: string, code: ?string, label: ?string, territoire: ?string, remarque: ?string, doc_url: ?string}>}>
     */
    public static function statutsEspece(int $cdRef): array
    {
        return DB::table('espece_statuts')
            ->where('cd_ref', $cdRef)
            ->orderBy('regroupement_type')
            ->orderBy('lb_adm_tr')
            ->orderBy('lb_type_statut')
            ->get(['cd_type_statut', 'lb_type_statut', 'regroupement_type', 'code_statut', 'label_statut', 'rq_statut', 'lb_adm_tr', 'doc_url'])
            ->groupBy('regroupement_type')
            ->map(fn ($rows, $regroupement) => [
                'regroupement' => (string) $regroupement,
                'statuts' => $rows->map(fn ($r) => [
                    'type' => (string) $r->cd_type_statut,
                    'type_label' => (string) $r->lb_type_statut,
                    'code' => $r->code_statut !== null && $r->code_statut !== '' ? (string) $r->code_statut : null,
                    'label' => $r->label_statut !== null && $r->label_statut !== '' ? (string) $r->label_statut : null,
                    'territoire' => $r->lb_adm_tr !== null && $r->lb_adm_tr !== '' ? (string) $r->lb_adm_tr : null,
                    'remarque' => $r->rq_statut !== null && $r->rq_statut !== '' ? self::textePur((string) $r->rq_statut) : null,
                    'doc_url' => $r->doc_url !== null && $r->doc_url !== '' ? (string) $r->doc_url : null,
                ])->values()->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * ZNIEFF du périmètre où le taxon est déterminant ET visible (hors
     * confidentielles, hors sensibilité v18 des départements de la zone),
     * paginées côté serveur, triées par nom de zone.
     *
     * @return array{total: int, page: int, derniere: int, items: array<int, array{id: string, nom: string, famille: string}>}
     */
    public static function zonagesEspecePagine(int $cdRef, int $page, int $parPage): array
    {
        $query = DB::table('znieff_especes as e')
            ->join('zonages as z', 'z.id', '=', 'e.zonage_id')
            ->where('e.cd_ref', $cdRef)
            ->where('e.determinante', true)
            ->where('e.confidentielle', false)
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('sensibilite_especes as s')
                    ->whereColumn('s.cd_ref', 'e.cd_ref')
                    ->where(function ($w) {
                        $w->whereNull('s.cd_dept') // pré-liste nationale
                            ->orWhereIn('s.cd_dept', function ($q2) {
                                $q2->select('c.dept')
                                    ->from('zonage_communes as p')
                                    ->join('communes as c', 'c.insee', '=', 'p.insee')
                                    ->whereColumn('p.zonage_id', 'e.zonage_id');
                            });
                    });
            });

        $total = (int) (clone $query)->distinct()->count('z.id');
        $derniere = max(1, (int) ceil($total / $parPage));
        $page = min(max(1, $page), $derniere);

        $items = (clone $query)
            ->distinct()
            ->orderBy('z.nom')
            ->forPage($page, $parPage)
            ->get(['z.id', 'z.nom', 'z.famille'])
            ->map(fn ($r) => ['id' => (string) $r->id, 'nom' => (string) $r->nom, 'famille' => (string) $r->famille])
            ->all();

        return [
            'total' => $total,
            'page' => $page,
            'derniere' => $derniere,
            'items' => $items,
        ];
    }

    /**
     * Recherche d'espèces visibles par nom (searchbar de l'accueil) :
     * nom valide TAXREF, nom cité ou vernaculaire ZNIEFF, nom du FSD
     * Natura 2000. UNIQUEMENT les taxons de requeteVisibles() — jamais
     * une espèce sensible (SINP v18) ni confidentielle : le filtre absolu
     * est posé ici, côté requête, comme pour toutes les lectures.
     *
     * @return array<int, array{cd_ref: int, nom: string, vern: ?string, groupe: ?string, nbZonages: int, nbSites: int}>
     */
    public static function rechercheEspeces(string $q, int $limite): array
    {
        $terme = '%'.$q.'%';
        $termeMin = '%'.mb_strtolower($q).'%';

        // Candidats issus des trois sources (UNION dédoublonne : un seul
        // balayage LIKE par table), puis filtre de visibilité posé sur ce
        // petit ensemble — au lieu d'un EXISTS corrélé évalué pour chaque
        // ligne balayée de taxons_ref.
        $parNom = DB::table('taxons_ref as t')
            ->where(function ($w) use ($terme, $termeMin) {
                self::likeInsensible($w, 't.nom_valide', $terme, $termeMin);
            })
            ->select('t.cd_ref');
        $parZnieff = DB::table('znieff_especes as e')
            ->where('e.confidentielle', false)
            ->where(function ($w) use ($terme, $termeMin) {
                self::likeInsensible($w, 'e.nom_cite', $terme, $termeMin);
                self::likeInsensible($w, 'e.nom_vernaculaire', $terme, $termeMin);
            })
            ->select('e.cd_ref');
        $parNatura = DB::table('natura_especes as n')
            ->where(function ($w) use ($terme, $termeMin) {
                self::likeInsensible($w, 'n.nom_scientifique', $terme, $termeMin);
                self::likeInsensible($w, 'n.nom_vernaculaire', $terme, $termeMin);
            })
            ->select('n.cd_ref');

        $query = self::requeteVisibles()
            ->whereIn('t.cd_ref', $parNom->union($parZnieff)->union($parNatura));
        self::ordreCommencePar($query, 't.nom_valide', $q);

        $cdRefs = $query->orderBy('t.nom_valide')
            ->limit($limite)
            ->pluck('t.cd_ref')
            ->map(fn ($cd) => (int) $cd)
            ->all();

        return self::taxonsEnrichis($cdRefs);
    }

    /**
     * Recherche de taxons SENSIBLES (présents dans le référentiel SINP v18)
     * correspondant au terme — réservée à l'encadré de la recherche
     * transverse (suggestions + page /recherche). Le nom du taxon est
     * public (TAXREF) : on le renvoie vers la fiche INPN, mais JAMAIS
     * aucune donnée de présence n'est lue ni renvoyée (pas de compteur,
     * pas de zonage, pas de commune, pas de lien interne /espece/{cd_ref}).
     * Un taxon flagué `confidentielle` dans znieff_especes est exclu ici
     * aussi — même son nom ne sort jamais. Filtres posés côté requête.
     * Correspondance : cd_ref exact si le terme est numérique, nom valide
     * TAXREF, nom vernaculaire/scientifique du FSD Natura ou nom
     * vernaculaire d'une citation ZNIEFF non confidentielle (le nom seul
     * est public, la citation ne l'est pas).
     *
     * @return array<int, array{cd_ref: int, nom: string, vern: ?string, groupe: ?string, url_inpn: string}>
     */
    public static function rechercheEspecesSensibles(string $q, int $limite): array
    {
        if ($q === '') {
            return [];
        }

        $terme = '%'.$q.'%';
        $termeMin = '%'.mb_strtolower($q).'%';

        // Candidats d'abord (UNION dédoublonné), puis filtres de
        // sensibilité sur ce petit ensemble. Avec des EXISTS corrélés sur
        // taxons_ref, PostgreSQL pouvait balayer les citations ZNIEFF pour
        // chaque taxon ; sur le référentiel France entière, c'était le
        // principal coût de l'autocomplétion. Les clauses de nom sont
        // strictement les mêmes qu'avant, et les filtres absolus restent
        // posés côté requête sur les candidats retenus.
        $parNom = DB::table('taxons_ref as t')
            ->where(function ($w) use ($terme, $termeMin) {
                self::likeInsensible($w, 't.nom_valide', $terme, $termeMin);
            })
            ->select('t.cd_ref');

        $parNatura = DB::table('natura_especes as n')
            ->whereNotNull('n.cd_ref')
            ->where(function ($w) use ($terme, $termeMin) {
                self::likeInsensible($w, 'n.nom_vernaculaire', $terme, $termeMin);
                self::likeInsensible($w, 'n.nom_scientifique', $terme, $termeMin);
            })
            ->select('n.cd_ref');

        $parZnieff = DB::table('znieff_especes as e')
            ->where('e.confidentielle', false)
            ->where(function ($w) use ($terme, $termeMin) {
                self::likeInsensible($w, 'e.nom_vernaculaire', $terme, $termeMin);
            })
            ->select('e.cd_ref');

        $candidats = $parNom->union($parNatura)->union($parZnieff);

        // Un cd_ref numérique est une correspondance exacte à part entière,
        // comme dans la requête précédente (et pas seulement un LIKE).
        if (ctype_digit($q)) {
            $candidats->union(
                DB::table('taxons_ref as t')
                    ->where('t.cd_ref', (int) $q)
                    ->select('t.cd_ref')
            );
        }

        $query = DB::table('taxons_ref as t')
            ->whereIn('t.cd_ref', $candidats)
            ->whereExists(function ($q2) {
                $q2->select(DB::raw(1))
                    ->from('sensibilite_especes as s')
                    ->whereColumn('s.cd_ref', 't.cd_ref');
            })
            ->whereNotExists(function ($q2) {
                $q2->select(DB::raw(1))
                    ->from('znieff_especes as e')
                    ->whereColumn('e.cd_ref', 't.cd_ref')
                    ->where('e.confidentielle', true);
            });

        self::ordreCommencePar($query, 't.nom_valide', $q);
        $rows = $query->orderBy('t.nom_valide')
            ->limit($limite)
            ->get(['t.cd_ref', 't.nom_valide', 't.groupe1_inpn', 't.groupe2_inpn', 't.url_inpn']);

        $cdRefs = $rows->map(fn ($r) => (int) $r->cd_ref)->all();
        if ($cdRefs === []) {
            return [];
        }

        // Nom vernaculaire public : FSD Natura d'abord, puis citation ZNIEFF
        // non confidentielle (mêmes sources que taxonsEnrichis).
        $verns = DB::table('natura_especes')
            ->whereIn('cd_ref', $cdRefs)
            ->whereNotNull('nom_vernaculaire')
            ->where('nom_vernaculaire', '!=', '')
            ->distinct()
            ->orderBy('cd_ref')
            ->orderBy('nom_vernaculaire')
            ->pluck('nom_vernaculaire', 'cd_ref');
        $vernsZnieff = DB::table('znieff_especes')
            ->whereIn('cd_ref', $cdRefs)
            ->where('confidentielle', false)
            ->whereNotNull('nom_vernaculaire')
            ->where('nom_vernaculaire', '!=', '')
            ->distinct()
            ->orderBy('cd_ref')
            ->orderBy('nom_vernaculaire')
            ->pluck('nom_vernaculaire', 'cd_ref');

        return $rows->map(function ($r) use ($verns, $vernsZnieff) {
            $cdRef = (int) $r->cd_ref;
            $vern = $verns[$cdRef] ?? $vernsZnieff[$cdRef] ?? null;
            $groupe = $r->groupe2_inpn !== null && $r->groupe2_inpn !== ''
                ? (string) $r->groupe2_inpn
                : ($r->groupe1_inpn !== null && $r->groupe1_inpn !== '' ? (string) $r->groupe1_inpn : null);

            return [
                'cd_ref' => $cdRef,
                'nom' => self::textePur((string) $r->nom_valide),
                'vern' => $vern !== null ? (string) $vern : null,
                'groupe' => $groupe,
                'url_inpn' => $r->url_inpn !== null && $r->url_inpn !== ''
                    ? (string) $r->url_inpn
                    : 'https://inpn.mnhn.fr/espece/cdref/'.$cdRef,
            ];
        })->all();
    }

    /**
     * Liste paginée des espèces visibles (page /especes) : filtre optionnel
     * ?q= par nom (scientifique TAXREF, nom cité/vernaculaire ZNIEFF, nom
     * du FSD Natura — LIKE insensible à la casse), tri alphabétique.
     * UNIQUEMENT les taxons de requeteVisibles() : jamais une espèce
     * sensible (SINP v18) ni confidentielle, filtre posé côté requête.
     *
     * @return array{total: int, page: int, derniere: int, items: array<int, array{cd_ref: int, nom: string, vern: ?string, groupe: ?string, nbZonages: int, nbSites: int}>}
     */
    public static function especesPagine(string $q, int $page, int $parPage): array
    {
        $query = self::requeteVisibles();

        if ($q !== '') {
            $terme = '%'.$q.'%';
            $termeMin = '%'.mb_strtolower($q).'%';
            $query->where(function ($w) use ($terme, $termeMin) {
                self::likeInsensible($w, 't.nom_valide', $terme, $termeMin);
                $w->orWhereExists(function ($q2) use ($terme, $termeMin) {
                    $q2->select(DB::raw(1))
                        ->from('znieff_especes as e')
                        ->whereColumn('e.cd_ref', 't.cd_ref')
                        ->where('e.confidentielle', false)
                        ->where(function ($w2) use ($terme, $termeMin) {
                            self::likeInsensible($w2, 'e.nom_cite', $terme, $termeMin);
                            self::likeInsensible($w2, 'e.nom_vernaculaire', $terme, $termeMin);
                        });
                });
                $w->orWhereExists(function ($q2) use ($terme, $termeMin) {
                    $q2->select(DB::raw(1))
                        ->from('natura_especes as n')
                        ->whereColumn('n.cd_ref', 't.cd_ref')
                        ->where(function ($w2) use ($terme, $termeMin) {
                            self::likeInsensible($w2, 'n.nom_scientifique', $terme, $termeMin);
                            self::likeInsensible($w2, 'n.nom_vernaculaire', $terme, $termeMin);
                        });
                });
            });

            // « plu » : les taxons dont le nom commence par le terme d'abord.
            self::ordreCommencePar($query, 't.nom_valide', $q);
        }

        $total = (int) (clone $query)->count();
        $derniere = max(1, (int) ceil($total / $parPage));
        $page = min(max(1, $page), $derniere);

        $cdRefs = (clone $query)
            ->orderBy('t.nom_valide')
            ->forPage($page, $parPage)
            ->pluck('t.cd_ref')
            ->map(fn ($cd) => (int) $cd)
            ->all();

        return [
            'total' => $total,
            'page' => $page,
            'derniere' => $derniere,
            'items' => self::taxonsEnrichis($cdRefs),
        ];
    }

    /**
     * Correspondance exacte d'un terme avec une espèce visible → son cd_ref
     * (redirection de la recherche transverse vers /espece/{cd_ref}) :
     * cd_ref numérique d'abord, puis nom valide TAXREF, puis nom
     * vernaculaire/scientifique exact (ZNIEFF puis FSD Natura). Retourne
     * null pour toute espèce sensible (SINP v18) ou confidentielle —
     * jamais de fiche, jamais de redirection vers une espèce non diffusable.
     */
    public static function especeExacte(string $q): ?int
    {
        if (ctype_digit($q)) {
            $cd = (int) $q;

            return self::especeVisible($cd) ? $cd : null;
        }

        $min = mb_strtolower($q);

        // NB : les correspondances nominales sont toujours dans un groupe
        // where() — jamais un orWhere nu sur la requête racine, qui
        // court-circuiterait les whereNotExists de visibilité (précédence
        // AND/OR) et pourrait exposer un taxon sensible.
        $r = self::requeteVisibles()
            ->where(function ($w) use ($q, $min) {
                $w->where('t.nom_valide', $q)->orWhereRaw('LOWER(t.nom_valide) = ?', [$min]);
            })
            ->first(['t.cd_ref']);
        if ($r !== null) {
            return (int) $r->cd_ref;
        }

        $visibles = self::requeteVisibles()->select('t.cd_ref');

        $cd = DB::table('znieff_especes')
            ->where('confidentielle', false)
            ->whereIn('cd_ref', $visibles)
            ->where(function ($w) use ($q, $min) {
                $w->where('nom_vernaculaire', $q)->orWhereRaw('LOWER(nom_vernaculaire) = ?', [$min]);
            })
            ->value('cd_ref');
        if ($cd !== null) {
            return (int) $cd;
        }

        $cd = DB::table('natura_especes')
            ->whereIn('cd_ref', $visibles)
            ->where(function ($w) use ($q, $min) {
                $w->where('nom_vernaculaire', $q)->orWhereRaw('LOWER(nom_vernaculaire) = ?', [$min])
                    ->orWhere('nom_scientifique', $q)->orWhereRaw('LOWER(nom_scientifique) = ?', [$min]);
            })
            ->value('cd_ref');

        return $cd !== null ? (int) $cd : null;
    }

    /**
     * Communes où le taxon est présent (fiche espèce) : communes des ZNIEFF
     * où il est déterminant + communes des sites Natura 2000 qui le citent,
     * dédoublonnées, paginées côté serveur, triées par département puis nom.
     *
     * Filtres absolus posés ici, côté requête : `confidentielle = false`
     * sur znieff_especes ; la sensibilité SINP v18 est déjà exclue en amont
     * par especeVisible() (appelant) — un taxon ayant une fiche publique
     * n'a aucune ligne dans sensibilite_especes, donc aucune commune à
     * masquer départementalement.
     *
     * @return array{total: int, page: int, derniere: int, items: array<int, array{insee: string, slug: string, nom: string, dept: string, reg_nom: ?string}>}
     */
    public static function communesEspecePagine(int $cdRef, int $page, int $parPage): array
    {
        $query = DB::table('communes as c')
            ->where(function ($w) use ($cdRef) {
                $w->whereExists(function ($q) use ($cdRef) {
                    $q->select(DB::raw(1))
                        ->from('znieff_especes as e')
                        ->join('zonage_communes as p', 'p.zonage_id', '=', 'e.zonage_id')
                        ->whereColumn('p.insee', 'c.insee')
                        ->where('e.cd_ref', $cdRef)
                        ->where('e.determinante', true)
                        ->where('e.confidentielle', false);
                })->orWhereExists(function ($q) use ($cdRef) {
                    $q->select(DB::raw(1))
                        ->from('natura_especes as n')
                        ->join('natura_communes as p', 'p.site_code', '=', 'n.site_code')
                        ->whereColumn('p.insee', 'c.insee')
                        ->where('n.cd_ref', $cdRef);
                });
            });

        return self::paginer(
            $query,
            $page,
            $parPage,
            ['c.insee', 'c.slug', 'c.nom', 'c.dept', 'c.reg_nom'],
            fn ($r) => [
                'insee' => (string) $r->insee,
                'slug' => (string) $r->slug,
                'nom' => (string) $r->nom,
                'dept' => (string) $r->dept,
                'reg_nom' => $r->reg_nom !== null ? (string) $r->reg_nom : null,
            ],
            ['c.dept', 'c.nom']
        );
    }

    // ------------------------------------------------------------------
    // Interne
    // ------------------------------------------------------------------

    /**
     * Clé SQL de dédoublonnage d'un taxon cité, identique pour le comptage
     * et la liste : le cd_ref résolu, sinon le nom cité (cd_ref = 0 : taxon
     * non résolu dans TAXREF, ex. Guyane). CHAR(20) et jamais CHAR seul :
     * sous Postgres, CAST(x AS CHAR) tronque à un seul caractère.
     */
    private static function cleTaxon(): string
    {
        return 'CASE WHEN cd_ref = 0 THEN nom_cite ELSE CAST(cd_ref AS CHAR(20)) END';
    }

    /**
     * M11 : expression SQL de normalisation du groupe taxonomique — NULL,
     * vide (espaces compris) et libellé « Autres » fusionnés en « Autres »,
     * les autres valeurs trimmées. Partagée par les onglets (GROUP BY de
     * groupesZonage) et le filtre de liste (especesZonagePagine) pour que
     * le compteur d'un onglet soit identique au résultat du clic.
     */
    private static function groupeNormaliseSql(): string
    {
        return "CASE WHEN TRIM(COALESCE(groupe_taxo, '')) IN ('', 'Autres') THEN 'Autres' ELSE TRIM(groupe_taxo) END";
    }

    /**
     * Condition LIKE insensible à la casse quel que soit le moteur :
     * LIKE brut (collation insensible en production MySQL) + LOWER côté
     * SQL (Postgres local ; SQLite des tests ne baisse que l'ASCII).
     * $colonne est un nom de colonne interne, jamais une saisie utilisateur.
     *
     * M20 : la condition est un GROUPE autonome (A OR B) — deux appels
     * successifs produisent (A OR B) OR (C OR D) et jamais
     * « A OR B AND C OR D », où la précédence AND/OR de SQL raterait un
     * taxon ne matchant que par sa seconde colonne (visible sous
     * PostgreSQL, LIKE sensible à la casse ; masqué sous MySQL/SQLite à
     * collation CI). Rattachement OR si des conditions précèdent déjà
     * sur ce builder (appels chaînés = colonnes alternatives), AND sinon.
     */
    private static function likeInsensible(Builder $query, string $colonne, string $terme, string $termeMin): void
    {
        $boolean = $query->wheres === [] ? 'and' : 'or';
        $query->where(function ($w) use ($colonne, $terme, $termeMin) {
            $w->where($colonne, 'like', $terme)
                ->orWhereRaw('LOWER('.$colonne.') like ?', [$termeMin]);
        }, null, null, $boolean);
    }

    /**
     * Tri « commence par le terme d'abord » sur une colonne : à poser
     * AVANT l'ORDER BY nominal — les noms commençant par le terme passent
     * devant ceux qui le contiennent seulement au milieu. Mêmes
     * conventions que likeInsensible (LIKE brut + LOWER côté SQL).
     * $colonne est un nom de colonne interne, jamais une saisie utilisateur.
     */
    private static function ordreCommencePar(Builder $query, string $colonne, string $q): void
    {
        $prefixe = preg_replace('/[^a-z0-9]+/u', '%', mb_strtolower($q)).'%';
        $query->orderByRaw(
            'CASE WHEN '.$colonne.' LIKE ? OR LOWER('.$colonne.') LIKE ? THEN 0 ELSE 1 END',
            [$q.'%', $prefixe]
        );
    }

    /**
     * Taxons visibles pour une liste de cd_ref, enrichis (nom vernaculaire,
     * groupe, compteurs ZNIEFF déterminantes / sites Natura 2000), triés
     * par nom valide. Noms vernaculaires : ZNIEFF d'abord (hors
     * confidentielles), puis FSD Natura.
     *
     * @param  array<int, int>  $cdRefs
     * @return array<int, array{cd_ref: int, nom: string, vern: ?string, groupe: ?string, nbZonages: int, nbSites: int}>
     */
    private static function taxonsEnrichis(array $cdRefs): array
    {
        if ($cdRefs === []) {
            return [];
        }

        // DISTINCT + ORDER BY : ne trier que sur des colonnes sélectionnées
        // (Postgres l'exige, contrairement à SQLite).
        $verns = DB::table('znieff_especes')
            ->whereIn('cd_ref', $cdRefs)
            ->where('confidentielle', false)
            ->whereNotNull('nom_vernaculaire')
            ->where('nom_vernaculaire', '!=', '')
            ->distinct()
            ->orderBy('cd_ref')
            ->orderBy('nom_vernaculaire')
            ->pluck('nom_vernaculaire', 'cd_ref');
        $vernsNatura = DB::table('natura_especes')
            ->whereIn('cd_ref', $cdRefs)
            ->whereNotNull('nom_vernaculaire')
            ->where('nom_vernaculaire', '!=', '')
            ->distinct()
            ->orderBy('cd_ref')
            ->orderBy('nom_vernaculaire')
            ->pluck('nom_vernaculaire', 'cd_ref');
        $nbZonages = DB::table('znieff_especes')
            ->whereIn('cd_ref', $cdRefs)
            ->where('determinante', true)
            ->where('confidentielle', false)
            ->groupBy('cd_ref')
            ->select('cd_ref', DB::raw('count(distinct zonage_id) as n'))
            ->pluck('n', 'cd_ref');
        $nbSites = DB::table('natura_especes')
            ->whereIn('cd_ref', $cdRefs)
            ->groupBy('cd_ref')
            ->select('cd_ref', DB::raw('count(distinct site_code) as n'))
            ->pluck('n', 'cd_ref');

        $items = self::requeteVisibles()
            ->whereIn('t.cd_ref', $cdRefs)
            ->get(['t.cd_ref', 't.nom_valide', 't.groupe1_inpn', 't.groupe2_inpn'])
            ->map(function ($r) use ($verns, $vernsNatura, $nbZonages, $nbSites) {
                $vern = $verns[$r->cd_ref] ?? $vernsNatura[$r->cd_ref] ?? null;
                $groupe = $r->groupe2_inpn !== null && $r->groupe2_inpn !== ''
                    ? (string) $r->groupe2_inpn
                    : ($r->groupe1_inpn !== null && $r->groupe1_inpn !== '' ? (string) $r->groupe1_inpn : null);

                return [
                    'cd_ref' => (int) $r->cd_ref,
                    'nom' => self::textePur((string) $r->nom_valide),
                    'vern' => $vern !== null ? (string) $vern : null,
                    'groupe' => $groupe,
                    'nbZonages' => (int) ($nbZonages[$r->cd_ref] ?? 0),
                    'nbSites' => (int) ($nbSites[$r->cd_ref] ?? 0),
                ];
            })
            ->all();

        // On conserve l'ordre des cd_ref reçus (tri « commence par le
        // terme d'abord » posé par l'appelant), et non un re-tri alphabétique.
        $ordre = array_flip($cdRefs);
        usort($items, fn (array $a, array $b) => ($ordre[$a['cd_ref']] ?? PHP_INT_MAX) <=> ($ordre[$b['cd_ref']] ?? PHP_INT_MAX));

        return $items;
    }

    /**
     * Requête de base sur les espèces ZNIEFF visibles : les filtres absolus
     * sont posés ici, une seule fois, et repris par toutes les méthodes
     * publiques (listes et compteurs) :
     *  - `confidentielle = false` (flag REF_ESPECE) ;
     *  - aucune ligne du référentiel de sensibilité SINP v18 pour ce taxon
     *    dans les départements concernés ($depts : cd_dept de la zone, ou
     *    pré-liste nationale cd_dept null). $depts = null → conservateur,
     *    toute sensibilité enregistrée masque l'espèce.
     *
     * @param  array<int, string>|null  $depts  départements de la zone affichée
     */
    private static function znieffVisibles(?array $depts = null): Builder
    {
        return DB::table('znieff_especes')
            ->where('confidentielle', false)
            ->whereNotExists(function ($q) use ($depts) {
                $q->select(DB::raw(1))
                    ->from('sensibilite_especes as s')
                    ->whereColumn('s.cd_ref', 'znieff_especes.cd_ref');
                if ($depts !== null) {
                    $q->where(function ($w) use ($depts) {
                        $w->whereNull('s.cd_dept') // pré-liste nationale
                            ->orWhereIn('s.cd_dept', $depts);
                    });
                }
                // $depts === null (zone sans commune connue) : aucune
                // restriction de département → CONSERVATEUR, toute
                // sensibilité enregistrée masque le taxon.
            });
    }

    /**
     * Requête de base sur les espèces Natura 2000 visibles : mêmes filtres
     * absolus que znieffVisibles, posés côté requête (listes ET compteurs) :
     *  - aucune ligne du référentiel de sensibilité SINP v18 pour ce taxon
     *    (pré-liste nationale cd_dept null + cd_dept des départements du
     *    site ; site sans commune connue → conservateur, toute sensibilité
     *    masque) ;
     *  - taxon jamais flaggué `confidentielle` dans znieff_especes, même
     *    sur une autre zone (le nom ne sort jamais — même règle que
     *    requeteVisibles et les espèces caractéristiques des habitats).
     * Les lignes au cd_ref null (taxon non résolu TAXREF) ne peuvent pas
     * être rapprochées du référentiel de sensibilité : elles passent.
     *
     * @param  array<int, string>|null  $depts  départements du site affiché
     */
    private static function naturaVisibles(?array $depts = null): Builder
    {
        return DB::table('natura_especes')
            ->whereNotExists(function ($q) use ($depts) {
                $q->select(DB::raw(1))
                    ->from('sensibilite_especes as s')
                    ->whereColumn('s.cd_ref', 'natura_especes.cd_ref');
                if ($depts !== null) {
                    $q->where(function ($w) use ($depts) {
                        $w->whereNull('s.cd_dept') // pré-liste nationale
                            ->orWhereIn('s.cd_dept', $depts);
                    });
                }
                // $depts === null : conservateur, toute sensibilité masque.
            })
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('znieff_especes as e')
                    ->whereColumn('e.cd_ref', 'natura_especes.cd_ref')
                    ->where('e.confidentielle', true);
            });
    }

    /**
     * La ZNIEFF contient-elle au moins un taxon qu'on ne doit JAMAIS diffuser
     * en intégralité (fiche PDF comprise) ? Filtre posé CÔTÉ REQUÊTE, plus
     * strict que znieffVisibles : sont comptés les taxons `confidentielle`
     * (flag REF_ESPECE) OU présents dans le référentiel de sensibilité SINP
     * v18 (pré-liste nationale cd_dept null + cd_dept des départements de la
     * zone). Sert à la route /znieff/{id}/fiche.pdf : une zone « sensible »
     * ne reçoit jamais sa fiche PDF (les fiches INPN peuvent contenir des
     * localisations précises d'espèces sensibles) — la mention affichée
     * renvoie au SINP (DREAL), seul habilité à délivrer ces données.
     */
    public static function zoneSensible(string $zonageId): bool
    {
        $depts = self::deptsZonage($zonageId);

        return DB::table('znieff_especes as e')
            ->where('e.zonage_id', $zonageId)
            ->where(function ($w) use ($depts) {
                $w->where('e.confidentielle', true)
                    ->orWhereExists(function ($q) use ($depts) {
                        $q->select(DB::raw(1))
                            ->from('sensibilite_especes as s')
                            ->whereColumn('s.cd_ref', 'e.cd_ref');
                        if ($depts !== null) {
                            $q->where(function ($w2) use ($depts) {
                                $w2->whereNull('s.cd_dept') // pré-liste nationale
                                    ->orWhereIn('s.cd_dept', $depts);
                            });
                        }
                        // $depts === null (zone sans commune connue) :
                        // conservateur, toute sensibilité bloque le PDF.
                    });
            })
            ->exists();
    }

    /**
     * Départements des communes traversées par une ZNIEFF (pivot précalculé
     * zonage_communes → communes) : la sensibilité d'un taxon s'apprécie au
     * département de la zone affichée. Zone sans commune connue : null
     * (filtre conservateur, toute sensibilité s'applique).
     *
     * @return array<int, string>|null
     */
    private static function deptsZonage(string $zonageId): ?array
    {
        $depts = DB::table('zonage_communes as p')
            ->join('communes as c', 'c.insee', '=', 'p.insee')
            ->where('p.zonage_id', $zonageId)
            ->distinct()
            ->pluck('c.dept')
            ->all();

        return $depts === [] ? null : $depts;
    }

    /**
     * Départements des communes traversées par un site Natura 2000 (pivot
     * natura_communes → communes) : même logique que deptsZonage, pour
     * apprécier la sensibilité d'un taxon au département du site affiché.
     * Site sans commune connue : null (filtre conservateur).
     *
     * @return array<int, string>|null
     */
    private static function deptsSiteNatura(string $siteCode): ?array
    {
        $depts = DB::table('natura_communes as p')
            ->join('communes as c', 'c.insee', '=', 'p.insee')
            ->where('p.site_code', $siteCode)
            ->distinct()
            ->pluck('c.dept')
            ->all();

        return $depts === [] ? null : $depts;
    }

    /**
     * DOCOB disponibles pour une liste de sites Natura 2000 (fiche AP :
     * section « sites recoupant l'aire »). Pour chaque code : true si une
     * ligne natura_docob existe ET le fichier est présent sur le disque.
     *
     * DÉCISION ÉDITORIALE (déc. 2026) : les DOCOB sont des documents
     * administratifs publics, déjà diffusés par l'INPN — ils sont servis
     * dès que le fichier existe localement, SANS volet sensibilité (même
     * posture que l'Observatoire des ABC) ; retrait au cas par cas sur
     * demande. Seules les données de présence d'espèces sensibles restent
     * filtrées (règle SINP, voir znieffVisibles/requeteVisibles).
     *
     * @param  array<int, string>  $codes
     * @return array<string, bool>
     */
    public static function docobSitesNatura(array $codes): array
    {
        $codes = array_values(array_unique(array_map(fn ($c) => strtoupper((string) $c), $codes)));
        if ($codes === []) {
            return [];
        }

        $stockage = rtrim((string) config('portail.stockage_docob'), '/');
        $present = [];
        foreach (DB::table('natura_docob')->whereIn('site_code', $codes)->pluck('site_code') as $code) {
            $code = strtoupper((string) $code);
            if (is_file($stockage.'/'.$code.'.pdf')) {
                $present[$code] = true;
            }
        }

        return $present + array_fill_keys($codes, false);
    }

    /**
     * Pagination serveur générique (total sur la requête entière, page bornée).
     *
     * @param  array<int, string>  $colonnes
     * @param  array<int, string>  $tri
     */
    private static function paginer(Builder $query, int $page, int $parPage, array $colonnes, callable $mapper, array $tri): array
    {
        $total = (int) (clone $query)->count();
        $derniere = max(1, (int) ceil($total / $parPage));
        $page = min(max(1, $page), $derniere);

        $items = (clone $query)
            ->orderBy($tri[0])
            ->when(isset($tri[1]), fn (Builder $q) => $q->orderBy($tri[1]))
            ->forPage($page, $parPage)
            ->get($colonnes)
            ->map(fn ($r) => $mapper($r))
            ->all();

        return [
            'total' => $total,
            'page' => $page,
            'derniere' => $derniere,
            'items' => $items,
        ];
    }

    /**
     * Nom cité INPN en texte pur : le référentiel contient de l'italique
     * HTML (<i>Otus scops</i>) — en liste on affiche du texte pur.
     */
    private static function textePur(string $nom): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', strip_tags($nom)));
    }

    private static function groupe(?string $groupe): string
    {
        $g = trim((string) $groupe);

        return $g === '' ? 'Autres' : $g;
    }
}
