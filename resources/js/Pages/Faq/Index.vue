<script setup>
import { reactive } from 'vue';
import { Link } from '@inertiajs/vue3';
import Layout from '../../Components/Layout.vue';

/**
 * FAQ — contenu rédactionnel entièrement dans les tableaux ci-dessous
 * (une entrée = une question). Les réponses sont du HTML : les liens
 * internes s'écrivent en dur ("/donnees", "/api"…), les externes avec
 * target="_blank" rel="noopener". Accordéon animé en CSS pur
 * (grid-template-rows 0fr -> 1fr) : le contenu reste dans le DOM,
 * donc présent dans le HTML rendu serveur (SEO).
 */
const props = defineProps({
    meta: { type: Object, required: true },
});

// État ouvert/fermé de chaque question (clé = section + index).
const ouvert = reactive({});
const cle = (s, i) => `${s}-${i}`;
const basculer = (k) => { ouvert[k] = !ouvert[k]; };

const sections = [
    {
        titre: 'Le portail',
        items: [
            {
                q: 'Qu\'est-ce que znieff.fr ?',
                a: 'znieff.fr est un portail public qui présente le <strong>patrimoine naturel officiel de France</strong>, réorganisé <strong>par commune</strong> : les ZNIEFF (types I et II), les sites Natura 2000, les aires protégées et le patrimoine géologique. Le principe : des faits bruts sourcés, aucun indicateur composite, et les sources sont créditées sur chaque page.',
            },
            {
                q: 'D\'où viennent les données ?',
                a: 'Les données naturalistes (ZNIEFF, Natura 2000, aires protégées, espèces, habitats) proviennent de l\'<a href="https://inpn.mnhn.fr" target="_blank" rel="noopener">INPN · MNHN</a>. Les communes, départements et codes postaux viennent de l\'IGN (AdminExpress), de l\'INSEE et de geo.api.gouv.fr. Les fonds de carte sont ceux de l\'IGN. La <strong>version de chaque référentiel</strong> est affichée en pied de page, avec la date du dernier import.',
            },
            {
                q: 'Les données sont-elles en open data ?',
                a: 'Les données naturalistes sont rediffusées <strong>telles quelles</strong>, sous les <a href="https://inpn.mnhn.fr/legal" target="_blank" rel="noopener">licences de l\'INPN ↗</a>, avec attribution MNHN — elles ne sont <strong>jamais</strong> présentées comme « Licence Ouverte 2.0 ». Le <strong>code source</strong> du portail est publié sous licence libre <a href="https://www.gnu.org/licenses/agpl-3.0.html" target="_blank" rel="noopener">AGPL-3.0</a>. Voir <a href="/donnees">Données &amp; méthodologie</a>.',
            },
            {
                q: 'Existe-t-il une API ?',
                a: 'Oui. Une <a href="/api">API publique v1</a>, en lecture seule, documentée sur la page <a href="/api/doc">/api/doc</a>. Les réponses comportent l\'attribution INPN/MNHN et les versions des référentiels.',
            },
            {
                q: 'Qui édite ce site ?',
                a: 'Le portail est développé et édité par Lucas LAPLANCHE, développeur web et naturaliste, sur les mêmes principes que l\'<a href="https://observatoire-abc.fr" target="_blank" rel="noopener">Observatoire des ABC</a>. Pour toute question : la page <a href="/contact">Contact</a>. Voir aussi les <a href="/mentions-legales">mentions légales</a>.',
            },
        ],
    },
    {
        titre: 'Glossaire — les termes techniques expliqués',
        items: [
            {
                q: 'ZNIEFF (Zone Naturelle d\'Intérêt Écologique, Faunistique et Floristique)',
                a: 'L\'<strong>inventaire national des espaces naturels remarquables</strong>, lancé dans les années 1980 et aujourd\'hui piloté par l\'INPN/MNHN. Une ZNIEFF n\'est <strong>pas une zone protégée</strong> au sens réglementaire : c\'est un constat scientifique de valeur patrimoniale, qui éclaire l\'aménagement du territoire.',
            },
            {
                q: 'ZNIEFF de type I et de type II',
                a: 'Le <strong>type I</strong> désigne des secteurs de petite taille à forte valeur patrimoniale (le « cœur » d\'un site). Le <strong>type II</strong> désigne de grands ensembles naturels cohérents et fonctionnels (vallée, massif, littoral…) qui englobent souvent plusieurs zones de type I.',
            },
            {
                q: 'Natura 2000',
                a: 'Le <strong>réseau européen de sites naturels</strong> créé par deux directives : la directive « Oiseaux » (1979) et la directive « Habitats » (1992). Chaque site vise à préserver des espèces et des habitats menacés à l\'échelle européenne.',
            },
            {
                q: 'SIC, ZPS, ZSC',
                a: 'Trois statuts du réseau Natura 2000 : <strong>SIC</strong> (Site d\'Importance Communautaire, au titre de la directive Habitats), <strong>ZPS</strong> (Zone de Protection Spéciale, au titre de la directive Oiseaux), et <strong>ZSC</strong> (Zone Spéciale de Conservation : un SIC désigné officiellement par arrêté, doté d\'un DOCOB).',
            },
            {
                q: 'DOCOB (Document d\'objectifs)',
                a: 'Le <strong>plan de gestion concerté</strong> d\'un site Natura 2000 : il fixe les objectifs de conservation et les actions à mener, élaboré avec les acteurs locaux (collectivités, agriculteurs, associations…). Les DOCOB sont des documents publics, déjà diffusés par l\'INPN ; ils sont servis sur les fiches des sites Natura 2000.',
            },
            {
                q: 'Aire protégée',
                a: 'Un espace faisant l\'objet d\'une <strong>protection réglementaire nationale</strong> : parc national, parc naturel régional, réserve naturelle, réserve biologique, aire de protection de biotope, etc. Le portail les présente par famille sur la page <a href="/ap">/ap</a>.',
            },
            {
                q: 'ABC (Atlas de la biodiversité communale)',
                a: 'Une démarche portée par l\'<a href="https://ofb.gouv.fr" target="_blank" rel="noopener">Office français de la biodiversité</a> pour que <strong>chaque commune connaisse, préserve et valorise son patrimoine naturel</strong>. Ce portail partage la même philosophie que l\'<a href="https://observatoire-abc.fr" target="_blank" rel="noopener">Observatoire des ABC</a> : des données sourcées, compréhensibles par tous.',
            },
            {
                q: 'Espèce ou habitat « d\'intérêt communautaire »',
                a: 'Une espèce ou un habitat listé aux annexes des directives européennes « Habitats » et « Oiseaux » : c\'est précisément ce qui justifie la désignation d\'un site Natura 2000.',
            },
            {
                q: 'Espèce confidentielle / sensible',
                a: 'Une espèce dont la localisation précise ne doit pas être divulguée (dérangement, prélèvement…). Sur ce portail, les espèces confidentielles ne sont <strong>jamais affichées ni comptées</strong> — pas même leur nom sur les listes et les fiches (le filtre est appliqué côté serveur, pas seulement à l\'affichage). Seul un lien externe vers la fiche INPN peut apparaître dans la recherche, sans aucune donnée de présence.',
            },
            {
                q: 'INPN (Inventaire national du patrimoine naturel)',
                a: 'La base de connaissances sur la nature en France, gérée par le <strong>Muséum national d\'Histoire naturelle (MNHN)</strong> : inventaire ZNIEFF, Natura 2000, TAXREF (référentiel des espèces), etc. <a href="https://inpn.mnhn.fr" target="_blank" rel="noopener">inpn.mnhn.fr ↗</a>',
            },
            {
                q: 'Fiche commune, fiche zone',
                a: 'Le portail s\'organise autour de deux types de fiches : la <strong>fiche commune</strong> (toutes les communes de France y figurent, même sans zonage) qui agrège les ZNIEFF, sites Natura 2000 et aires protégées qui la concernent, et la <strong>fiche zone</strong> qui détaille un zonage précis (limites, espèces, habitats, surfaces).',
            },
        ],
    },
    {
        titre: 'Questions pratiques',
        items: [
            {
                q: 'Comment lire une fiche commune ou une fiche zone ?',
                a: 'Chaque fiche présente les zonages concernés (avec leurs surfaces en hectares et leur part dans la commune ou le zonage), les espèces et habitats recensés, et les liens vers la carte. Les listes longues sont <strong>paginées côté serveur</strong> pour rester lisibles.',
            },
            {
                q: 'Pourquoi certaines espèces n\'apparaissent-elles pas ?',
                a: 'Si certaines espèces ne sont pas affichées, c\'est parce qu\'elles sont <strong>confidentielles</strong> (règles SINP de protection des données sensibles) : elles sont exclues de toutes les listes et de tous les compteurs. Voir le glossaire ci-dessus.',
            },
            {
                q: 'Que signifient les surfaces en hectares et les pourcentages ?',
                a: 'Les surfaces et les parts (de la commune ou du zonage) sont <strong>précalculées à partir des géométries officielles</strong> des zonages, puis stockées sous forme de simples nombres : le site ne fait aucun calcul spatial en ligne.',
            },
            {
                q: 'Ma commune n\'a aucun zonage affiché, est-ce normal ?',
                a: 'Oui. Toutes les communes de France ont une fiche, mais toutes ne comportent pas de ZNIEFF, de site Natura 2000 ou d\'aire protégée. La fiche indique alors simplement l\'absence de zonage.',
            },
            {
                q: 'Les données sont-elles à jour ?',
                a: 'La <strong>version et la date de chaque référentiel</strong> (ZNIEFF, Natura 2000, aires protégées, communes…) sont affichées en pied de page, avec la date du dernier import. Les mises à jour suivent les publications de l\'INPN.',
            },
            {
                q: 'Puis-je réutiliser les cartes ou exporter les données ?',
                a: 'Les listes proposent des <strong>exports CSV/GeoJSON</strong> de la liste filtrée, et les couches cartographiques sont des GeoJSON précalculés servis statiquement. Dans tous les cas, les conditions de réutilisation de l\'INPN s\'appliquent et l\'attribution MNHN est reprise dans l\'export. Voir <a href="/donnees">Données &amp; méthodologie</a> et l\'<a href="/api">API publique</a>.',
            },
        ],
    },
];
</script>

