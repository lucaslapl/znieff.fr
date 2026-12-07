<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Watchdog du serveur SSR Inertia : toutes les 5 min, vérifie /health et
// relance le bundle node s'il ne répond pas. En production Plesk, appeler
// plutôt la commande directement par le cron système (planificateur de
// tâches) avec le binaire PHP absolu du domaine :
//   /opt/plesk/php/8.4/bin/php artisan ssr:watchdog
Schedule::command('ssr:watchdog')->everyFiveMinutes()->withoutOverlapping();
