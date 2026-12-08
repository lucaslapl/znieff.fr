<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS)
    |--------------------------------------------------------------------------
    |
    | L'API publique v1 (/api/v1/*) est en lecture seule et sans cookie :
    | CORS ouvert, comme sur l'Observatoire des ABC — réutilisation par
    | des sites tiers, collectivités, outils de recherche. GET uniquement
    | (aucune écriture n'est exposée), aucune donnée personnelle.
    |
    */

    'paths' => ['api/*'],

    'allowed_methods' => ['GET', 'HEAD', 'OPTIONS'],

    'allowed_origins' => ['*'],

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => ['ETag'],

    'max_age' => 0,

    'supports_credentials' => false,

];
