<script setup>
import { computed } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import Layout from '../Components/Layout.vue';

// Page d'erreur personnalisée (403, 404, 419, 429, 500, 503), rendue côté
// serveur par bootstrap/app.php avec `status` et l'URL demandée. Les
// 404 sont contextualisées selon la famille de la fiche visée. Le 503
// couvre le mode maintenance (php artisan down pendant un déploiement).

const props = defineProps({
    status: { type: Number, default: 404 },
    url: { type: String, default: '' },
});

// Icônes SVG inline (stroke), inspirées de Feather — le portail
// n'embarque pas de police d'icônes.
const icons = {
    recherche: '<circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/>',
    cadenas: '<rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
    horloge: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 3"/>',
    fleches: '<path d="M21 12a9 9 0 1 1-2.64-6.36"/><path d="M21 3v6h-6"/>',
    alerte: '<circle cx="12" cy="12" r="9"/><path d="M12 8v5"/><path d="M12 16.5h.01"/>',
    outil: '<path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/>',
    triangle: '<path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4"/><path d="M12 17h.01"/>',
};

const base = {
    403: {
        icon: icons.cadenas,
        title: 'Accès refusé',
        message: 'Cette page n\'est pas accessible publiquement ou a été retirée.',
    },
    404: {
        icon: icons.recherche,
        title: 'Page introuvable',
        message: 'La page que vous cherchez n\'existe pas ou a été déplacée.',
    },
    419: {
        icon: icons.fleches,
        title: 'Session expirée',
        message: 'Votre session a expiré depuis trop longtemps. Rechargez la page pour continuer.',
    },
    429: {
        icon: icons.horloge,
        title: 'Trop de requêtes',
        message: 'Vous avez effectué un trop grand nombre de requêtes. Patientez un instant avant de réessayer.',
    },
    500: {
        icon: icons.alerte,
        title: 'Erreur inattendue',
        message: 'Une erreur inattendue est survenue de notre côté. Réessayez dans un instant.',
    },
    503: {
        icon: icons.outil,
        title: 'Maintenance en cours',
        message: 'Le portail est momentanément indisponible pour cause de maintenance (déploiement d\'une mise à jour). Merci de réessayer dans quelques instants.',
    },
};

// L'URL reçue est absolue ($request->url()) : on ne garde que le chemin.
const path = computed(() => {
    try {
        return new URL(props.url, 'https://znieff.fr').pathname;
    } catch {
        return props.url;
    }
});

// Messages 404 contextualisés selon la famille de l'URL demandée.
const contextes404 = [
    {
        prefix: '/carte/',
        message: 'Ce cadrage de carte n\'existe pas : le zonage ou la commune demandé(e) est introuvable.',
        primary: { label: 'Ouvrir la carte', href: '/carte' },
    },
    {
        prefix: '/commune/',
        message: 'Cette commune n\'existe pas ou n\'est pas couverte par le portail.',
        primary: { label: 'Explorer les communes', href: '/communes' },
    },
    {
        prefix: '/znieff/',
        message: 'Cette ZNIEFF n\'existe pas, a été retirée de l\'inventaire ou sa fiche n\'est pas disponible.',
        primary: { label: 'Voir les ZNIEFF', href: '/znieff' },
    },
    {
        prefix: '/natura/',
        message: 'Ce site Natura 2000 n\'existe pas ou son document n\'est pas disponible.',
        primary: { label: 'Voir les sites Natura 2000', href: '/natura' },
    },
    {
        prefix: '/ap/',
        message: 'Cette aire protégée n\'existe pas ou n\'est pas diffusée sur le portail.',
        primary: { label: 'Voir les aires protégées', href: '/ap' },
    },
    {
        prefix: '/espece/',
        message: 'Aucune fiche espèce publique ne correspond à cette adresse.',
        primary: { label: 'Voir les espèces', href: '/especes' },
    },
    {
        prefix: '/geologie/',
        message: 'Ce site du patrimoine géologique n\'existe pas sur le portail.',
        primary: { label: 'Voir le patrimoine géologique', href: '/geologie' },
    },
    {
        prefix: '/habitat/',
        message: 'Cet habitat n\'existe pas ou n\'est pas diffusé sur le portail.',
        primary: { label: 'Voir les habitats', href: '/habitats' },
    },
];

const content = computed(() => {
    const generic = base[props.status] ?? {
        icon: icons.triangle,
        title: 'Une erreur est survenue',
        message: 'Une erreur inattendue est survenue. Réessayez dans un instant.',
    };

    if (props.status !== 404) {
        // 419, 500 et 503 : pas de lien de navigation (la cible serait
        // indisponible aussi), mais un rechargement de la page.
        const primary = [419, 500, 503].includes(props.status)
            ? null
            : { label: 'Retour à l\'accueil', href: '/' };
        return { ...generic, primary };
    }

    const contexte = contextes404.find((c) => path.value.startsWith(c.prefix));
    return {
        ...base[404],
        message: contexte?.message ?? base[404].message,
        primary: contexte?.primary ?? { label: 'Retour à l\'accueil', href: '/' },
    };
});

const secondary = computed(() => {
    switch (props.status) {
        case 503:
            // Pendant une maintenance, toutes les pages répondent 503 :
            // aucun lien de navigation, seulement recharger + contact.
            return null;
        case 403:
            return { label: 'Voir la carte', href: '/carte' };
        case 404:
            return content.value.primary?.href === '/carte'
                ? { label: 'Retour à l\'accueil', href: '/' }
                : { label: 'Voir la carte', href: '/carte' };
        default:
            return { label: 'Retour à l\'accueil', href: '/' };
    }
});
</script>

<template>
    <Layout :titre="content.title">
        <Head>
            <meta name="robots" content="noindex" />
        </Head>
        <div class="page-erreur">
            <p class="code">{{ status }}</p>
            <p class="icone" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" v-html="content.icon"></svg>
            </p>
            <h1>{{ content.title }}</h1>
            <p class="lead message">{{ content.message }}</p>
            <div class="actions">
                <Link v-if="content.primary" :href="content.primary.href" class="btn">
                    {{ content.primary.label }}
                </Link>
                <a v-else :href="url || '/'" class="btn">Recharger la page</a>
                <Link v-if="secondary" :href="secondary.href" class="btn ghost">
                    {{ secondary.label }}
                </Link>
            </div>
            <p class="contact">
                <Link href="/contact">Un problème persiste ? Contactez-nous</Link>
            </p>
        </div>
    </Layout>
</template>
