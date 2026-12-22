<script setup>
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import Layout from '../../Components/Layout.vue';

/**
 * Données & méthodologie — sources et versions des référentiels
 * (props partagées site.referentiels : version, date d'import, nombre
 * d'entités), limites du portail et conditions de réutilisation INPN.
 */
const page = usePage();

const props = defineProps({
    meta: { type: Object, required: true },
});

const versions = computed(() => page.props.site?.referentiels ?? {});

// Libellés et producteurs des jeux de données (clés de config
// portail.inpn.versions).
const libelles = {
    znieff: 'Inventaire ZNIEFF (types I et II)',
    natura: 'Sites Natura 2000',
    aires: 'Aires protégées (catalogue APA)',
    adminexpress: 'Contours et superficies des communes (AdminExpress)',
    taxref: 'Référentiel taxonomique TAXREF',
    sensibilite: 'Niveaux de sensibilité des espèces (SINP)',
    bdc: 'Statuts de conservation (BDC)',
    inpg: 'Patrimoine géologique (INPG)',
    pdf: 'Fiches ZNIEFF (PDF)',
    docob: 'DOCOB des sites Natura 2000 (PDF)',
    habref: 'Référentiel des habitats HABREF',
    organismes: 'Organismes adhérents au SINP',
};

const producteurs = {
    znieff: 'INPN · MNHN',
    natura: 'INPN · MNHN',
    aires: 'MNHN',
    adminexpress: 'IGN',
    taxref: 'MNHN',
    sensibilite: 'SINP · MNHN',
    bdc: 'MNHN',
    inpg: 'MNHN',
    pdf: 'INPN',
    docob: 'INPN · MNHN',
    habref: 'MNHN',
    organismes: 'INPN',
};

const sources = computed(() => Object.entries(versions.value).map(([cle, v]) => ({
    cle,
    libelle: libelles[cle] ?? cle,
    producteur: producteurs[cle] ?? 'INPN · MNHN',
    version: v.version,
    importeLe: v.importe_le,
    nbEntites: v.nb_entites,
})));
</script>

<template>
    <Layout :titre="meta.title">
                <p class="breadcrumb"><Link href="/">Accueil</Link> › Données &amp; méthodologie</p>
        <h1>Données &amp; méthodologie</h1>
        <p class="lead">
            Faits bruts sourcés, jamais d'indicateur composite : chaque donnée affichée
            provient d'un registre public dont la version est indiquée ci-dessous.
        </p>

        <h2>Sources et versions</h2>
        <div class="plate">
            <table>
                <thead>
                    <tr><th>Jeu de données</th><th>Producteur</th><th>Version</th></tr>
                </thead>
                <tbody>
                    <tr v-for="s in sources" :key="s.cle">
                        <td><strong>{{ s.libelle }}</strong></td>
                        <td>{{ s.producteur }}</td>
                        <td>
                            {{ s.version }}<template v-if="s.importeLe"> — importé le {{ s.importeLe }}</template
                            ><template v-if="s.nbEntites"><br />{{ s.nbEntites.toLocaleString('fr-FR') }} entités</template>
                        </td>
                    </tr>
                    <tr>
                        <td><strong>Code officiel géographique (communes, départements)</strong></td>
                        <td>INSEE</td>
                        <td>mis à jour annuellement</td>
                    </tr>
                    <tr>
                        <td><strong>Codes postaux</strong></td>
                        <td>geo.api.gouv.fr</td>
                        <td>—</td>
                    </tr>
                    <tr>
                        <td><strong>Organismes producteurs du SINP</strong></td>
                        <td>INPN</td>
                        <td><Link :href="route('organismes.index')">liste des organismes ↗</Link></td>
                    </tr>
                </tbody>
            </table>
        </div>

        <h2>Ce que le portail ne fait pas</h2>
        <div class="plate">
            <ul style="margin-left:1.2rem">
                <li>Aucun indicateur composite, aucun « score » environnemental de commune : uniquement des faits bruts sourcés.</li>
                <li>
                    Aucune localisation précise d'espèce sensible : les espèces confidentielles ne sont
                    jamais affichées ni comptées (filtre posé côté requête, pas côté affichage).
                </li>
                <li>
                    Aucune géométrie en production : les intersections commune ↔ zonages sont précalculées
                    à l'import en local (CRS local adapté). L'écart entre surfaces croisées et superficies
                    officielles, constaté à −0,3 % / −0,7 % sur le secteur test, est affiché « ≈ ± 1 % ».
                </li>
            </ul>
        </div>

        <h2>Réutilisation des données</h2>
        <div class="plate">
            <p>
                Les données ZNIEFF, Natura 2000, aires protégées, espèces et habitats sont rediffusées
                telles quelles sous les
                <a href="https://inpn.mnhn.fr/legal" target="_blank" rel="noopener">licences de l'INPN ↗</a>,
                avec attribution MNHN et version de la base affichées sur chaque fiche et chaque export —
                jamais sous Licence Ouverte 2.0 pour ces données. Les exports CSV et GeoJSON du portail
                suivent ces mêmes conditions.
            </p>
            <p>
                Les documents INPN servis en local — fiches PDF des ZNIEFF et DOCOB des sites
                Natura 2000 — le sont hors de <code>public/</code> via des routes dédiées.
                Les DOCOB, documents publics, sont servis dès qu'ils sont disponibles localement ;
                les fiches PDF des zones à espèces sensibles ne sont pas diffusées (demande au
                SINP régional / DREAL).
            </p>
        </div>

        <h2>Fonctionnement technique</h2>
        <div class="plate">
            <ul style="margin-left:1.2rem">
                <li>
                    Import des sources INPN en local (shapefiles / GeoPackage → PostGIS, croisements dans
                    le CRS local adapté), puis export en SQL portable et en GeoJSON statiques : la production
                    (MySQL mutualisé, sans extension spatiale) ne contient que des attributs et des
                    périmètres précalculés servis depuis <code>public/geo</code>.
                </li>
                <li>
                    Affichage cartographique : Leaflet, fonds au choix OpenStreetMap ou Plan IGN v2
                    (WMTS libres de la Géoplateforme, sans clé).
                </li>
                <li>
                    Listes paginées côté serveur ; sitemap exhaustif (toutes les fiches, toutes les
                    communes) ; audience anonyme (Matomo autohébergé), aucun traceur publicitaire.
                </li>
            </ul>
        </div>

        <p class="attribution">
            Données : INPN · MNHN (conditions de réutilisation INPN, jamais LO 2.0 pour ces données).
            Référentiels : IGN, INSEE, geo.api.gouv.fr.
        </p>
    </Layout>
</template>
