<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { COMMUNE_STYLE, FAMSTYLE, deptSurcouches } from '../map/constants';

/**
 * Carte interactive complète (page /carte et cadrages /carte/znieff/{id},
 * /carte/commune/{slug}) — itération c, rechargement à la demande.
 *
 * - la carte est TOUJOURS visible : sans territoire choisi (depts vide),
 *   elle affiche la France métropolitaine centrée, sans surcouche ;
 * - surcouches GeoJSON PRÉCALCULÉES des départements demandés (générées
 *   à l'import, jamais de calcul en ligne) : contours communaux, ZNIEFF
 *   I et II, Natura 2000, aires protégées — une seule couche Leaflet par
 *   famille, agrégeant tous les départements chargés ;
 * - fonds au choix : OpenStreetMap ou Plan IGN v2 (WMTS libres, sans clé) ;
 * - popups vers les fiches du portail (HTML brut : navigation complète) ;
 *   les contours communaux ne sont PAS cliquables (trait trop fin pour un
 *   clic précis) — seul le cadrage /carte/commune/{slug} ouvre leur popup,
 *   programmatiquement ;
 * - cadrage par identifiant de zone ou slug de commune : fitBounds
 *   (marge 0.35) + popup ouvert (maquette) ;
 * - RECHARGEMENT À LA DEMANDE : un watch sur les props `depts`/`focus`
 *   recharge uniquement les surcouches (fetch des GeoJSON statiques) —
 *   le sélecteur de territoire de la page /carte met à jour ces props
 *   SANS navigation : on reste sur la même page, seule la carte charge
 *   les données. Un compteur de chargement évite les courses entre deux
 *   sélections rapides (seul le dernier chargement s'applique).
 *
 * constants.js est un module pur (importable en SSR) ; Leaflet, lui,
 * n'est importé QUE côté client (fenêtre / navigateur). L'état Leaflet
 * ci-dessous n'est jamais touché pendant le SSR (onMounted et watch ne
 * s'y exécutent pas).
 */
const props = defineProps({
    depts: { type: Array, default: () => [] }, // codes départements à afficher
    focus: { type: Object, default: null }, // { famille: 'z1'|'z2'|'commune', cle: string }
    hauteur: { type: Number, default: 540 },
});

const el = ref(null);
const chargement = ref(true);
const couches = ref([]); // [{ nom, famille }]

// État Leaflet persistant, portée du composant.
let map = null;
let layerControl = null;
let groupes = new Map(); // famille → { label, groupe: L.layerGroup }
let indexZones = new Map(); // id zone → couche Leaflet
let indexCommunes = new Map(); // slug → couche Leaflet
let compteurChargement = 0; // anti-course : seul le dernier chargement s'applique

onMounted(async () => {
    const L = (await import('leaflet')).default;
    await import('leaflet/dist/leaflet.css');
    const { basemaps } = await import('../map/constants');

    map = L.map(el.value, { scrollWheelZoom: true });
    const couchesFond = {};
    for (const [nom, fond] of Object.entries(basemaps())) {
        couchesFond[nom] = L.tileLayer(fond.url, fond.options);
    }
    couchesFond[Object.keys(couchesFond)[0]].addTo(map); // OpenStreetMap par défaut
    // Échelle graphique métrique, en bas à gauche de la carte.
    L.control.scale({ imperial: false, position: 'bottomleft' }).addTo(map);
    layerControl = L.control.layers(couchesFond, null, { collapsed: false }).addTo(map);

    await chargerSurcouches().catch(() => { chargement.value = false; });
});

onBeforeUnmount(() => {
    if (map !== null) {
        map.remove();
        map = null;
    }
});

/**
 * La sélection d'un territoire depuis le sélecteur de la page change les
 * props SANS navigation : seule la carte recharge ses données.
 */
watch([() => props.depts, () => props.focus], () => {
    if (map !== null) {
        chargerSurcouches().catch(() => { chargement.value = false; });
    }
});

/**
 * (Re)charge les surcouches des départements demandés : retire les
 * couches précédentes (fonds conservés), fetch les GeoJSON statiques,
 * reconstruit les couches par famille et recadre la carte. Les points
 * de contrôle du compteur après chaque await garantissent qu'un
 * chargement supersédé n'applique rien (sections critiques synchrones).
 */
