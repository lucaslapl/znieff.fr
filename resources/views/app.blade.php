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
             (les crawlers ne lisent pas le SVG pour og:image). URL absolue via asset().
             og:title / og:description / og:url sont posés par page (Layout Inertia) :
             pas de valeurs statiques ici, sinon elles écraseraient celles des fiches. --}}
        <meta property="og:type" content="website">
        <meta property="og:site_name" content="Portail ZNIEFF">
        <meta property="og:image" content="{{ asset('images/og.png') }}">
        <meta property="og:image:width" content="1200">
        <meta property="og:image:height" content="630">
        <meta name="twitter:card" content="summary_large_image">
        <meta name="twitter:image" content="{{ asset('images/og.png') }}">
        {{-- Rendu serveur d'abord : le <title>, la description et le canonical
             portés par la page viennent du SSR (@inertiaHead). Le fallback
             ci-dessous n'est émis QUE si le SSR n'a rendu aucun head (SSR
             désactivé ou service indisponible) : sinon le HTML contiendrait
             DEUX balises <title> — celle du head SSR puis ce fallback — et
             les moteurs lisant la première, le title de la page serait
             ignoré. Côté client, Inertia gère les éléments portant
             l'attribut « inertia » (navigation sans rechargement). --}}
        @inertiaHead
        @if (empty($__inertiaSsrResponse) || trim((string) $__inertiaSsrResponse->head) === '')
            <title inertia>{{ config('app.name') }}</title>
        @endif
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        {{-- Routes nommées Ziggy : plus de script @routes en inline — la
             configuration est partagée par le middleware (prop « ziggy »)
             et passée à ZiggyVue au client comme au rendu serveur (SSR),
             un seul exemplaire des routes, fonctionnement identique. --}}
        {{-- Attribution des données sur chaque page (INPN · MNHN, IGN, INSEE). --}}
        <meta name="author" content="Portail ZNIEFF — données INPN/MNHN, IGN, INSEE">
        {{-- Matomo (suivi d'audience) : chargement asynchrone, présent sur toutes les pages. --}}
        <!-- Matomo -->
        <script>
          var _paq = window._paq = window._paq || [];
          /* tracker methods like "setCustomDimension" should be called before "trackPageView" */
          _paq.push(['trackPageView']);
          _paq.push(['enableLinkTracking']);
          (function() {
            var u="https://matomo.lucaslaplanche.fr/";
            _paq.push(['setTrackerUrl', u+'matomo.php']);
            _paq.push(['setSiteId', '6']);
            var d=document, g=d.createElement('script'), s=d.getElementsByTagName('script')[0];
            g.async=true; g.src=u+'matomo.js'; s.parentNode.insertBefore(g,s);
          })();
        </script>
        <!-- End Matomo Code -->
    </head>
    <body class="antialiased">
        @inertia
    </body>
</html>
