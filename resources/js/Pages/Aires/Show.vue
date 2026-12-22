<script setup>
import { Link } from '@inertiajs/vue3';
import Layout from '../../Components/Layout.vue';
import BadgeFamille from '../../Components/BadgeFamille.vue';
import ListePager from '../../Components/ListePager.vue';
import MiniCarte from '../../Components/MiniCarte.vue';

const props = defineProps({
    meta: { type: Object, required: true },
    aire: { type: Object, required: true },
    chapeauFaits: { type: Array, required: true }, // faits du chapeau, affichés en liste
    communes: { type: Array, required: true },
    nbCommunes: { type: Number, required: true },
    pagination: { type: Object, required: true }, // pagination serveur de la liste des communes
    zonages: { type: Array, required: true }, // ZNIEFF recoupant l'aire, paginées serveur
    nbZonages: { type: Number, required: true },
    paginationZonages: { type: Object, required: true },
    habitats: { type: Array, required: true }, // habitats FSD des sites Natura 2000 recoupant l'aire, paginés serveur
    nbHabitats: { type: Number, required: true },
    paginationHabitats: { type: Object, required: true },
    naturaSites: { type: Array, required: true }, // sites Natura 2000 recoupant l'aire, paginés serveur, avec visibilité DOCOB
    nbNatura: { type: Number, required: true },
    paginationNatura: { type: Object, required: true }, // ?page_natura=
});
</script>

