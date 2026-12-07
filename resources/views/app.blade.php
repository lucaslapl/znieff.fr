<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        {{-- Logo officiel (public/logo.svg) : favicon SVG moderne + PNG de repli,
             apple-touch-icon pour iOS (fond plein, iOS applique son arrondi). --}}
        <link rel="icon" type="image/svg+xml" href="{{ asset('logo.svg') }}">
        <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('images/favicon-32.png') }}">
        <link rel="apple-touch-icon" sizes="180x180" href="{{ asset('images/icon-180.png') }}">
        {{-- Open Graph / Twitter : image 1200x630 pré-rendue depuis public/images/og.svg
             (les crawlers ne lisent pas le SVG pour og:image). URL absolue via asset(). --}}
        <meta property="og:type" content="website">
        <meta property="og:site_name" content="Portail ZNIEFF">
        <meta property="og:title" content="Portail ZNIEFF — patrimoine naturel des communes de France">
        <meta property="og:description" content="ZNIEFF, Natura 2000 et aires protégées réorganisées par commune, sur toute la France. Données INPN · MNHN.">
        <meta property="og:image" content="{{ asset('images/og.png') }}">
        <meta property="og:image:width" content="1200">
        <meta property="og:image:height" content="630">
        <meta property="og:url" content="{{ url('/') }}">
        <meta name="twitter:card" content="summary_large_image">
        <meta name="twitter:image" content="{{ asset('images/og.png') }}">
        {{-- Rendu serveur d'abord : le <title>, la description et le canonical
             portés par la page viennent du SSR (@inertiaHead) — les moteurs
             lisent le premier <title>, le fallback « title inertia » ne
             paraît que si le SSR est éteint ou indisponible. --}}
        @inertiaHead
        <title inertia>{{ config('app.name') }}</title>
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        {{-- Routes nommées Ziggy : plus de script @routes en inline — la
             configuration est partagée par le middleware (prop « ziggy »)
             et passée à ZiggyVue au client comme au rendu serveur (SSR),
             un seul exemplaire des routes, fonctionnement identique. --}}
        {{-- Attribution des données sur chaque page (INPN · MNHN, IGN, INSEE). --}}
        <meta name="author" content="Portail ZNIEFF — données INPN/MNHN, IGN, INSEE">
    </head>
    <body class="antialiased">
        @inertia
    </body>
</html>