<template>
    <Layout :titre="meta.title">
        <p class="breadcrumb"><Link href="/">Accueil</Link> › FAQ</p>
        <h1>Questions fréquentes (FAQ)</h1>
        <p class="lead">
            Le portail expliqué simplement : ce qu'il présente, d'où viennent les données,
            et la signification des termes techniques (ZNIEFF, Natura 2000, ABC…).
        </p>

        <section v-for="(section, s) in sections" :key="section.titre">
            <h2>{{ section.titre }}</h2>
            <div class="plate faq">
                <div v-for="(item, i) in section.items" :key="item.q" class="faq-item">
                    <button
                        type="button"
                        class="faq-q"
                        :aria-expanded="ouvert[cle(s, i)] ? 'true' : 'false'"
                        :aria-controls="`faq-r-${cle(s, i)}`"
                        @click="basculer(cle(s, i))"
                    >{{ item.q }}</button>
                    <div
                        :id="`faq-r-${cle(s, i)}`"
                        class="faq-r"
                        :class="{ ferme: !ouvert[cle(s, i)] }"
                        role="region"
                        :aria-hidden="ouvert[cle(s, i)] ? 'false' : 'true'"
                    >
                        <div class="faq-r-inner">
                            <div class="reponse" v-html="item.a"></div>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </Layout>
</template>
