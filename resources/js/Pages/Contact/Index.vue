<script setup>
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
// route() dans un <script setup> : import explicite depuis le package Ziggy
// (ZiggyVue n'injecte route() que dans les templates) + config passée depuis
// la prop partagée « ziggy » — sinon « route is not defined ».
import { route as ziggyRoute } from '../../../../vendor/tightenco/ziggy';
import Layout from '../../Components/Layout.vue';

/**
 * Formulaire de contact public — le message est transmis par courriel
 * à l'éditeur, rien n'est conservé en base (RGPD : consentement
 * explicite requis, honeypot anti-spam, voir la politique de
 * confidentialité). La confirmation d'envoi arrive en flash.
 */
const props = defineProps({
    meta: { type: Object, required: true },
});

const page = usePage();
const confirmation = computed(() => page.props.flash?.contact ?? null);
const erreurEnvoi = computed(() => page.props.flash?.erreur ?? null);

const form = useForm({
    nom: '',
    email: '',
    objet: '',
    message: '',
    consentement: false,
    // Honeypot : champ « société » invisible, jamais rempli par un humain.
    societe: '',
});

const envoyer = () => {
    form.post(ziggyRoute('contact.store', undefined, false, page.props.ziggy), {
        preserveScroll: true,
    });
};
</script>

<template>
    <Layout :titre="meta.title">
        <p class="breadcrumb"><Link href="/">Accueil</Link> › Contact</p>
        <h1>Contact</h1>
        <p class="lead">
            Une question sur une fiche, une donnée INPN/MNHN, une erreur, une demande
            relative à vos données personnelles ? Écrivez via ce formulaire : votre
            message arrive directement dans la boîte de l'éditeur.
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
                    <label for="contact-nom">Nom</label>
                    <input id="contact-nom" v-model="form.nom" type="text" name="nom" autocomplete="name" required maxlength="100">
                    <p v-if="form.errors.nom" class="erreur">{{ form.errors.nom }}</p>
                </div>

                <div class="champ">
                    <label for="contact-email">Adresse e-mail <small>(servira uniquement à vous répondre)</small></label>
                    <input id="contact-email" v-model="form.email" type="email" name="email" autocomplete="email" required maxlength="255">
                    <p v-if="form.errors.email" class="erreur">{{ form.errors.email }}</p>
                </div>

                <div class="champ">
                    <label for="contact-objet">Objet</label>
                    <input id="contact-objet" v-model="form.objet" type="text" name="objet" required maxlength="150">
                    <p v-if="form.errors.objet" class="erreur">{{ form.errors.objet }}</p>
                </div>

                <div class="champ">
                    <label for="contact-message">Message</label>
                    <textarea id="contact-message" v-model="form.message" name="message" rows="8" required :maxlength="5000"></textarea>
                    <p v-if="form.errors.message" class="erreur">{{ form.errors.message }}</p>
                </div>

                <!-- Honeypot anti-spam : invisible pour un humain, rempli par les bots. -->
                <div class="champ honeypot" aria-hidden="true">
                    <label for="contact-societe">Société</label>
                    <input id="contact-societe" v-model="form.societe" type="text" name="societe" tabindex="-1" autocomplete="off">
                </div>

                <div class="champ consentement">
                    <label>
                        <input v-model="form.consentement" type="checkbox" name="consentement" required>
                        <span>
                            J'accepte que les informations de ce formulaire (nom, e-mail, message) soient
                            transmises par courriel à l'éditeur du site, uniquement pour traiter ma demande.
                            Elles ne sont <strong>pas enregistrées</strong> par le site et ne servent à aucune
                            autre fin. <em>(Cf. <Link :href="route('legal.confidentialite')">politique de confidentialité</Link>.)</em>
                        </span>
                    </label>
                    <p v-if="form.errors.consentement" class="erreur">{{ form.errors.consentement }}</p>
                </div>

                <p v-if="form.errors.societe" class="erreur">{{ form.errors.societe }}</p>

                <button type="submit" class="btn" :disabled="form.processing">
                    {{ form.processing ? 'Envoi en cours…' : 'Envoyer le message' }}
                </button>
            </form>
        </div>
    </Layout>
</template>
