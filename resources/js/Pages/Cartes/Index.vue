<script setup>
import { computed, ref, watch } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import Layout from '../../Components/Layout.vue';
import CarteInteractive from '../../Components/CarteInteractive.vue';
import { deptsDuTerritoire } from '../../map/territoire';

const props = defineProps({
    meta: { type: Object, required: true },
    // Page pilier SEO « carte ZNIEFF » (/carte seul, sans territoire ni
    // cadrage) : contenu éditorial, chiffres réels et maillage vers les
    // pages territoires. Les variantes (?dept=, ?region=, /carte/znieff/{id},
    // /carte/commune/{slug}) gardent leur structure et leurs meta actuels.
    pilier: { type: Boolean, default: false },
    chiffres: { type: Object, default: null },
    liensTerritoires: { type: Array, default: () => [] },
    dept: { type: String, default: null },
    deptNom: { type: String, default: null },
    region: { type: String, default: null },
    departements: { type: Object, required: true },
    regions: { type: Object, required: true },
    deptsActifs: { type: Array, default: () => [] },
    focus: { type: Object, default: null },
});

/**
 * Sélecteur de territoire : les départements sont groupés par région,
 * chaque région proposant aussi « toute la région ».
 *
 * Avec JS, la sélection recharge UNIQUEMENT la carte (props `depts` /
 * `focus` de CarteInteractive, qui fetch les GeoJSON statiques) SANS
 * navigation : on reste sur la même page, dès le changement de select
 * (le bouton « Afficher » a été retiré). Sans JS le select est inerte —
 * la carte Leaflet nécessite de toute façon JS ; les URLs ?territoire=…
 * restent accessibles en lien direct (sitemap, fiches).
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

// Valeur courante du <select> (initialisée depuis l'URL à l'atterrissage).
const choix = ref(props.dept !== null
    ? 'dept-' + props.dept
    : (props.region !== null ? 'region-' + props.region : ''));

// Départements dont la carte affiche les surcouches. Initialisés depuis
// la prop serveur (cadrage d'atterrissage) : pour un cadrage zonage
// interdépartemental, deptsActifs couvre PLUS de départements que le
// seul département de cadrage — d'où un état dédié, pas un computed de
// `choix`.
const deptsSelection = ref([...props.deptsActifs]);

// Cadrage (zone/commune) éventuel — effacé dès que l'utilisateur choisit
// un territoire lui-même.
const focusActif = ref(props.focus);

// Si Inertia réutilise l'instance avec de nouvelles props (navigation
// interne vers une autre URL de carte), on resynchronise l'état local.
watch(() => [props.dept, props.region, props.focus, props.deptsActifs], () => {
    choix.value = props.dept !== null
        ? 'dept-' + props.dept
        : (props.region !== null ? 'region-' + props.region : '');
    deptsSelection.value = [...props.deptsActifs];
    focusActif.value = props.focus;
});

// H1 : titre éditorial sur la page pilier ; sur les variantes, le titre
// suit la sélection courante pour rester cohérent avec la carte (qui
// recharge sans navigation).
const titreH1 = computed(() => {
    if (props.pilier) {
        return 'Carte des ZNIEFF en France';
    }
    if (choix.value.startsWith('dept-')) {
        const code = choix.value.slice(5).toUpperCase();
        const nom = props.departements[code];
        return nom
            ? `Carte interactive du patrimoine naturel — ${nom} (${code})`
            : 'Carte interactive du patrimoine naturel';
    }
    if (choix.value.startsWith('region-')) {
        const code = choix.value.slice(7).toUpperCase();
        const nom = props.regions[code]?.nom;
        return nom
            ? `Carte interactive du patrimoine naturel — ${nom}`
            : 'Carte interactive du patrimoine naturel';
    }
    return 'Carte interactive du patrimoine naturel';
});

// Sur la page pilier, le Layout reçoit titre=null : il reprend meta.title
// TEL QUEL — title exact, sans le suffixe « · Portail ZNIEFF » qu'il
// ajoute à toute prop `titre` (mécanisme déjà utilisé par l'accueil).
// Sur les variantes, meta.title est passé en prop `titre` et suffixé
// comme avant.
const titreLayout = computed(() => props.pilier ? null : props.meta.title);

/** Applique la sélection courante : seule la carte recharge ses données. */
function appliquerTerritoire() {
    const nouveaux = deptsDuTerritoire(choix.value, props.regions, props.departements);
    if (nouveaux.join(',') === deptsSelection.value.join(',') && focusActif.value === null) {
        return; // sélection inchangée : rien à recharger
    }
    deptsSelection.value = nouveaux;
    focusActif.value = null;
}

function onChangeTerritoire(evenement) {
    choix.value = evenement.target.value;
    appliquerTerritoire();
}

