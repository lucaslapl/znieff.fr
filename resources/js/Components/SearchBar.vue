<script setup>
import { router } from '@inertiajs/vue3';
import { useSuggestions } from '../suggestions.js';

/**
 * Searchbar du portail avec autocomplétion (liste déroulante dynamique) :
 * la logique (debounce, requête annulable, clavier) vit dans le
 * composable partagé ../suggestions.js — reprise telle quelle par les
 * barres des pages de liste (ListeFiltres). Sans JS (ou SSR), le
 * formulaire GET natif vers `action` fonctionne tel quel : la searchbar
 * reste utilisable, seule la liste dynamique est absente.
 */
const props = defineProps({
    action: { type: String, default: '/recherche' },
    placeholder: { type: String, default: "Nom d'une commune, d'un département, n° de ZNIEFF ou nom d'espèce…" },
    value: { type: String, default: '' },
    label: { type: String, default: 'Recherche' },
});

const { q, ouvert, chargement, suggestions, vide, actif, typeLabel, ferme, choisir, auClavier } =
    useSuggestions(props.value);

const tousLesResultats = () => {
    ferme();
    // &tous=1 : jamais de redirection vers la fiche d'une correspondance
    // exacte — on veut bien la page de TOUS les résultats.
    router.visit(`${props.action}?q=${encodeURIComponent(q.value.trim())}&tous=1`);
};
</script>

<template>
    <form class="searchbar searchbar-wrap" method="get" :action="action" @submit="ferme">
        <div class="champ">
            <input
                type="search"
                name="q"
                v-model="q"
                @keydown="(e) => auClavier(e, tousLesResultats)"
                @blur="ferme"
                :placeholder="placeholder"
                :aria-label="label"
                role="combobox"
                aria-autocomplete="list"
                aria-controls="liste-suggestions"
                :aria-expanded="ouvert"
                :aria-busy="chargement"
                autocomplete="off"
            />
            <span v-if="chargement" class="spinner spinner-gauche" role="status" aria-label="Chargement des suggestions"></span>
            <ul v-if="ouvert" id="liste-suggestions" class="suggestions" role="listbox" :aria-label="`Suggestions pour « ${q.trim()} »`">
                <li v-if="vide" class="s-vide">Aucun résultat pour « {{ q.trim() }} »</li>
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
                        Tous les résultats pour « {{ q.trim() }} » →
                    </li>
                </template>
            </ul>
        </div>
        <button class="btn" type="submit">Rechercher</button>
    </form>
</template>
