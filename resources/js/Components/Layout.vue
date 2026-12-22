<script setup>
import { computed } from 'vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import BandeauInpn from './BandeauInpn.vue';

const props = defineProps({
    titre: { type: String, default: null },
});

const page = usePage();

// Meta de la page courante (prop `meta` posée par chaque contrôleur) :
// description, canonical, noindex — centralisées ici pour éviter les
// doublons de balises <head> entre le layout et les pages. Les pages
// passent leur meta.title en prop `titre` (suffixé « · Portail ZNIEFF »).
const meta = computed(() => page.props.meta ?? {});
const titreDefaut = 'Portail ZNIEFF — patrimoine naturel des communes de France';
const descriptionDefaut = 'Inventaire ZNIEFF, sites Natura 2000, aires protégées et patrimoine géologique réorganisés par commune, sur toute la France. Données INPN · MNHN.';
const titreComplet = computed(() => props.titre ? `${props.titre} · Portail ZNIEFF` : (meta.value.title ?? titreDefaut));
const description = computed(() => meta.value.description ?? descriptionDefaut);
// og:url : canonical de la fiche, sinon URL absolue de la page courante
// (prop ziggy.location = $request->url(), partagée par le middleware).
const ogUrl = computed(() => meta.value.canonical ?? String(page.props.ziggy?.location ?? ''));

// Libellés courts des clés de config portail.inpn.versions, pour le
// footer (la version longue reste affichée à côté).
// Pages contenant des liens vers l'INPN (hors fiches espèces, toujours
// en ligne sur inpn.mnhn.fr) : bandeau d'avertissement tant que l'INPN
// n'est pas entièrement revenu.
const pagesAvecLiensInpn = [
    'Aires/Show',
    'Api/Index',
    'Donnees/Index',
    'Faq/Index',
    'Geologie/Index',
    'Geologie/Show',
    'Habitats/Index',
    'Habitats/Show',
    'Legal/MentionsLegales',
    'Natura/Show',
    'Zonages/Show',
];
const afficheBandeauInpn = computed(() => pagesAvecLiensInpn.includes(page.component));

const libellesVersions = {
    znieff: 'ZNIEFF I et II',
    natura: 'Natura 2000',
    aires: 'Aires protégées (APA)',
    adminexpress: 'Communes (IGN)',
    taxref: 'TAXREF',
    sensibilite: 'Sensibilité SINP',
    bdc: 'Statuts BDC',
    inpg: 'Patrimoine géologique',
    pdf: 'Fiches ZNIEFF PDF',
    habref: 'HABREF',
    organismes: 'Organismes SINP',
};
</script>

<template>
    <div>
        <Head>
            <title>{{ titreComplet }}</title>
            <meta name="description" :content="description" />
            <link v-if="meta.canonical" rel="canonical" :href="meta.canonical" />
            <meta v-if="meta.noindex" name="robots" content="noindex" />
            <meta property="og:title" :content="titreComplet" />
            <meta property="og:description" :content="description" />
            <meta property="og:url" :content="ogUrl" />
            <meta name="twitter:title" :content="titreComplet" />
            <meta name="twitter:description" :content="description" />
        </Head>

        <header class="site">
            <div class="brand">
                <img src="/logo.svg" width="30" height="30" alt="" aria-hidden="true" />
                <Link href="/">
                    Portail ZNIEFF
                    <small>Patrimoine naturel des communes de France</small>
                </Link>
            </div>
            <nav class="main">
                <Link href="/">Accueil</Link>
                <Link :href="route('communes.index')">Communes</Link>
                <Link :href="route('znieff.index')">ZNIEFF</Link>
                <Link :href="route('natura.index')">Natura 2000</Link>
                <Link :href="route('ap.index')">Aires protégées</Link>
                <Link :href="route('especes.index')">Espèces</Link>
                <Link :href="route('carte.index')">Carte</Link>
            </nav>
        </header>

        <BandeauInpn v-if="afficheBandeauInpn" />

        <main>
            <slot />
        </main>

        <footer class="site">
            <div class="inner">
                <div>
                    <strong>Portail ZNIEFF</strong> · znieff.fr<br />
                    Développé par <a href="https://lucaslaplanche.fr" target="_blank" rel="noopener">Lucas LAPLANCHE</a>.<br />
                    Code : <a href="https://www.gnu.org/licenses/agpl-3.0.html" target="_blank" rel="noopener">AGPL-3.0</a> · code source public · <Link :href="route('api-publique')">API ouverte</Link>.<br />
                    Données INPN/MNHN : <a href="https://inpn.mnhn.fr/legal" target="_blank" rel="noopener">conditions INPN</a>.
                </div>
                <div>
                    Données ZNIEFF, Natura 2000 et aires protégées : INPN · MNHN (conditions de réutilisation affichées
                    sur chaque fiche et chaque export).<br />
                    Référentiels : IGN, INSEE, geo.api.gouv.fr.<br />
                    <strong>Versions des données :</strong>
                    <ul class="versions">
                        <li v-for="(ref, source) in referentiels" :key="source">
                            <b>{{ libellesVersions[source] ?? source }}</b> — {{ ref.version }}<template v-if="ref.importe_le"> (importé le {{ dateImporte(ref.importe_le) }})</template>
                        </li>
                    </ul>
                </div>
                <div>
                    Fait avec sobriété : pas de traceur publicitaire.<br />
                    Mesure d'audience : <strong>Matomo autohébergé</strong> — aucune donnée transmise à un tiers.<br />
                    Audience anonyme, révocable à tout moment.
                </div>
                <div>
                    <ul class="liens">
                        <li><Link :href="route('donnees.index')">Données &amp; méthodologie</Link></li>
                        <li><Link :href="route('faq.index')">FAQ</Link></li>
                        <li><Link :href="route('api-publique')">API publique v1</Link></li>
                        <li><Link :href="route('contact.index')">Contact</Link></li>
                        <li><Link :href="route('avis.index')">Donnez votre avis</Link></li>
                        <li><Link :href="route('legal.mentions')">Mentions légales</Link></li>
                        <li><Link :href="route('legal.confidentialite')">Politique de confidentialité</Link></li>
                    </ul>
                </div>
            </div>
        </footer>
    </div>
</template>

<script>
export default {
    computed: {
        siteUrls() {
            return { abc: 'https://observatoire-abc.fr' };
        },
        referentiels() {
            // Prop `site` partagée par HandleInertiaRequests.
            return (this.$page.props.site?.referentiels ?? {});
        },
    },
    methods: {
        // AAAA-MM-JJ (ISO, format partagé avec l'API) -> JJ-MM-AAAA, tel quel
        // si la valeur ne respecte pas le format attendu.
        dateImporte(iso) {
            const morceaux = String(iso).split('-');
            return (morceaux.length === 3 && morceaux[0].length === 4)
                ? `${morceaux[2]}-${morceaux[1]}-${morceaux[0]}`
                : iso;
        },
    },
};
</script>
