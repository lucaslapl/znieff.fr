<script setup>
import { Head, Link } from '@inertiajs/vue3';

defineProps({
    titre: { type: String, default: null },
});

// Libellés courts des clés de config portail.inpn.versions, pour le
// footer (la version longue reste affichée à côté).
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
            <title>{{ titre ? `${titre} · Portail ZNIEFF` : 'Portail ZNIEFF — patrimoine naturel des communes de France' }}</title>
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

        <main>
            <slot />
        </main>

        <footer class="site">
            <div class="inner">
                <div>
                    <strong>Portail ZNIEFF</strong> · znieff.fr<br />
                    Développé par <a href="https://lucaslaplanche.fr" target="_blank" rel="noopener">Lucas LAPLANCHE</a>.
                </div>
                <div>
                    Données ZNIEFF, Natura 2000 et aires protégées : INPN · MNHN (conditions de réutilisation affichées
                    sur chaque fiche et chaque export).<br />
                    Référentiels : IGN, INSEE, geo.api.gouv.fr.<br />
                    <strong>Versions des données :</strong>
                    <ul class="versions">
                        <li v-for="(ref, source) in referentiels" :key="source">
                            <b>{{ libellesVersions[source] ?? source }}</b> — {{ ref.version }}<template v-if="ref.importe_le"> (importé le {{ ref.importe_le }})</template>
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
};
</script>