<template>
    <Layout :titre="meta.title">
        
        <div class="fiche-avec-carte">
            <div class="fiche-info">
                <h1>{{ aire.nom }}</h1>
                <p>
                    <BadgeFamille classe="ap" :label="aire.type_nom" />
                    <span class="hint">{{ aire.id }}</span>
                </p>
                <div class="chapeau">
                    <ul>
                        <li v-for="(fait, i) in chapeauFaits" :key="i">{{ fait }}</li>
                    </ul>
                </div>
                <div class="plate">
                    <h2 style="border:none; margin-top:0">Caractéristiques</h2>
                    <dl class="kv">
                        <dt>Type de désignation</dt><dd>{{ aire.type_nom }}</dd>
                        <dt>Acte de classement</dt><dd>{{ aire.acte ?? '—' }}</dd>
                        <dt>Gestionnaire</dt><dd>{{ aire.gestionnaire ?? '—' }}</dd>
                        <dt>Superficie</dt>
                        <dd>
                            {{ aire.superficie_ha }}
                            <small v-if="aire.superficie_ref_ha">(référence INPN : {{ aire.superficie_ref_ha }} — écart ≈ ± 1 %)</small>
                        </dd>
                        <dt>Précision</dt><dd>saisie fine — périmètre précalculé à ~5 m à l'import</dd>
                        <dt>Création / signature</dt><dd>{{ aire.date_crea_sign }}</dd>
                        <dt>Dernière modification géométrique</dt><dd>{{ aire.date_modif_geo }}</dd>
                        <dt>Document de gestion</dt><dd>{{ aire.doc_gestion ? 'Oui (voir fiche INPN)' : '—' }}</dd>
                        <dt>Fiche INPN</dt>
                        <dd><a :href="aire.url_inpn" target="_blank" rel="noopener">Consulter la fiche INPN ↗</a></dd>
                    </dl>
                </div>
            </div>
            <aside class="fiche-carte">
                <MiniCarte :couches="[{ url: aire.geojson, famille: 'ap', href: route('ap.show', aire.id), label: aire.nom }]" :hauteur="320" />
                <p class="hint">Géométrie de saisie fine (périmètre précalculé à ~5 m à l'import).</p>
            </aside>
        </div>


        <h2>Communes concernées</h2>
        <p class="lead">{{ nbCommunes }} commune{{ nbCommunes > 1 ? 's' : '' }} intersectée{{ nbCommunes > 1 ? 's' : '' }} par le périmètre de l'aire protégée.</p>
        <div v-if="communes.length > 0" class="plate">
            <table>
                <thead>
                    <tr><th>Commune</th><th>Superficie concernée</th><th>Part de l'aire protégée</th><th>Territoire communal couvert</th></tr>
                </thead>
                <tbody>
                    <tr v-for="c in communes" :key="c.slug">
                        <td><Link :href="route('commune.show', c.slug)">{{ c.nom }}</Link> <small>({{ c.dept }})</small></td>
                        <td>{{ c.surface_ha }}</td>
                        <td>{{ c.part_zonage }}</td>
                        <td><strong>{{ c.part_commune }}</strong></td>
                    </tr>
                </tbody>
            </table>
            <ListePager :pagination="pagination" :only="['communes', 'pagination']" />
            <p class="hint">
                Surfaces d'intersection précalculées (géométrie INPN × contours communaux IGN,
                CRS local adapté), écart de mesure ≈ ± 1 %.
            </p>
        </div>

        <h2>Habitats et enjeux</h2>
        <p class="lead">
            À la différence des ZNIEFF (inventaire scientifique), une aire protégée est un zonage
            juridique : ses propres habitats et enjeux figurent sur la
            <a :href="aire.url_inpn" target="_blank" rel="noopener">fiche INPN ↗</a>.
            Ci-dessous, les faits bruts déjà recensés dans les zonages qui recoupent l'aire
            (croisements précalculés à l'import) : habitats d'intérêt communautaire des sites
            Natura 2000 et zonages ZNIEFF.
        </p>

        <h3>Habitats d'intérêt communautaire recensés ({{ nbHabitats }})</h3>
        <p class="hint">Formulaires standard de données (FSD) INPN des sites Natura 2000 recoupant l'aire protégée.</p>
        <div v-if="habitats.length > 0" class="plate">
            <table>
                <thead>
                    <tr><th>Code EUR</th><th>Habitat</th><th>Prioritaire</th><th>Sites concernés</th></tr>
                </thead>
                <tbody>
                    <tr v-for="h in habitats" :key="h.cd_ue">
                        <td>
                            <Link v-if="h.cd_hab" :href="`/habitat/${h.cd_hab}`">{{ h.cd_ue }}</Link>
                            <template v-else>{{ h.cd_ue }}</template>
                        </td>
                        <td>
                            <Link v-if="h.cd_hab" :href="`/habitat/${h.cd_hab}`">{{ h.nom ?? '—' }}</Link>
                            <template v-else>{{ h.nom ?? '—' }}</template>
                        </td>
                        <td>{{ h.prioritaire ? 'Oui' : '—' }}</td>
                        <td>{{ h.nb_sites }}</td>
                    </tr>
                </tbody>
            </table>
            <ListePager :pagination="paginationHabitats" :only="['habitats', 'paginationHabitats']" />
        </div>
        <p v-else class="hint">Aucun site Natura 2000 ne recoupe cette aire protégée.</p>

        <h3>Sites Natura 2000 recoupant l'aire ({{ nbNatura }})</h3>
        <div v-if="naturaSites.length > 0" class="plate">
            <table>
                <thead>
                    <tr><th>Site</th><th>Type</th><th>Superficie</th><th>Surface concernée</th><th>Part de l'aire</th><th>Part du site</th><th>DOCOB</th></tr>
                </thead>
                <tbody>
                    <tr v-for="s in naturaSites" :key="s.code">
                        <td><Link :href="route('natura.show', s.code)">{{ s.nom }}</Link> <small>({{ s.code }})</small></td>
                        <td>{{ s.type === 'ZPS' ? 'ZPS' : 'SIC (ZSC)' }}</td>
                        <td>{{ s.superficie_ha ?? '—' }}</td>
                        <td>{{ s.surface_ha }}</td>
                        <td>{{ s.part_ap }}</td>
                        <td>{{ s.part_zonage }}</td>
                        <td>
                            <a v-if="s.docob.present" :href="s.docob.url" target="_blank" rel="noopener">Télécharger ↗</a>
                            <span v-else class="hint">—</span>
                        </td>
                    </tr>
                </tbody>
            </table>
            <ListePager :pagination="paginationNatura" :only="['naturaSites', 'nbNatura', 'paginationNatura']" />
            <p class="hint">
                Surfaces d'intersection précalculées (géométrie INPN × sites Natura 2000,
                CRS local adapté), écart de mesure ≈ ± 1 %. Les DOCOB sont des documents publics
                INPN, servis lorsqu'ils sont disponibles localement.
            </p>
        </div>
        <p v-else class="hint">Aucun site Natura 2000 ne recoupe cette aire protégée.</p>

        <h3>Zonages ZNIEFF recoupant l'aire ({{ nbZonages }})</h3>
        <div v-if="zonages.length > 0" class="plate">
            <table>
                <thead>
                    <tr><th>Zonage</th><th>Type</th><th>Superficie</th><th>Surface concernée</th><th>Part de l'aire</th><th>Part du zonage</th></tr>
                </thead>
                <tbody>
                    <tr v-for="z in zonages" :key="z.id">
                        <td><Link :href="route('znieff.show', z.id)">{{ z.nom }}</Link> <small>({{ z.id }})</small></td>
                        <td>{{ z.famille === 'z1' ? 'ZNIEFF I' : 'ZNIEFF II' }}</td>
                        <td>{{ z.superficie_ha ?? '—' }}</td>
                        <td>{{ z.surface_ha }}</td>
                        <td>{{ z.part_ap }}</td>
                        <td>{{ z.part_zonage }}</td>
                    </tr>
                </tbody>
            </table>
            <ListePager :pagination="paginationZonages" :only="['zonages', 'paginationZonages']" />
            <p class="hint">
                Surfaces d'intersection précalculées (géométrie INPN × zonages ZNIEFF,
                CRS local adapté), écart de mesure ≈ ± 1 %.
            </p>
        </div>
        <p v-else class="hint">Aucune ZNIEFF ne recoupe cette aire protégée.</p>

        <p class="attribution">
            Données aires protégées : INPN · MNHN (inventaire APA) — conditions de réutilisation
            INPN, jamais LO 2.0.
        </p>
    </Layout>
</template>
