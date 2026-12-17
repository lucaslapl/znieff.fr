<script setup>
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
// route() dans un <script setup> : import explicite depuis le package Ziggy
// (ZiggyVue n'injecte route() que dans les templates) + config passée depuis
// la prop partagée « ziggy » — sinon « route is not defined ».
import { route as ziggyRoute } from '../../../../vendor/tightenco/ziggy';
import Layout from '../../Components/Layout.vue';

/**
 * Formulaire d'avis public (/avis) — suggestion, bug, donnée à signaler…
 * L'avis peut être ANONYME : aucun nom demandé, l'e-mail est facultatif
 * et ne sert que si l'utilisateur souhaite recevoir une réponse. Le
 * message est transmis par courriel à l'éditeur, rien n'est conservé
 * en base (RGPD : consentement explicite requis, honeypot anti-spam,
 * voir la politique de confidentialité). La confirmation arrive en flash.
 */
const props = defineProps({
    meta: { type: Object, required: true },
    typesAvis: { type: Array, required: true },
});

const page = usePage();
const confirmation = computed(() => page.props.flash?.avis ?? null);
const erreurEnvoi = computed(() => page.props.flash?.erreur ?? null);

const libellesTypes = {
    suggestion: 'Suggestion d\'amélioration',
    bug: 'Bug / problème technique',
    donnee: 'Donnée à signaler (erreur, information manquante…)',
    autre: 'Autre',
};

const form = useForm({
    type: 'suggestion',
    message: '',
    email: '',
    consentement: false,
    // Honeypot : champ « société » invisible, jamais rempli par un humain.
    societe: '',
});

const envoyer = () => {
    form.post(ziggyRoute('avis.store', undefined, false, page.props.ziggy), {
        preserveScroll: true,
    });
};
</script>

<template>
    <Layout :titre="meta.title">
        <p class="breadcrumb"><Link href="/">Accueil</Link> › Donnez votre avis</p>
        <h1>Donnez votre avis</h1>
        <p class="lead">
            Une idée pour améliorer le portail, un bug, une donnée qui semble incorrecte ?
            Votre avis est transmis directement à l'éditeur du site.
            <strong>Il peut rester anonyme</strong> : aucun nom n'est demandé et l'adresse
            e-mail est facultative (elle ne servira que si vous souhaitez une réponse).
        </p>

        <div v-if="confirmation" class="plate confirmation" role="status">
            <p>{{ confirmation }}</p>
        </div>

        <div v-if="erreurEnvoi" class="plate erreur-envoi" role="alert">
            <p>{{ erreurEnvoi }}</p>
        </div>

        <div class="plate">
            <form class="form-contact" novalidate @submit.prevent="envoyer">
                <div class="champ">
                    <label for="avis-type">Type d'avis</label>
                    <select id="avis-type" v-model="form.type" name="type" required>
                        <option v-for="t in typesAvis" :key="t" :value="t">{{ libellesTypes[t] ?? t }}</option>
                    </select>
                    <p v-if="form.errors.type" class="erreur">{{ form.errors.type }}</p>
                </div>

                <div class="champ">
                    <label for="avis-message">Votre avis</label>
                    <textarea id="avis-message" v-model="form.message" name="message" rows="8" required :maxlength="5000"></textarea>
                    <p v-if="form.errors.message" class="erreur">{{ form.errors.message }}</p>
                </div>

                <div class="champ">
                    <label for="avis-email">Adresse e-mail <small>(facultative — uniquement si vous souhaitez une réponse ; laissez vide pour rester anonyme)</small></label>
                    <input id="avis-email" v-model="form.email" type="email" name="email" autocomplete="email" maxlength="255">
                    <p v-if="form.errors.email" class="erreur">{{ form.errors.email }}</p>
                </div>

                <!-- Honeypot anti-spam : invisible pour un humain, rempli par les bots. -->
                <div class="champ honeypot" aria-hidden="true">
                    <label for="avis-societe">Société</label>
                    <input id="avis-societe" v-model="form.societe" type="text" name="societe" tabindex="-1" autocomplete="off">
                </div>

                <div class="champ consentement">
                    <label>
                        <input v-model="form.consentement" type="checkbox" name="consentement" required>
                        <span>
                            J'accepte que les informations de ce formulaire (type d'avis, message, adresse e-mail
                            si renseignée) soient transmises par courriel à l'éditeur du site, uniquement pour
                            traiter mon avis. Elles ne sont <strong>pas enregistrées</strong> par le site et ne
                            servent à aucune autre fin. <em>(Cf. <Link :href="route('legal.confidentialite')">politique de confidentialité</Link>.)</em>
                        </span>
                    </label>
                    <p v-if="form.errors.consentement" class="erreur">{{ form.errors.consentement }}</p>
                </div>

                <p v-if="form.errors.societe" class="erreur">{{ form.errors.societe }}</p>

                <button type="submit" class="btn" :disabled="form.processing">
                    {{ form.processing ? 'Envoi en cours…' : 'Envoyer mon avis' }}
                </button>
            </form>
        </div>
    </Layout>
</template>
