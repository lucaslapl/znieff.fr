<?php

use App\Http\Controllers\AireProtegeeController;
use App\Http\Controllers\ApiController;
use App\Http\Controllers\AvisController;
use App\Http\Controllers\CarteController;
use App\Http\Controllers\CommuneController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\DonneesController;
use App\Http\Controllers\EspeceController;
use App\Http\Controllers\FaqController;
use App\Http\Controllers\GeologieController;
use App\Http\Controllers\HabitatController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\LegalController;
use App\Http\Controllers\NaturaSiteController;
use App\Http\Controllers\OrganismeController;
use App\Http\Controllers\RechercheController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\ZonageController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Routes publiques du Portail ZNIEFF
|--------------------------------------------------------------------------
| Itération (a) : accueil, migrations, pipeline d'import (artisan).
| Itération (b) : fiches communes et zonages (ZNIEFF, Natura 2000,
| aires protégées) — indexables, canonical par fiche, ancien numéro
| régional ZNIEFF redirigé en 301 vers l'identifiant national.
| Itération (c) : carte interactive (surcouches précalculées /geo).
| Itération (e) : Données & méthodologie, sitemap exhaustif
| (index + lots de 10 000 URLs par famille), robots.txt.
*/

Route::get('/', [HomeController::class, 'index'])->name('home');

/*
|--------------------------------------------------------------------------
| Listes et recherche (itération d) — pagination serveur, filtres
| simples (dept, type, recherche), exports CSV/GeoJSON de la liste
| filtrée (?export=csv|geojson, sous conditions INPN, jamais LO 2.0).
|--------------------------------------------------------------------------
*/

Route::get('/communes', [CommuneController::class, 'index'])->name('communes.index');
Route::get('/znieff', [ZonageController::class, 'index'])->name('znieff.index');
Route::get('/natura', [NaturaSiteController::class, 'index'])->name('natura.index');
Route::get('/ap', [AireProtegeeController::class, 'index'])->name('ap.index');
Route::get('/geologie', [GeologieController::class, 'index'])->name('geologie.index');
Route::get('/habitats', [HabitatController::class, 'index'])->name('habitats.index');
Route::get('/organismes', [OrganismeController::class, 'index'])->name('organismes.index');
Route::get('/especes', [EspeceController::class, 'index'])->name('especes.index');

// Recherche transverse (searchbar de l'accueil) : redirection vers la
// fiche en cas de correspondance exacte, sinon résultats par section.
Route::get('/recherche', [RechercheController::class, 'index'])->name('recherche.index');

// Autocomplétion de la searchbar (liste déroulante dynamique, ≥ 3
// lettres) : petit JSON borné (5 suggestions par section), mis en cache
// 5 min, throttlé — jamais d'espèce sensible ni confidentielle (filtre
// côté requête dans App\Support\Especes).
Route::get('/recherche/suggestions', [RechercheController::class, 'suggestions'])
    ->middleware('throttle:120,1')
    ->name('recherche.suggestions');

/*
|--------------------------------------------------------------------------
| Carte interactive (itération c) — surcouches précalculées par dept
|--------------------------------------------------------------------------
*/

Route::get('/carte', [CarteController::class, 'index'])->name('carte.index');

// Cadrage sur un zonage ou une commune (fitBounds + popup ouverte).
// Les identifiants INPN des ZNIEFF peuvent contenir des lettres
// (ex. 03M000017, ZNIEFF marine) : contrainte alphanumérique.
Route::get('/carte/znieff/{id}', [CarteController::class, 'znieff'])
    ->where('id', '[0-9A-Za-z]{4,12}')
    ->name('carte.znieff');

Route::get('/carte/commune/{slug}', [CarteController::class, 'commune'])
    ->where('slug', '[a-z0-9-]+')
    ->name('carte.commune');

Route::get('/donnees', [DonneesController::class, 'index'])->name('donnees.index');

// FAQ publique : présentation du portail + glossaire (contenu
// rédactionnel dans la page Vue, lien en pied de page).
Route::get('/faq', [FaqController::class, 'index'])->name('faq.index');

// Page descriptive « API publique » : présentation, conditions de
// réutilisation INPN et renvoi vers la doc interactive /api/doc. Le chemin
// /api/v1/* vit dans routes/api.php (préfixe « api »), /api/doc sert la
// documentation statique générée par Scribe (public/docs).
Route::get('/api', [ApiController::class, 'index'])->name('api-publique');

// Pages légales (sur le modèle de l'Observatoire des ABC) : lien en
// pied de page, pas dans la navigation principale.
Route::get('/mentions-legales', [LegalController::class, 'mentionsLegales'])->name('legal.mentions');
Route::get('/confidentialite', [LegalController::class, 'confidentialite'])->name('legal.confidentialite');

// Formulaire de contact public : le message part par courriel à
// l'éditeur (aucune donnée conservée en base, consentement RGPD
// requis). Le POST est throttlé (anti-spam, cf. portail.contact).
Route::get('/contact', [ContactController::class, 'index'])->name('contact.index');
Route::post('/contact', [ContactController::class, 'store'])
    ->middleware('throttle:'.config('portail.contact.throttle', '5,1'))
    ->name('contact.store');

