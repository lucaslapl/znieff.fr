<script setup>
import { Link } from '@inertiajs/vue3';
import Layout from '../Components/Layout.vue';
import SearchBar from '../Components/SearchBar.vue';

/**
 * Accueil (itération d) : hero + searchbar (recherche transverse)
 * et compteurs factuels du référentiel courant.
 */
const props = defineProps({
    pageTitre: { type: String, required: true },
    stats: { type: Object, required: true },
});

const nombre = (n) => n.toLocaleString('fr-FR');
</script>

<template>
    <Layout :titre="null">
        <section class="hero">
            <h1>Toutes les ZNIEFF de votre commune, sur une seule fiche.</h1>
            <p>
                Le portail réorganise l'inventaire ZNIEFF et les sites Natura 2000
                <strong>par commune</strong>, pas seulement par zone : cherchez votre commune
                et retrouvez son patrimoine naturel, les périmètres qui la concernent et
                les documents de référence.
            </p>
            <SearchBar action="/recherche" placeholder="Nom d'une commune, d'un département, n° de ZNIEFF ou nom d'espèce…" />
            <p style="margin-top:1.3rem">
                <Link :href="route('carte.index')" class="btn-cta">Voir la carte du patrimoine naturel par département →</Link>
            </p>
            <p class="hint">
                Exemples : « Louviers », « Eure », « 8526 », « Pluvier doré » — la liste des suggestions apparaît dès 3 lettres.
                <Link :href="route('communes.index')" style="color:#ecd9a8">Parcourir par commune →</Link>
            </p>
        </section>

        <div class="stat-grid">
            <div class="stat"><div class="num">{{ nombre(stats.communes) }}</div><div class="lab">communes couvertes par le référentiel courant</div></div>
            <div class="stat"><div class="num">{{ nombre(stats.znieff) }}</div><div class="lab">zonages ZNIEFF (types I et II)</div></div>
            <div class="stat"><div class="num">{{ nombre(stats.natura) }}</div><div class="lab">sites Natura 2000</div></div>
            <div class="stat"><div class="num">{{ nombre(stats.aires) }}</div><div class="lab">aires protégées</div></div>
        </div>

        <p class="attribution">
            Données : INPN · MNHN (conditions de réutilisation affichées sur chaque fiche). Référentiels : IGN, INSEE, geo.api.gouv.fr.
        </p>
    </Layout>
</template>
