<script setup>
import { router } from '@inertiajs/vue3';
import { useSuggestions } from '../suggestions.js';

/**
 * Filtrage d'une liste (itération d) : formulaire GET natif, la
 * sobriété du prototype — pas d'état JS, l'URL porte le filtre
 * (partageable, crawlable, sans calcul côté client).
 *
 * Champs : recherche libre (q), département (référentiel COG du
 * portail), type optionnel (ZNIEFF I/II, SIC/ZPS, désignation d'aire
 * protégée).
 *
 * Le champ q a la même autocomplétion que la searchbar de l'accueil
 * (composable partagé ../suggestions.js) : spinner de chargement et
 * prévisualisation des suggestions dès 3 lettres. La prévisualisation
 * est restreinte au type de la liste affichée (la barre /especes ne
 * suggère que des espèces, /communes que des communes…). Clic sur une
 * suggestion → fiche ; « Tous les résultats » → /recherche?q=…&tous=1 ;
 * le submit du formulaire filtre la liste.
 */
const props = defineProps({
    action: { type: String, required: true }, // /communes, /znieff, /natura, /ap, /especes…
    q: { type: String, default: '' },
    dept: { type: String, default: null },
    type: { type: String, default: null },
    placeholder: { type: String, required: true },
    departements: { type: Object, default: null }, // { code: nom } — select masqué si absent
    types: { type: Object, default: null }, // { code: libellé } — masqué si absent
    bouton: { type: String, default: 'Filtrer' },
});

// Prévisualisation restreinte au type de la liste affichée : chaque barre
// ne suggère que ses propres résultats (les autres actions — géologie,
// habitats, organismes — gardent la prévisualisation transverse).
const SUGGESTIONS_PAR_ACTION = {
    '/communes': ['commune'],
    '/znieff': ['znieff'],
    '/natura': ['natura'],
    '/ap': ['ap'],
    '/especes': ['espece', 'espece_sensible'],
};

const { q: terme, ouvert, chargement, suggestions, vide, actif, typeLabel, ferme, choisir, auClavier } =
    useSuggestions(props.q, SUGGESTIONS_PAR_ACTION[props.action] ?? null);

const depts = props.departements
    ? Object.entries(props.departements)
        .map(([code, nom]) => ({ code, nom }))
        .sort((a, b) => a.code.localeCompare(b.code))
    : [];

const optionsType = props.types ? Object.entries(props.types).map(([code, nom]) => ({ code, nom })) : [];

// Pied de la liste déroulante : identique à la searchbar de l'accueil.
const tousLesResultats = () => {
    ferme();
    router.visit(`/recherche?q=${encodeURIComponent(terme.value.trim())}&tous=1`);
};
</script>

<template>
    <form method="get" :action="action" class="searchbar searchbar-wrap" style="margin-top:1.1rem" @submit="ferme">
        <div class="champ">
            <input
                type="search"
                name="q"
                v-model="terme"
                @keydown="(e) => auClavier(e, tousLesResultats)"
                @blur="ferme"
                :placeholder="placeholder"
                aria-label="Rechercher"
                role="combobox"
                aria-autocomplete="list"
                aria-controls="liste-suggestions"
                :aria-expanded="ouvert"
                :aria-busy="chargement"
                autocomplete="off"
            />
            <span v-if="chargement" class="spinner spinner-gauche" role="status" aria-label="Chargement des suggestions"></span>
            <ul v-if="ouvert" id="liste-suggestions" class="suggestions" role="listbox" :aria-label="`Suggestions pour « ${terme.trim()} »`">
                <li v-if="vide" class="s-vide">Aucun résultat pour « {{ terme.trim() }} »</li>
                <template v-if="suggestions.length">
                    <li
                        v-for="(s, i) in suggestions"
                        :key="s.type + '|' + s.url"
                        role="option"
                        :aria-selected="i === actif"
                        :class="{ actif: i === actif }"
                        @mousedown.prevent="choisir(s)"
                        @mousemove="actif = i"
                    >
                        <span class="s-type">{{ typeLabel[s.type] ?? s.type }}</span>
                        <span class="s-label">
                            <em v-if="s.type === 'espece' || s.type === 'espece_sensible'">{{ s.label }}</em>
                            <template v-else>{{ s.label }}</template>
                            <small v-if="s.sous"> · {{ s.sous }}</small>
                        </span>
                    </li>
                    <li
                        class="s-tout"
                        role="option"
                        :aria-selected="actif === suggestions.length"
                        :class="{ actif: actif === suggestions.length }"
                        @mousedown.prevent="tousLesResultats"
                        @mousemove="actif = suggestions.length"
                    >
                        Tous les résultats pour « {{ terme.trim() }} » →
                    </li>
                </template>
            </ul>
        </div>
        <select v-if="depts.length" name="dept" :value="dept ?? ''" aria-label="Département">
            <option value="">— Tous les départements —</option>
            <option v-for="d in depts" :key="d.code" :value="d.code">{{ d.code }} — {{ d.nom }}</option>
        </select>
        <select v-if="optionsType.length" name="type" :value="type ?? ''" aria-label="Type">
            <option value="">— Tous les types —</option>
            <option v-for="t in optionsType" :key="t.code" :value="t.code">{{ t.code }} — {{ t.nom }}</option>
        </select>
        <button class="btn" type="submit">{{ bouton }}</button>
    </form>
</template>
