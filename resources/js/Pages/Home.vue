<script setup>
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import Layout from '../Components/Layout.vue';
import SearchBar from '../Components/SearchBar.vue';

/**
 * Accueil (itération d) : hero + searchbar (recherche transverse)
 * et compteurs factuels du référentiel courant. Le <head> (title,
 * description, canonical, OG) est centralisé dans le Layout à partir
 * de la prop meta ; ici seul le JSON-LD WebSite + SearchAction est posé
 * (dans le body de la page, voir le commentaire du <script>).
 */
const props = defineProps({
    meta: { type: Object, required: true },
    stats: { type: Object, required: true },
});

const nombre = (n) => n.toLocaleString('fr-FR');

// URL de base depuis la prop ziggy partagée (pas de route() global dans un
// <script setup> : ZiggyVue ne l'injecte que dans les templates — crash SSR).
const page = usePage();
const urlBase = String(page.props.ziggy?.url ?? '/').replace(/\/$/, '');

// Confirmation d'envoi d'un avis (redirect()->route('home') avec flash
// depuis AvisController) et éventuelle erreur d'envoi — consommées ici.
const confirmationAvis = computed(() => page.props.flash?.avis ?? null);
const erreurEnvoi = computed(() => page.props.flash?.erreur ?? null);

const jsonLd = JSON.stringify({
    '@context': 'https://schema.org',
    '@type': 'WebSite',
    name: 'Portail ZNIEFF',
    url: `${urlBase}/`,
    description: props.meta.description,
    inLanguage: 'fr',
    potentialAction: {
        '@type': 'SearchAction',
        target: {
            '@type': 'EntryPoint',
            urlTemplate: `${urlBase}/recherche?q={q}`,
        },
        'query-input': 'required name=q',
    },
});
</script>

<template>
    <Layout :titre="null">
        <!-- JSON-LD WebSite + SearchAction : posé dans le body (pas dans <Head>)
             car le rendu SSR d'Inertia/unhead sérialise le contenu d'un <script>
             passé par <Head> en attribut (innerHTML="...") au lieu du contenu de
             la balise — Google lirait un script vide. En v-html dans le body, le
             SSR rend le JSON brut. Valide aussi côté client. -->
        <script type="application/ld+json" v-html="jsonLd"></script>
        <div v-if="confirmationAvis" class="plate confirmation" role="status">
            <p>{{ confirmationAvis }}</p>
        </div>
        <div v-if="erreurEnvoi" class="plate erreur-envoi" role="alert">
            <p>{{ erreurEnvoi }}</p>
        </div>
        <section class="hero">
            <h1>Explorez le patrimoine naturel de votre territoire en quelques clics.</h1>
            <p>
                ZNIEFF, sites Natura 2000, aires protégées et patrimoine géologique
                réorganisés <strong>par commune</strong>, pas seulement par zone :
                cherchez votre commune et retrouvez les périmètres qui la concernent,
                les espèces et habitats recensés et les documents de référence.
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

        <div class="faq-cta">
            <p>
                <strong>Une question ?</strong> ZNIEFF, Natura 2000, ABC… retrouvez toutes les explications
                dans la <Link :href="route('faq.index')">FAQ du portail →</Link>
            </p>
        </div>

        <div class="faq-cta avis">
            <p>
                <b>Vous êtes nombreux à utiliser le portail quotidiennement, votre avis est donc précieux.</b>
                Une idée pour améliorer la navigation ou pour faciliter vos recherches ?
                Fonctionnalité manquante, affichage peu clair, donnée à signaler…
                <Link :href="route('avis.index')">Donnez votre avis !</Link>
            </p>
        </div>

        <p class="attribution">
            Données : INPN · MNHN (conditions de réutilisation affichées sur chaque fiche). Référentiels : IGN, INSEE, geo.api.gouv.fr.
        </p>
    </Layout>
</template>