// ---------------------------------------------------------------------------
// Page pilier uniquement ci-dessous.
// ---------------------------------------------------------------------------

const page = usePage();
// URL de base depuis la prop ziggy partagée (pas de route() global dans un
// <script setup> : ZiggyVue ne l'injecte que dans les templates — crash SSR).
const urlBase = String(page.props.ziggy?.url ?? '/').replace(/\/$/, '');

// Référentiel ZNIEFF courant (même source que le pied de page) : version
// et date d'import affichées pour étayer les chiffres.
const refZnieff = computed(() => page.props.site?.referentiels?.znieff ?? null);

// Nombre à la française (espace simple, comme Chapeaux::nombre côté PHP) :
// déterministe entre le SSR (node) et le client (navigateur), contrairement
// à toLocaleString dont le résultat dépend de l'ICU de l'exécutable.
const nombre = (n) => String(n).replace(/\B(?=(\d{3})+(?!\d))/g, ' ');

// AAAA-MM-JJ -> JJ-MM-AAAA (même format que le pied de page).
const dateFr = (iso) => {
    const m = String(iso).split('-');
    return (m.length === 3 && m[0].length === 4) ? `${m[2]}-${m[1]}-${m[0]}` : iso;
};

// « extraction ZNIEFF INPN — juin 2025 » (importé le 12-01-2026)
const versionZnieff = computed(() => {
    const ref = refZnieff.value;
    if (! ref) {
        return '';
    }

    return `« ${ref.version} »${ref.importe_le ? ` (importé le ${dateFr(ref.importe_le)})` : ''}`;
});

// Maillage territoires : mêmes groupes que le sélecteur (régions triées
// par nom, départements par code) mais en vraies balises <a> crawlables,
// générées côté serveur. Les régions n'ont pas de page dédiée sur le
// portail : titres de groupe SANS lien — jamais de lien mort.
const groupesLiens = computed(() => props.liensTerritoires
    .map(g => ({
        ...g,
        departements: [...g.departements].sort((a, b) => a.code.localeCompare(b.code)),
    }))
    .sort((a, b) => a.nom.localeCompare(b.nom, 'fr')));

// FAQ : une seule source alimente le texte visible ET le JSON-LD
// FAQPage — les deux correspondent exactement.
const faq = computed(() => {
    const c = props.chiffres ?? {};

    return [
        {
            q: 'Qu\'est-ce qu\'une ZNIEFF ?',
            r: 'Une Zone Naturelle d\'Intérêt Écologique, Faunistique et Floristique : un zonage de l\'inventaire national du patrimoine naturel, piloté par l\'INPN (MNHN/OFB). C\'est un inventaire de connaissance, pas un statut de protection réglementaire en soi.',
        },
        {
            q: 'Combien y a-t-il de ZNIEFF en France ?',
            r: `La base du portail compte ${nombre(c.znieff)} ZNIEFF (${nombre(c.znieff_type1)} de type I et ${nombre(c.znieff_type2)} de type II), d'après le référentiel INPN ${versionZnieff.value}.`,
        },
        {
            q: 'Quelle est la différence entre une ZNIEFF et un site Natura 2000 ?',
            r: 'Une ZNIEFF est un inventaire de connaissance scientifique, sans obligation réglementaire ; un site Natura 2000 est désigné au titre des directives européennes « Habitats » et « Oiseaux » et emporte des obligations de conservation.',
        },
        {
            q: 'Puis-je télécharger les zonages ?',
            r: 'Oui : exports CSV et GeoJSON depuis les listes et la page « Données & méthodologie » (/donnees), et API publique v1 (/api) pour les mêmes données en JSON — sous les conditions de réutilisation INPN.',
        },
        {
            q: 'Les données sont-elles officielles ?',
            r: 'Oui : elles proviennent de l\'INPN (MNHN/OFB) ; les versions des référentiels et leurs dates d\'import sont affichées en pied de page de chaque page du portail.',
        },
    ];
});

// JSON-LD posés dans le body (pas dans <Head>) : le rendu SSR d'Inertia/
// unhead sérialise le contenu d'un <script> passé par <Head> en attribut
// (innerHTML="...") au lieu du contenu de la balise — Google lirait un
// script vide. En v-html dans le body, le SSR rend le JSON brut (même
// pattern que Home.vue). Valide aussi côté client.
const jsonLdFilAriane = computed(() => JSON.stringify({
    '@context': 'https://schema.org',
    '@type': 'BreadcrumbList',
    itemListElement: [
        { '@type': 'ListItem', position: 1, name: 'Accueil', item: `${urlBase}/` },
        { '@type': 'ListItem', position: 2, name: 'Carte', item: `${urlBase}/carte` },
    ],
}));

