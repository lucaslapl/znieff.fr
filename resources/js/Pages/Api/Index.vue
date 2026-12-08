<script setup>
import { Link } from '@inertiajs/vue3';
import Layout from '../../Components/Layout.vue';

defineProps({
    meta: { type: Object, required: true },
});

const endpoints = [
    { m: 'GET', p: '/api/v1/stats', d: 'Compteurs du référentiel courant (communes, ZNIEFF, Natura 2000, aires protégées).' },
    { m: 'GET', p: '/api/v1/communes?q=&dept=&page=', d: 'Liste paginée des communes (recherche par nom, code INSEE ou code postal).' },
    { m: 'GET', p: '/api/v1/communes/{insee}', d: 'Fiche d’une commune : ZNIEFF, sites Natura 2000 et aires protégées la touchant, compteurs d’espèces.' },
    { m: 'GET', p: '/api/v1/znieff?q=&dept=&type=&page=', d: 'Liste paginée des ZNIEFF I et II (recherche par identifiant ou nom).' },
    { m: 'GET', p: '/api/v1/znieff/{id}', d: 'Fiche ZNIEFF : communes et espèces déterminantes paginées (hors espèces confidentielles/sensibles).' },
    { m: 'GET', p: '/api/v1/natura?q=&dept=&type=&page=', d: 'Liste paginée des sites Natura 2000.' },
    { m: 'GET', p: '/api/v1/natura/{code}', d: 'Fiche Natura 2000 (code FR…) : communes, habitats et espèces du FSD paginés.' },
    { m: 'GET', p: '/api/v1/ap?q=&dept=&type=&page=', d: 'Liste paginée des aires protégées.' },
    { m: 'GET', p: '/api/v1/ap/{id}', d: 'Fiche d’aire protégée : communes, zonages, habitats et sites Natura recoupant l’aire.' },
    { m: 'GET', p: '/api/v1/especes?q=&page=', d: 'Liste paginée des espèces à fiche publique (TAXREF) — jamais les espèces sensibles ou confidentielles.' },
    { m: 'GET', p: '/api/v1/especes/{cd_ref}', d: 'Fiche espèce : statuts, ZNIEFF déterminantes et communes de présence (404 si espèce sensible).' },
    { m: 'GET', p: '/api/v1/habitats?q=&type=&page=', d: 'Liste paginée des habitats HABREF (MNHN).' },
    { m: 'GET', p: '/api/v1/habitats/{cd_hab}', d: 'Fiche habitat HABREF : taxons caractéristiques et sites Natura 2000 la citant.' },
];
</script>

<template>
    <Layout :titre="meta.title">
        <p class="breadcrumb"><Link href="/">Accueil</Link> › API publique</p>
        <h1>API publique &amp; conditions d’utilisation</h1>
        <p class="lead">
            Le Portail ZNIEFF propose une <strong>API publique en lecture seule</strong> pour
            réutiliser les faits bruts du patrimoine naturel — ZNIEFF, Natura 2000, aires
            protégées, espèces et habitats — depuis des sites tiers, des collectivités ou des
            travaux de recherche, en créditant la source.
        </p>

        <h2>Endpoints (v1)</h2>
        <div class="plate">
            <table>
                <thead>
                    <tr><th>Méthode</th><th>Endpoint</th><th>Description</th></tr>
                </thead>
                <tbody>
                    <tr v-for="e in endpoints" :key="e.p">
                        <td><strong>{{ e.m }}</strong></td>
                        <td><code>{{ e.p }}</code></td>
                        <td>{{ e.d }}</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <p>
            Réponses en <strong>JSON</strong>, paginées (25 éléments par page, paramètre
            <code>?page=</code>), mises en cache (<code>ETag</code>, <code>304 Not Modified</code>),
            limitées à <strong>60 requêtes/minute par adresse IP</strong>, CORS ouvert, sans clé
            ni compte. Chaque réponse enveloppe la ressource dans <code>data</code> et porte les
            métadonnées dans <code>meta</code> (source, conditions, versions des référentiels).
            Les géométries ne sont pas calculées côté serveur : chaque ressource référence son
            contour GeoJSON précalculé (champ <code>geojson</code>, servi depuis <code>/geo/</code>).
        </p>
        <p>
            <a class="btn" href="/api/doc">Documentation interactive (OpenAPI)</a>
            <a class="btn" href="/api/doc/openapi.yaml">Spécification OpenAPI (YAML)</a>
        </p>
        <p>Exemple :</p>
        <div class="plate"><code>curl https://znieff.fr/api/v1/communes/27375</code></div>

        <h2>Conditions de réutilisation et crédit</h2>
        <div class="plate">
            <p>
                Les données naturalistes rediffusées par l’API (ZNIEFF, Natura 2000, aires protégées,
                espèces, habitats, patrimoine géologique) proviennent de l’<strong>INPN · MNHN</strong>
                et sont fournies telles quelles sous les
                <a href="https://inpn.mnhn.fr/legal" target="_blank" rel="noopener">conditions de réutilisation de l’INPN/MNHN</a>
                — <strong>pas sous Licence Ouverte 2.0</strong>. Toute réutilisation doit créditer
                « INPN · MNHN » et la version des référentiels indiquée dans <code>meta.versions</code> :
            </p>
            <p><em>Source : INPN · MNHN (inpn.mnhn.fr), données ZNIEFF, Natura 2000 et aires protégées rediffusées par le Portail ZNIEFF (znieff.fr) sous les conditions de l’INPN.</em></p>
            <p>
                Les <strong>espèces confidentielles ou sensibles</strong> (référentiel SINP) ne sont
                jamais servies par l’API : ni liste, ni compteur, ni fiche (404), et aucune
                localisation précise d’espèce sensible. Les demandes de données sensibles passent
                par le <a href="https://sinp.naturefrance.fr/" target="_blank" rel="noopener">SINP</a>.
            </p>
        </div>

        <h2>Absence de garantie</h2>
        <p>
            Les données sont fournies « en l’état », sans garantie d’exactitude, de complétude,
            d’actualité ni de disponibilité. Croisez toujours avec les sources officielles (INPN)
            avant toute décision.
        </p>
    </Layout>
</template>
