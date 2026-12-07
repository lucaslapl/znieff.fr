<script setup>
import { Head, Link } from '@inertiajs/vue3';
import Layout from '../../Components/Layout.vue';
import CarteInteractive from '../../Components/CarteInteractive.vue';

const props = defineProps({
    meta: { type: Object, required: true },
    dept: { type: String, default: null },
    deptNom: { type: String, default: null },
    region: { type: String, default: null },
    departements: { type: Object, required: true },
    regions: { type: Object, required: true },
    deptsActifs: { type: Array, default: () => [] },
    focus: { type: Object, default: null },
});

/**
 * Sélecteur de territoire : formulaire GET simple (sobriété, la carte
 * recharge avec ?territoire=region-XX ou ?territoire=dept-XX ; pas de
 * mutation JS superflue). Les départements sont groupés par région,
 * chaque région proposant aussi « toute la région ».
 */
const groupeRegions = Object.entries(props.regions)
    .map(([code, r]) => ({
        code,
        nom: r.nom,
        depts: r.depts
            .map(d => ({ code: d, nom: props.departements[d] ?? d }))
            .sort((a, b) => a.code.localeCompare(b.code)),
    }))
    .sort((a, b) => a.nom.localeCompare(b.nom, 'fr'));

const choix = props.dept !== null
    ? 'dept-' + props.dept
    : (props.region !== null ? 'region-' + props.region : '');

const titreTerritoire = props.deptNom
    ? `${props.deptNom} (${props.dept})`
    : (props.region !== null ? (props.regions[props.region]?.nom ?? props.region) : null);
</script>

<template>
    <Layout :titre="meta.title">
        <Head>
            <title>{{ meta.title }} · Portail ZNIEFF</title>
            <meta name="description" :content="meta.description" />
            <link rel="canonical" :href="meta.canonical" />
        </Head>

        <h1>{{ titreTerritoire ? `Carte interactive du patrimoine naturel — ${titreTerritoire}` : 'Carte interactive du patrimoine naturel' }}</h1>
        <p class="lead">
            Surcouches précalculées par département : ZNIEFF de type I et II, sites Natura 2000,
            aires protégées et contours communaux. Aucune géométrie n'est calculée en ligne —
            les fichiers GeoJSON sont générés à l'import annuel du portail.
            <template v-if="focus?.famille === 'commune'">
                Cadrage sur la commune ; les périmètres qui la touchent sont visibles.
            </template>
        </p>

        <form method="get" action="/carte" class="searchbar" style="margin-top:1rem">
            <label for="territoire-select" class="hint" style="margin-right:.6rem">Territoire :</label>
            <select id="territoire-select" name="territoire" :value="choix" style="flex:1 1 auto">
                <option value="">Toute la France (vue d'ensemble)</option>
                <optgroup v-for="r in groupeRegions" :key="r.code" :label="r.nom">
                    <option :value="'region-' + r.code">Toute la région — {{ r.nom }}</option>
                    <option v-for="d in r.depts" :key="d.code" :value="'dept-' + d.code">{{ d.code }} — {{ d.nom }}</option>
                </optgroup>
            </select>
            <button class="btn" type="submit">Afficher</button>
        </form>

        <div style="margin-top:1.25rem">
            <CarteInteractive :depts="deptsActifs" :focus="focus" />
        </div>

        <p v-if="!deptsActifs.length" class="lead" style="margin-top:1rem">
            La carte affiche la France entière. Choisissez une région ou un département
            ci-dessus pour afficher les zonages : ZNIEFF I et II, Natura 2000, aires
            protégées. Chaque périmètre est cliquable et renvoie vers sa fiche ;
            chaque contour communal vers la fiche de la commune.
        </p>

        <p v-if="focus" class="hint">
            <Link v-if="focus.famille === 'commune'" :href="route('commune.show', focus.cle)">← Fiche de la commune</Link>
            <Link v-else :href="route('znieff.show', focus.cle)">← Fiche du zonage</Link>
        </p>
        <p class="attribution">
            Périmètres : INPN (MNHN) — conditions de réutilisation INPN, jamais LO 2.0.
            Contours communaux : AdminExpress (IGN). Petites zones (moins d'un hectare) :
            rendues par un point, surface affichée sur leur fiche.
        </p>
    </Layout>
</template>