const jsonLdFaq = computed(() => JSON.stringify({
    '@context': 'https://schema.org',
    '@type': 'FAQPage',
    mainEntity: faq.value.map(f => ({
        '@type': 'Question',
        name: f.q,
        acceptedAnswer: { '@type': 'Answer', text: f.r },
    })),
}));
</script>

<template>
    <Layout :titre="titreLayout">
        <!-- JSON-LD de la page pilier (body, cf. commentaire ci-dessus). -->
        <script v-if="pilier" type="application/ld+json" v-html="jsonLdFilAriane"></script>
        <script v-if="pilier" type="application/ld+json" v-html="jsonLdFaq"></script>

        <template v-if="pilier">
            <p class="breadcrumb"><Link href="/">Accueil</Link> › Carte</p>
        </template>

        <h1>{{ titreH1 }}</h1>

        <p v-if="pilier" class="lead">
            La carte interactive réunit les {{ nombre(chiffres.znieff) }} zonages ZNIEFF de France
            (métropole et outre-mer), la totalité des {{ nombre(chiffres.natura) }} sites Natura 2000
            et des {{ nombre(chiffres.aires) }} aires protégées, ainsi que les contours de toutes les
            communes — données officielles INPN/MNHN, référentiel ZNIEFF {{ versionZnieff }}.
            Chaque périmètre de zonage est cliquable et ouvre sa fiche.
        </p>
        <p v-else class="lead">
            Surcouches précalculées par département : ZNIEFF de type I et II, sites Natura 2000,
            aires protégées et contours communaux. Aucune géométrie n'est calculée en ligne —
            les fichiers GeoJSON sont générés à l'import annuel du portail.
            <template v-if="focus?.famille === 'commune'">
                Cadrage sur la commune ; les périmètres qui la touchent sont visibles.
            </template>
        </p>

        <template v-if="pilier">
            <h2>Qu'est-ce qu'une ZNIEFF ?</h2>
            <div class="plate">
                <p>
                    Une ZNIEFF — <strong>Zone Naturelle d'Intérêt Écologique, Faunistique et Floristique</strong> —
                    est un zonage de l'inventaire national du patrimoine naturel : un territoire dont les
                    habitats, les espèces ou le patrimoine géologique sont remarquables. L'inventaire
                    distingue les <strong>ZNIEFF de type I</strong>, secteurs de grand intérêt biologique
                    (espèces ou habitats remarquables, souvent de superficie limitée), et les
                    <strong>ZNIEFF de type II</strong>, grands ensembles naturels riches et peu modifiés.
                    Il est piloté par l'INPN (Muséum national d'Histoire naturelle / Office français de la
                    biodiversité) avec les correspondants régionaux.
                </p>
                <p style="margin-bottom:0">
                    À noter : une ZNIEFF est un <strong>inventaire de connaissance</strong> — elle ne
                    constitue pas, en soi, un statut de protection réglementaire. Les protections
                    réglementaires sont portées par d'autres outils, Natura 2000 et aires protégées
                    (voir le tableau ci-dessous).
                </p>
            </div>

            <!-- La carte suit immédiatement l'encadré « Qu'est-ce qu'une
                 ZNIEFF ? » : sélecteur + carte + aide, commune à toutes
                 les variantes de la page. -->
            <h2>Consulter la carte</h2>
        </template>

        <!-- Sélecteur de territoire : avec JS, la sélection recharge
             UNIQUEMENT la carte (props `depts`/`focus` de CarteInteractive,
             qui fetch les GeoJSON statiques) dès le changement — sans
             navigation, sans bouton « Afficher ». Sans JS, le select est
             inerte (la carte Leaflet nécessite de toute façon JS) ; les
             URLs ?territoire=… restent accessibles en lien direct. -->
        <form method="get" action="/carte" class="searchbar" style="margin-top:1rem" @submit.prevent="appliquerTerritoire">
            <label for="territoire-select" class="hint" style="margin-right:.6rem">Territoire :</label>
            <select id="territoire-select" name="territoire" :value="choix" style="flex:1 1 auto" @change="onChangeTerritoire">
                <option value="">Toute la France (vue d'ensemble)</option>
                <optgroup v-for="r in groupeRegions" :key="r.code" :label="r.nom">
                    <option :value="'region-' + r.code">Toute la région — {{ r.nom }}</option>
                    <option v-for="d in r.depts" :key="d.code" :value="'dept-' + d.code">{{ d.code }} — {{ d.nom }}</option>
                </optgroup>
            </select>
        </form>

        <div style="margin-top:1.25rem">
            <CarteInteractive :depts="deptsSelection" :focus="focusActif" />
        </div>

        <p v-if="!deptsSelection.length" class="lead" style="margin-top:1rem">
            La carte affiche la France entière. Choisissez une région ou un département
            ci-dessus pour afficher les zonages : ZNIEFF I et II, Natura 2000, aires
            protégées. Chaque périmètre de zonage est cliquable et renvoie vers sa fiche.
        </p>

        <p v-if="focusActif" class="hint">
            <Link v-if="focusActif.famille === 'commune'" :href="route('commune.show', focusActif.cle)">← Fiche de la commune</Link>
            <Link v-else :href="route('znieff.show', focusActif.cle)">← Fiche du zonage</Link>
        </p>
        <p class="attribution">
            Périmètres : INPN (MNHN) — conditions de réutilisation INPN, jamais LO 2.0.
            Contours communaux : AdminExpress (IGN). Petites zones (moins d'un hectare) :
            rendues par un point, surface affichée sur leur fiche.
        </p>

        <template v-if="pilier">
            <h2>Combien de ZNIEFF en France ?</h2>
            <div class="stat-grid">
                <div class="stat"><div class="num">{{ nombre(chiffres.znieff) }}</div><div class="lab">ZNIEFF au total (types I et II)</div></div>
                <div class="stat"><div class="num">{{ nombre(chiffres.znieff_type1) }}</div><div class="lab">ZNIEFF de type I</div></div>
                <div class="stat"><div class="num">{{ nombre(chiffres.znieff_type2) }}</div><div class="lab">ZNIEFF de type II</div></div>
            </div>
            <p>
                Chiffres de la base officielle INPN rediffusée par le portail — référentiel ZNIEFF
                {{ versionZnieff }} — mis à jour à chaque import. Les versions et dates d'import de
                tous les référentiels sont affichées en pied de page de chaque page du site.
            </p>

            <h2>ZNIEFF, Natura 2000, aires protégées : quelles différences ?</h2>
            <table>
                <thead>
                    <tr><th>Outil</th><th>Ce que c'est</th><th>Page</th></tr>
                </thead>
                <tbody>
                    <tr>
                        <td><strong>ZNIEFF</strong></td>
                        <td>Inventaire de connaissance scientifique du patrimoine naturel — pas de protection réglementaire en soi.</td>
                        <td><Link :href="route('znieff.index')">Liste des ZNIEFF</Link></td>
                    </tr>
                    <tr>
                        <td><strong>Natura 2000</strong></td>
                        <td>Réseau européen de sites désignés au titre des directives « Habitats » et « Oiseaux », avec des obligations de conservation.</td>
                        <td><Link :href="route('natura.index')">Sites Natura 2000</Link></td>
                    </tr>
                    <tr>
                        <td><strong>Aires protégées</strong></td>
                        <td>Protections réglementaires nationales : réserves naturelles, arrêtés de protection de biotope, parcs, sites classés…</td>
                        <td><Link :href="route('ap.index')">Aires protégées</Link></td>
                    </tr>
                </tbody>
            </table>

            <h2>Explorer les ZNIEFF par département</h2>
            <p>
                Chaque département présent dans la base a sa page de liste des ZNIEFF (avec
                exports CSV/GeoJSON). Les régions n'ont pas de page dédiée sur le portail :
                le sélecteur ci-dessus permet de cadrer la carte sur une région entière.
            </p>
            <div v-for="g in groupesLiens" :key="g.code">
                <h3>{{ g.nom }}</h3>
                <ul class="grille-territoires">
                    <li v-for="d in g.departements" :key="d.code">
                        <Link :href="d.url">{{ d.code }} — {{ d.nom }}</Link>
                    </li>
                </ul>
            </div>

            <h2>Télécharger les données et réutiliser la carte</h2>
            <p>
                Les zonages affichés sur la carte se téléchargent : exports CSV et GeoJSON depuis
                les listes (ZNIEFF, Natura 2000, aires protégées) et depuis la page
                <Link :href="route('donnees.index')">Données &amp; méthodologie</Link>, qui détaille
                les sources, les versions et les limites ; l'<Link :href="route('api-publique')">API publique v1</Link>
                expose les mêmes données en JSON. Pour croiser ces zonages avec les démarches ABC
                des communes, rendez-vous sur
                <a href="https://observatoire-abc.fr/" target="_blank" rel="noopener">Atlas de la biodiversité communale</a>.
            </p>
            <p>
                Les données ZNIEFF, Natura 2000, aires protégées, espèces et habitats sont rediffusées
                telles quelles sous les
                <a href="https://inpn.mnhn.fr/legal" target="_blank" rel="noopener">licences de l'INPN ↗</a>,
                avec attribution MNHN et version de la base affichées sur chaque fiche et chaque export —
                jamais sous Licence Ouverte 2.0 pour ces données. Les exports CSV et GeoJSON du portail
                suivent ces mêmes conditions.
            </p>

            <h2>Questions fréquentes</h2>
            <div v-for="f in faq" :key="f.q" class="faq-bloc">
                <h3>{{ f.q }}</h3>
                <p>{{ f.r }}</p>
            </div>
        </template>
    </Layout>
</template>
