<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Server Side Rendering (SSR)
    |--------------------------------------------------------------------------
    |
    | INERTIA_SSR_ENABLED=true + serveur node (ssr:watchdog) : les titres,
    | descriptions et canonicals sont rendus côté serveur (SEO). Le port
    | doit être DÉDIÉ par vhost : le 13714 par défaut est partagé par
    | toutes les apps Inertia du serveur mutualisé.
    |
    | node_bin : binaire node absolu quand « node » n'est pas dans le PATH
    | du processus PHP-FPM/cron (hébergement Plesk : /opt/plesk/node/…).
    |
    */

    'ssr' => [

        'enabled' => (bool) env('INERTIA_SSR_ENABLED', false),

        'url' => env('INERTIA_SSR_URL', 'http://127.0.0.1:13714'),

        'ensure_bundle_exists' => (bool) env('INERTIA_SSR_ENSURE_BUNDLE_EXISTS', true),

        // SSR_NODE_BIN (nom historique du .env.example) prioritaire,
        // INERTIA_SSR_NODE_BIN accepté en secours.
        'node_bin' => env('SSR_NODE_BIN') ?: env('INERTIA_SSR_NODE_BIN'),

    ],

    'ensure_pages_exist' => false,

    'page_paths' => [

        resource_path('js/Pages'),

    ],

    'page_extensions' => [

        'js',
        'jsx',
        'svelte',
        'ts',
        'tsx',
        'vue',

    ],

    'use_script_element_for_initial_page' => (bool) env('INERTIA_USE_SCRIPT_ELEMENT_FOR_INITIAL_PAGE', false),

    'testing' => [

        'ensure_pages_exist' => true,

        'page_paths' => [

            resource_path('js/Pages'),

        ],

        'page_extensions' => [

            'js',
            'jsx',
            'svelte',
            'ts',
            'tsx',
            'vue',

        ],

    ],

    'history' => [

        'encrypt' => (bool) env('INERTIA_ENCRYPT_HISTORY', false),

    ],

];
