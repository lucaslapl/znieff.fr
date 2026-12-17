<script setup>
import { Link } from '@inertiajs/vue3';
import Layout from '../../Components/Layout.vue';

/**
 * Politique de confidentialité — sur le modèle de l'Observatoire des
 * ABC, adapté à un portail en lecture seule : aucune donnée personnelle
 * collectée à la consultation (pas de compte). Seul le formulaire de
 * contact et le formulaire d'avis (/avis, anonymat possible) échangent
 * des données, sur consentement explicite, sans rien conserver en base.
 */
const props = defineProps({
    meta: { type: Object, required: true },
});
</script>

<template>
    <Layout :titre="meta.title">
                <p class="breadcrumb"><Link href="/">Accueil</Link> › Politique de confidentialité</p>
        <h1>Politique de confidentialité</h1>

        <h2>Ce que nous collectons</h2>
        <div class="plate">
            <p>
                Le Portail ZNIEFF est un site en lecture seule : la consultation des fiches,
                des listes et de la carte ne nécessite <strong>aucune donnée personnelle</strong>.
                Il n'y a ni compte membre, ni espace de contribution : rien n'est demandé,
                rien n'est enregistré à votre sujet lors de la navigation.
            </p>
            <p>
                Seuls le <strong><Link :href="route('contact.index')">formulaire de contact</Link></strong>
                et le <strong><Link :href="route('avis.index')">formulaire d'avis</Link></strong>
                impliquent un échange de données personnelles :
            </p>
            <ul style="margin-left:1.2rem">
                <li><strong>Quelles données :</strong> pour le contact, votre nom, votre adresse e-mail, l'objet et le contenu de votre message ; pour l'avis, le type et le contenu de votre avis, plus votre adresse e-mail <em>uniquement si vous la renseignez</em> (l'avis peut être anonyme) ;</li>
                <li><strong>Pourquoi (finalité) :</strong> transmettre votre message ou votre avis à l'éditeur du site par courriel et, le cas échéant, vous permettre d'obtenir une réponse ;</li>
                <li><strong>Base légale :</strong> votre <strong>consentement explicite</strong> (case cochée obligatoire avant l'envoi) — art. 6.1.a du RGPD ;</li>
                <li><strong>Conservation :</strong> <strong>aucune</strong> — le site ne stocke rien en base ; le message transite uniquement par courriel et est conservé dans la boîte de réception de l'éditeur le temps de son traitement ;</li>
                <li><strong>Destinataires :</strong> l'éditeur du site uniquement (aucun tiers, aucun transfert hors UE).</li>
            </ul>
        </div>

        <h2>Cookies &amp; mesure d'audience</h2>
        <div class="plate">
            <p>
                Ce site utilise une mesure d'audience anonyme (<strong>Matomo, auto-hébergé</strong>) :
                statistiques de fréquentation agrégées, aucune donnée transmise à un tiers, ni revente
                ni recoupement. Au titre de l'exemption dédiée à la mesure d'audience (RGPD), elle est
                active par défaut — vous pouvez vous y opposer à tout moment depuis les réglages de
                votre navigateur (suppression des cookies et/ou bloqueur de traceurs).
            </p>
            <p>
                Par ailleurs, deux cookies techniques strictement nécessaires au fonctionnement du
                site sont posés, sans consentement préalable au sens des textes sur les cookies :
            </p>
            <ul style="margin-left:1.2rem">
                <li>
                    le <strong>cookie de session</strong> : il identifie votre session de navigation.
                    Il expire après une période d'inactivité et à la fermeture du navigateur ;
                </li>
                <li>
                    le <strong>cookie de protection CSRF</strong> (<code>XSRF-TOKEN</code>) : il protège
                    les requêtes du site contre les attaques par falsification. Vous pouvez le supprimer
                    à tout moment depuis votre navigateur.
                </li>
            </ul>
            <p>
                Ces cookies ne servent à aucune mesure d'audience ni à aucun partage avec des tiers.
                Aucun traceur publicitaire n'est déposé.
            </p>
        </div>

        <h2>Conservation des données</h2>
        <div class="plate">
            <p>
                Hors formulaires de contact et d'avis (voir ci-dessus : aucune conservation par le site), aucune
                donnée personnelle n'est collectée, donc aucune conservation de donnée personnelle
                n'a lieu. Les statistiques de fréquentation agrégées et anonymes (Matomo autohébergé)
                sont conservées sur le serveur du site uniquement.
            </p>
        </div>

        <h2>Vos droits</h2>
        <div class="plate">
            <p>
                Vous disposez d'un droit d'accès, de rectification, de suppression et d'opposition
                concernant les données vous concernant. Pour l'exercer, utilisez le
                <Link :href="route('contact.index')">formulaire de contact</Link> en précisant
                « Exercer mes droits RGPD » en objet.
                Vous pouvez également introduire une réclamation auprès de la
                CNIL (<a href="https://www.cnil.fr" target="_blank" rel="noopener">cnil.fr</a>).
            </p>
        </div>

        <p class="attribution">
            Voir aussi : <Link :href="route('legal.mentions')">Mentions légales</Link> ·
            <Link :href="route('donnees.index')">Données &amp; méthodologie</Link>.
        </p>
    </Layout>
</template>
