import { router } from '@inertiajs/vue3';
import { onBeforeUnmount, ref, watch } from 'vue';

/**
 * Autocomplétion partagée des barres de recherche (accueil + listes) :
 * dès 3 lettres tapées, interroge /recherche/suggestions (debounce
 * 250 ms, requête annulable, cache 5 min côté serveur) et expose les
 * suggestions pour la liste déroulante. Navigation clavier
 * (↑/↓/Entrée/Échap) : Entrée sur le pied « Tous les résultats » appelle
 * le callback `onTous` fourni par le composant appelant.
 *
 * Les espèces suggérées sont déjà filtrées côté serveur (jamais de
 * confidentielle) ; une espèce sensible SINP n'est suggérée que par son
 * nom, en lien externe vers la fiche INPN (item « externe », ouvert dans
 * un nouvel onglet — jamais de donnée de présence).
 *
 * `types` (tableau optionnel, ex. ['espece', 'espece_sensible']) restreint
 * la prévisualisation aux sections demandées via ?types=… : chaque barre
 * des pages de liste ne suggère que son propre type de résultats.
 */

export const TYPE_LABEL = {
    dept: 'Département',
    commune: 'Commune',
    espece: 'Espèce',
    espece_sensible: 'Espèce sensible',
    znieff: 'ZNIEFF',
    natura: 'Natura 2000',
    ap: 'Aire protégée',
};

export function useSuggestions(valeurInitiale = '', types = null) {
    const q = ref(valeurInitiale);
    const ouvert = ref(false);
    const chargement = ref(false);
    const suggestions = ref([]); // [{ type, label, sous, url, externe? }]
    const actif = ref(-1);

    let minuteur = null;
    let requete = null; // AbortController

    watch(q, (valeur) => {
        if (minuteur) clearTimeout(minuteur);
        if (requete) requete.abort();
        if (import.meta.env.SSR) return;

        const terme = valeur.trim();
        if (terme.length < 3) {
            suggestions.value = [];
            ouvert.value = false;
            actif.value = -1;
            return;
        }

        minuteur = setTimeout(async () => {
            requete = new AbortController();
            chargement.value = true;
            try {
                const params = new URLSearchParams({ q: terme });
                if (Array.isArray(types) && types.length > 0) params.set('types', types.join(','));
                const reponse = await fetch(`/recherche/suggestions?${params.toString()}`, {
                    signal: requete.signal,
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                });
                if (!reponse.ok) throw new Error(`HTTP ${reponse.status}`);
                const data = await reponse.json();
                // on ne rouvre que si le terme tapé est toujours le même
                if (terme !== q.value.trim()) return;
                suggestions.value = Array.isArray(data.sections) ? data.sections : [];
                ouvert.value = suggestions.value.length > 0;
                actif.value = ouvert.value ? 0 : -1;
            } catch (e) {
                if (e.name !== 'AbortError') {
                    suggestions.value = [];
                    ouvert.value = false;
                }
            } finally {
                chargement.value = false;
            }
        }, 250);
    });

    const ferme = () => {
        ouvert.value = false;
        actif.value = -1;
    };

    const choisir = (item) => {
        if (!item || !item.url) return;
        ferme();
        // item « externe » (ex. espèce sensible → fiche INPN) : nouvel
        // onglet, jamais de navigation interne (pas de fiche /espece).
        if (item.externe) {
            window.open(item.url, '_blank', 'noopener');
        } else {
            router.visit(item.url);
        }
    };

    // Nombre d'items navigables : les suggestions + le pied « Tous les résultats ».
    const totalItems = () => suggestions.value.length + 1;

    const auClavier = (e, onTous) => {
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            if (!ouvert.value || totalItems() === 0) return;
            e.preventDefault();
            const n = totalItems();
            actif.value = e.key === 'ArrowDown' ? (actif.value + 1) % n : (actif.value - 1 + n) % n;
        } else if (e.key === 'Enter') {
            if (ouvert.value && actif.value >= 0 && actif.value < totalItems()) {
                e.preventDefault();
                if (actif.value === suggestions.value.length) {
                    onTous(); // pied de liste « Tous les résultats »
                } else {
                    choisir(suggestions.value[actif.value]);
                }
            }
            // sinon : submit natif du formulaire (GET action?q=…)
        } else if (e.key === 'Escape') {
            ferme();
        }
    };

    onBeforeUnmount(() => {
        if (minuteur) clearTimeout(minuteur);
        if (requete) requete.abort();
    });

    return {
        q,
        ouvert,
        chargement,
        suggestions,
        actif,
        typeLabel: TYPE_LABEL,
        ferme,
        choisir,
        totalItems,
        auClavier,
    };
}