// Formulaire d'avis public (/avis) : suggestion, bug, donnée à signaler…
// L'avis peut être anonyme (e-mail facultatif, sert uniquement à répondre).
// Comme /contact : courriel à l'éditeur, aucune donnée en base, POST throttlé.
Route::get('/avis', [AvisController::class, 'index'])->name('avis.index');
Route::post('/avis', [AvisController::class, 'store'])
    ->middleware('throttle:'.config('portail.avis.throttle', '5,1'))
    ->name('avis.store');

/*
|--------------------------------------------------------------------------
| SEO (itération e) — sitemap exhaustif (toutes les fiches), robots
|--------------------------------------------------------------------------
*/

Route::get('/sitemap.xml', [SitemapController::class, 'index'])->name('sitemap.index');

Route::get('/sitemaps/{famille}-{lot}.xml', [SitemapController::class, 'lot'])
    ->where('famille', '[a-z]+')
    ->where('lot', '[0-9]+')
    ->name('sitemap.lot');

Route::get('/robots.txt', [SitemapController::class, 'robots'])->name('robots');

/*
|--------------------------------------------------------------------------
| Fiches (itération b) — indexables, canonical par fiche
|--------------------------------------------------------------------------
*/

// -- Commune : /commune/{slug} — toute commune a une fiche, même sans zonage.
Route::get('/commune/{slug}', [CommuneController::class, 'show'])
    ->where('slug', '[a-z0-9-]+')
    ->name('commune.show');

// -- ZNIEFF : l'ancien numéro régional d'abord (301 vers l'identifiant national).
Route::get('/znieff/num/{num}', [ZonageController::class, 'numero'])
    ->where('num', '[0-9]{4,12}')
    ->name('znieff.num');

Route::get('/znieff/{id}', [ZonageController::class, 'showOuNumero'])
    ->where('id', '[0-9A-Za-z]{4,12}')
    ->name('znieff.show');

// Fiche PDF INPN d'une ZNIEFF, servie depuis le stockage local (les PDF ne
// sont jamais en statique dans public/) : une zone à espèces sensibles
// (confidentielle ou référentiel SINP v18) renvoie 404 (filtre côté requête).
Route::get('/znieff/{id}/fiche.pdf', [ZonageController::class, 'pdf'])
    ->where('id', '[0-9A-Za-z]{4,12}')
    ->name('znieff.pdf');

// -- Natura 2000 : /natura/{code} (code européen FR…).
//    Les contraintes de route doivent rester compatibles JavaScript :
//    Ziggy les compile côté client et SSR — pas de drapeau PCRE « (?i) »
//    (crash du rendu serveur) ; classes de caractères à la place.
Route::get('/natura/{code}', [NaturaSiteController::class, 'show'])
    ->where('code', '[Ff][Rr][0-9a-zA-Z]{6,10}')
    ->name('natura.show');

// DOCOB du site Natura 2000 : servi UNIQUEMENT via cette route filtrée
// (jamais d'URL statique). Document public INPN déjà diffusé — servi dès
// que le fichier existe localement, SANS volet sensibilité (décision
// éditoriale déc. 2026, cf. AGENTS.md et Especes::docobSitesNatura) ;
// retrait au cas par cas sur demande. Seules les données de présence
// d'espèces sensibles restent filtrées (règle SINP absolue).
Route::get('/natura/{code}/docob.pdf', [NaturaSiteController::class, 'docob'])
    ->where('code', '[Ff][Rr][0-9a-zA-Z]{6,10}')
    ->name('natura.docob');

// -- Aire protégée : /ap/{id}.
Route::get('/ap/{id}', [AireProtegeeController::class, 'show'])
    ->where('id', '[Ff][Rr][0-9a-zA-Z]{6,12}')
    ->name('ap.show');

// -- Espèce : /espece/{cd_ref} (TAXREF v18 + statuts BDC v18) — uniquement
//    les taxons non sensibles (référentiel SINP v18) et non confidentiels :
//    les autres renvoient 404 (jamais de fiche d'espèce sensible).
Route::get('/espece/{cd_ref}', [EspeceController::class, 'show'])
    ->where('cd_ref', '[0-9]{1,10}')
    ->name('espece.show');

// -- Patrimoine géologique (INPG) : /geologie/{identifiant_metier} (ex. NAQ0004).
//    Un site confidentiel (niv_diffusion = 1) renvoie 404.
Route::get('/geologie/{id}', [GeologieController::class, 'show'])
    ->where('id', '[A-Za-z0-9]{5,10}')
    ->name('geologie.show');

// -- Habitats (HABREF v7.0, MNHN) : /habitat/{cd_hab} (unité importée pour le
//    périmètre — HIC des FSD Natura 2000 + correspondances EUNIS/CORINE).
Route::get('/habitat/{cd_hab}', [HabitatController::class, 'show'])
    ->where('cd_hab', '[0-9]{1,8}')
    ->name('habitat.show');
