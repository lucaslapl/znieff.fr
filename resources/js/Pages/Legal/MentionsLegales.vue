<script setup>
import { Head, Link } from '@inertiajs/vue3';
import Layout from '../../Components/Layout.vue';

/**
 * Mentions légales — sur le modèle de l'Observatoire des ABC, adapté
 * à un portail en lecture seule (pas de compte, pas de contribution).
 */
const props = defineProps({
    meta: { type: Object, required: true },
});
</script>

<template>
    <Layout :titre="meta.title">
        <Head>
            <title>{{ meta.title }} · Portail ZNIEFF</title>
            <meta name="description" :content="meta.description" />
            <link rel="canonical" :href="meta.canonical" />
        </Head>
        <p class="breadcrumb"><Link href="/">Accueil</Link> › Mentions légales</p>
        <h1>Mentions légales</h1>

        <h2>Éditeur du site</h2>
        <div class="plate">
            <p>
                « Portail ZNIEFF » est un projet ouvert développé et édité par
                <a href="https://lucaslaplanche.fr" target="_blank" rel="noopener">Lucas LAPLANCHE</a>,
                consacré au patrimoine naturel officiel de France (ZNIEFF de type I et II,
                sites Natura 2000, aires protégées), réorganisé par commune — sur les mêmes
                principes que l'<a href="https://observatoire-abc.fr" target="_blank" rel="noopener">Observatoire des ABC</a>.
                Contact pour toute question : via la page
                <a href="https://lucaslaplanche.fr" target="_blank" rel="noopener">lucaslaplanche.fr</a>.
            </p>
        </div>

        <h2>Hébergement</h2>
        <div class="plate">
            <p>
                Le site est publié à l'adresse znieff.fr et hébergé par
                <a href="https://pulseheberg.com" target="_blank" rel="noopener">PulseHeberg</a>,
                SAS au 9, Boulevard de Strasbourg, 83000 Toulon (RCS Toulon 824 070 619,
                SIRET 824 070 619 00039, TVA FR29824070619) —
                <a href="https://pulseheberg.com/legal" target="_blank" rel="noopener">mentions légales de l'hébergeur</a>.
            </p>
        </div>

        <h2>Données personnelles</h2>
        <div class="plate">
            <p>
                Ce site est un portail en lecture seule : il ne propose ni compte, ni formulaire
                de contact, ni espace de contribution. Aucune donnée personnelle n'est collectée
                à la consultation. Voir la page
                <Link :href="route('legal.confidentialite')">Politique de confidentialité</Link>.
            </p>
        </div>

        <h2>Données et licences</h2>
        <div class="plate">
            <p>
                Les données naturalistes (ZNIEFF, Natura 2000, aires protégées, espèces, habitats)
                proviennent de l'<a href="https://inpn.mnhn.fr" target="_blank" rel="noopener">INPN · MNHN</a>
                et sont rediffusées <strong>telles quelles</strong>, sous les
                <a href="https://inpn.mnhn.fr/legal" target="_blank" rel="noopener">licences de l'INPN ↗</a>,
                avec attribution MNHN et version de la base affichées sur chaque fiche et chaque
                export — jamais sous Licence Ouverte 2.0 pour ces données. Les
                <strong>espèces confidentielles ne sont jamais affichées ni comptées</strong>
                (filtre posé côté requête), et aucune localisation précise d'espèce sensible
                n'est diffusée.
            </p>
            <p>
                Les référentiels géographiques et administratifs (communes, départements, codes
                postaux) viennent de l'IGN (AdminExpress), de l'INSEE (code officiel géographique)
                et de geo.api.gouv.fr.
            </p>
        </div>

        <h2>Code source</h2>
        <div class="plate">
            <p>
                Le code source du portail est publié sous licence libre
                <a href="https://www.gnu.org/licenses/agpl-3.0.html" target="_blank" rel="noopener">AGPL-3.0</a>.
                Les versions modifiées diffusées en ligne doivent publier leurs sources.
            </p>
        </div>

        <p class="attribution">
            Données : INPN · MNHN (conditions de réutilisation INPN). Référentiels : IGN, INSEE, geo.api.gouv.fr.
        </p>
    </Layout>
</template>