async function chargerSurcouches() {
    if (map === null) {
        return;
    }
    const monChargement = ++compteurChargement;
    // Imports dynamiques mis en cache par le chargeur de modules :
    // résolus instantanément aux appels suivants.
    const L = (await import('leaflet')).default;
    const { styleOf, zonePopup, communePopup, pointStyle } = await import('../map/constants');
    if (monChargement !== compteurChargement) {
        return; // un chargement plus récent a pris le relais
    }

    chargement.value = true;

    // Retirer les surcouches précédentes (les fonds restent en place).
    for (const { groupe } of groupes.values()) {
        layerControl.removeLayer(groupe);
        map.removeLayer(groupe);
    }
    groupes = new Map();
    indexZones = new Map();
    indexCommunes = new Map();
    couches.value = [];

    let bornesTerritoire = null;

    for (const dept of props.depts) {
        for (const s of deptSurcouches(dept)) {
            let donnees;
            try {
                const reponse = await fetch(s.url, { headers: { Accept: 'application/geo+json,application/json' } });
                if (!reponse.ok) continue;
                donnees = await reponse.json();
            } catch {
                continue; // surcouche absente : la carte reste utilisable
            }
            if (monChargement !== compteurChargement) {
                return; // la sélection a changé entre-temps : on abandonne
            }
            // Section synchrone (aucun await) : création de couche atomique
            // vis-à-vis du compteur de chargement.

            const estCommune = s.famille === 'commune';
            const layer = L.geoJSON(donnees, {
                // Contours communaux NON cliquables : le trait est trop fin
                // pour être cliqué précisément (retour utilisateur). Le popup
                // communal n'est lié que pour le cadrage /carte/commune/{slug},
                // ouvert programmatiquement (openPopup) — jamais au clic.
                interactive: !estCommune,
                style: feature => (estCommune ? COMMUNE_STYLE : styleOf(feature.properties?.famille ?? s.famille)),
                pointToLayer: (feature, latlng) => L.circleMarker(latlng, pointStyle(feature.properties?.famille ?? s.famille)),
                onEachFeature: (feature, flayer) => {
                    const p = feature.properties ?? {};
                    if (estCommune) {
                        if (props.focus?.famille === 'commune' && String(p.slug) === String(props.focus.cle)) {
                            flayer.bindPopup(communePopup({ nom: p.nom, slug: p.slug }));
                        }
                        if (p.slug) indexCommunes.set(String(p.slug), flayer);
                    } else {
                        flayer.bindPopup(zonePopup({ famille: p.famille ?? s.famille, id: p.id, nom: p.nom }));
                        if (p.id) indexZones.set(String(p.id), flayer);
                    }
                },
            });

            if (!groupes.has(s.famille)) {
                groupes.set(s.famille, { label: s.label, groupe: L.layerGroup() });
            }
            groupes.get(s.famille).groupe.addLayer(layer);

            const bornes = layer.getBounds();
            if (bornes.isValid()) {
                bornesTerritoire = bornesTerritoire === null ? bornes : bornesTerritoire.extend(bornes);
            }
        }
    }
    if (monChargement !== compteurChargement) {
        return;
    }

    for (const [famille, { label, groupe }] of groupes) {
        couches.value.push({ nom: label, famille });
        layerControl.addOverlay(groupe, label);
        groupe.addTo(map);
    }

    // ---- Cadrage : focus demandé (zone ou commune), sinon territoire.
    let coucheFocus = null;
    if (props.focus) {
        coucheFocus = props.focus.famille === 'commune'
            ? indexCommunes.get(String(props.focus.cle)) ?? null
            : indexZones.get(String(props.focus.cle)) ?? null;
    }
    if (coucheFocus !== null) {
        map.fitBounds(coucheFocus.getBounds().pad(0.35));
        coucheFocus.openPopup();
    } else if (bornesTerritoire !== null && bornesTerritoire.isValid()) {
        map.fitBounds(bornesTerritoire);
    } else {
        // Aucun territoire choisi (ou aucune surcouche) : vue France.
        map.setView([46.6, 2.4], 5);
    }

    chargement.value = false;
}

/** Légende (charte herbier) : une pastille par surcouche chargée. */
const legende = computed(() => couches.value.map(c => ({
    nom: c.nom,
    famille: c.famille,
    style: c.famille === 'commune'
        ? null
        : { background: FAMSTYLE[c.famille][0], border: `1px solid ${FAMSTYLE[c.famille][1]}` },
})));
</script>

<template>
    <div>
        <div class="carte-conteneur">
            <div ref="el" id="carte-leaflet" :style="{ height: hauteur + 'px' }" />
            <div v-if="chargement && depts.length" class="carte-chargement" role="status">
                <span class="spinner" aria-hidden="true" />
                <span>Chargement des données…</span>
            </div>
        </div>
        <div class="carte-legende">
            <span v-for="l in legende" :key="l.famille" class="item">
                <span class="pastille" :style="l.style" />{{ l.nom }}
            </span>
            <span class="item">
                Périmètres : INPN (MNHN) · contours communaux : AdminExpress (IGN) · fonds : OpenStreetMap / Plan IGN v2
            </span>
        </div>
    </div>
</template>
