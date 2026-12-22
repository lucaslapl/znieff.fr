# AGENTS.md — Portail ZNIEFF

## Qu'est-ce que ce projet

Portail public du patrimoine naturel officiel** réorganisé par commune**, sur toute la
France : ZNIEFF (I et II), Natura 2000, aires protégées. Site public :
<https://znieff.fr> — même équipe et mêmes principes que l'Observatoire des
ABC (<https://observatoire-abc.fr>) : faits bruts sourcés, jamais d'indicateur
composite, sources créditées partout.

Application **Laravel 12 + Inertia 2 / Vue 3 (SSR) + PostGIS en local uniquement**.
La **production n'héberge aucune géométrie et ne fait aucun calcul spatial** :
toutes les intersections sont précalculées en local (conteneur Docker PostGIS)
puis exportées en SQL portable + GeoJSON statiques.

## Contrainte de production (à ne jamais casser)

- Hébergement mutualisé PulseHéberg (Plesk, PHP 8.3, MySQL **sans** PostGIS).
- La base de production ne contient **que des tables attributaires** (`communes`,
  `zonages`, pivots…). Le pivot **ZNIEFF × communes (`zonage_communes`) ne contient
  que les clés** (`zonage_id`, `insee`) : il est rempli depuis le référentiel officiel
  INPN `ZNIEFF/REF_COM.csv` (comme l'Observatoire des ABC), **pas** par croisement
  géométrique — jugé non fiable (des ZNIEFF rattachées par l'INPN à une commune
  n'apparaissaient pas en intersection géométrique). Les pivots `natura_communes`,
  `ap_communes`, `inpg_communes` et `ap_zonages`/`ap_natura` gardent leurs mesures
  (`surface_ha`, `part_zonage`, `part_commune`…) précalculées en local.
- Les cartes affichent des GeoJSON **précalculés** servis statiquement
  (`public/geo/`, générés par `portail:import-inpn`, jamais calculés en ligne).
- Données naturalistes INPN (espèces/habitats) : rediffusées **telles quelles** sous
  les licences de l'INPN (<https://inpn.mnhn.fr/legal>), avec crédit INPN/MNHN et
  version de la base sur chaque page — **même politique que l'Observatoire des
  ABC** (décision 2026-11 : l'« interdiction absolue » antérieure était une
  incompréhension). **Les espèces confidentielles (flag `confidentielle`) ne sont
  JAMAIS affichées ni comptées** : le filtre `where('confidentielle', false)` est
  posé côté requête dans `App\Support\Especes` (listes ET compteurs), jamais côté
  affichage — même leur nom ne sort jamais. Jamais de localisation précise
  d'espèce sensible. Jamais présenté comme Licence Ouverte 2.0. Code : AGPL-3.0.
  **Nuance (recherche transverse uniquement)** : le *nom* d'un taxon sensible
  SINP v18 (`sensibilite_especes`) est public (TAXREF) — il peut apparaître dans
  `/recherche` et `/recherche/suggestions` via `Especes::rechercheEspecesSensibles`,
  avec renvoi vers la fiche INPN (lien externe), mais **jamais** avec une donnée
  de présence (pas de compteur, pas de zonage, pas de commune, pas de lien
  interne `/espece/{cd_ref}` — la fiche 404 reste). Les listes `/especes`, les
  fiches zone/commune et les exports restent strictement filtrées.

## Conventions UI

- **Pagination serveur obligatoire** pour toute longue liste (communes, zonages,
  espèces/habitats, aires protégées…) : le serveur renvoie une page
  limitée (paginator Laravel, `preserveScroll`/`only` Inertia pour les
  rechargements), jamais la liste complète rendue côté client. Pas d'infinite
  scroll non borné : l'utilisateur ne doit pas devoir scroller une liste
  interminable (pagination visible par numéros si la liste dépasse ~2 pages).

## Vérifications (économie de temps)

- **Toujours se limiter aux fichiers touchés**, même avant un commit/push :
  n'exécuter que les tests et vérifications des **fichiers modifiés**.
  - Test d'un seul contrôleur/service : `php artisan test tests/Feature/<Fiche…>Test.php`
    (encore plus fin : `--filter <méthode>`).
  - Style : `./vendor/bin/pint <fichiers touchés>` (jamais sur tout le dépôt).
  - Analyse : `./vendor/bin/phpstan analyse <fichiers touchés> --no-progress`.
  - **Jamais de suite complète en local — même avant une mise en prod** :
    la CI GitHub Actions (`.github/workflows/ci.yml`) joue à chaque push
    PHPUnit complet, tests JS, Pint global et PHPStan complet. On s'y fie
    pour la validation globale (y compris avant un déploiement en
    production) : en local, uniquement les vérifications des fichiers
    touchés ci-dessus. Si la CI est rouge après un push, corriger puis
    re-pousser — ne pas rejouer la suite complète en local.
  - Les erreurs PHPStan « memory limit » ne sont pas des échecs : relancer
    avec `--memory-limit=1G`.

## Layout

- `app/Services/InpnImportService.php` — imports ZNIEFF (shapefile + REF_ESPECE.csv),
  Natura 2000 (shapefile + FSD : espèces `species.csv.csv`, habitats `habit1.csv.csv`,
  référentiels `dhff_*`/`code_do_oiseaux`), aires protégées (GeoPackage, cp1252).
- `app/Services/SpatialService.php` — staging PostGIS, `ST_MakeValid`, mesures
  en Lambert-93 en métropole, CRS local uniquement pour un couple
  territoire/SRID DROM validé et `geography` sinon : **local uniquement**.
  `geom` conserve le SRS source, `geom4326` sert aux opérations géographiques
  et `geom2154` reste NULL hors métropole (zones et communes).
- `app/Services/CommunesService.php` — référentiel communal (AdminExpress COG),
  slugs, codes postaux (UNE requête bulk geo.api.gouv.fr), voisines 15 km,
  badge ABC (API de l'Observatoire, une seule requête en cache). Réconciliation
  COG transactionnelle : les absents orphelins sont supprimés, tout absent
  référencé dans l'un des cinq pivots bloque le refresh avant écriture.
- Source communale officielle : `commune.geojson` produit par
  `python3 scripts/fetch_admin_express_wfs.py --output <chemin>/commune.geojson`
  (IGN GeoPF WFS `ADMINEXPRESS-COG-CARTO.LATEST:commune`, pagination et retries
  inclus). Ce fichier est prioritaire sur les anciens `a-comAAAA.geojson`.
  Les emprises WGS84 par département sont validées avant staging : les anciens
  fichiers plaçant les DROM autour de lon=-3/lat=43 sont refusés.
- `app/Services/GeojsonExportService.php` — surcouches GeoJSON précalculées par
  famille et par département (simplifications calibrées : z1 20 m, z2 55 m,
  natura 25 m, AP 5 m, communes 100 m).
- DOCOB Natura 2000 (INPN/MNHN, fichiers repris de l'Observatoire des ABC) : importés
  par `portail:import-inpn --source=docob` (table `natura_docob` + copie dans
  `storage/app/portail/docob/natura/`, HORS `public/`), servis UNIQUEMENT via la route
  `/natura/{code}/docob.pdf` (jamais d'URL statique). Décision éditoriale (déc. 2026) :
  les DOCOB sont des documents publics déjà diffusés par l'INPN — servis dès que le
  fichier existe localement, sans volet sensibilité (posture identique à l'Observatoire
  des ABC), retrait au cas par cas sur demande. Seules les données de présence d'espèces
  sensibles restent filtrées (règle SINP absolue). Les fiches PDF ZNIEFF sensibles
  (`/znieff/{id}/fiche.pdf`) restent 404 côté requête.
- `app/Services/SqlPortableService.php` — dump SQL portable (pilote `mysql` :
  `SET NAMES utf8mb4`, booléens 1/0, `FOREIGN_KEY_CHECKS`, ordre inverse des
  FK pour les `DELETE`, `zonages.id_parent` posée en second passage `UPDATE`).
- `app/Support/ShapefileReader.php` — lecteur shapefile ESRI natif pur PHP
  (pas d'extension), WKT MULTIPOLYGON trous/îlots et SRS explicite du `.prj`
  (Lambert-93, UTM nommé, autorité EPSG) — testé unitairement. Un SRS projeté
  inconnu est refusé, jamais converti silencieusement en Lambert-93.
- `app/Support/GeojsonStream.php` — parcours en flux du GeoJSON AdminExpress,
  repris de l'ABC, avec refus d'une feature invalide ou d'un fichier tronqué.
- `app/Support/Especes.php` — lecture des tables `znieff_especes` /
  `natura_especes` / `natura_habitats` pour les fiches (paginée serveur) :
  **filtre absolu `confidentielle = false`** posé ici, côté requête.
- `config/portail.php` — config métier : répertoires INPN, versions de
  référentiels affichées en pied de page, simplifications, types d'aires
  protégées, URLs INPN, seuil « point » (< 1 ha).
- `resources/js/map/constants.js` — palette/cartes (Plan IGN v2 WMTS libres
  **sans clé**), testés par `tests/js/carte.test.mjs`.
- API publique v1 (`routes/api.php`, `/api/v1/*`) : lecture seule, throttle
  60/min/IP + cache ETag/304 (`CacheApiResponse`/`ApiCache`, invalidé par
  epoch à chaque import), CORS ouvert, enveloppe `data` + `meta` (attribution
  INPN/MNHN + versions, jamais LO 2.0). Documentation générée par **Scribe**
  (`knuckleswtf/scribe`, dev) en statique dans `public/docs/`, commitée et
  servie sur `/api/doc` par `Api\V1\DocController` — la régénérer en local
  avec `SCRIBE_BASE_URL=https://znieff.fr php artisan scribe:generate`
  (sinon le serveur documenté pointe vers le local), **puis**
  `php artisan scribe:fix-array-examples` : supprime les exemples de
  tableaux d'objets de la spec OpenAPI, que les visionneuses tierces
  (data.gouv.fr…) afficheraient en « [object Object] ». Lien « API publique v1 »
  en pied de page ; `Disallow: /api/` dans le robots.
- `database/migrations/` — 13 migrations. Aucune colonne géométrique (les tables
  d'espèces/habitats `znieff_especes`, `natura_especes`, `natura_habitats` sont
  purement attributaires).

## Stack & versions

- PHP 8.3+ (extensions : `pdo_pgsql`, `pgsql`, `intl`, `zip`, `pdo_sqlite`).
- Laravel 12, Inertia 2, Vue **3.5.43 épinglé** (bug SSR vuejs/core#15769),
  Vite 8, league/csv, tightenco/ziggy, Leaflet 1.9.4.
- **Local** : Docker Compose — `postgis/postgis:16-3.4` (PostGIS 3.4), PHP
  image `docker/php/Dockerfile`, profils `ssr`, `build`, `hmr`.
- **Production** : MySQL mutualisé sans extension spatiale.
- Tests : PHPUnit 12 (`phpunit.xml`, SQLite en mémoire — le pipeline spatial
  n'y tourne jamais). Style : Laravel Pint. Analyse : PHPStan niveau 5
  (Larastan).
- CI GitHub Actions : `.github/workflows/ci.yml` (PHP 8.3 + Node 24 : build
  Vite, PHPUnit, tests JS, Pint, PHPStan).

## Développement local — Docker

```bash
docker compose up -d app          # app + PostGIS : http://localhost:8010
                                  # (8010 hôte → 8000 conteneur ; abc-app,
                                  #  l'Observatoire, occupe déjà 8000)
docker compose --profile build run --rm assets   # build Vite (npm run build)
docker compose --profile hmr up vite              # dev avec HMR (port 5173)
docker compose --profile ssr up -d ssr            # serveur de rendu Inertia (node)
# Activation du SSR (titres/contenu rendus serveur, preuve SEO) :
INERTIA_SSR_ENABLED=true docker compose --profile ssr up -d app ssr
# Retour au rendu client uniquement : recréer le conteneur app sans la
# variable (le .env local garde INERTIA_SSR_ENABLED=false).
docker compose run --rm app php artisan test      # PHPUnit
docker compose logs app                            # suivi entrypoint

# PostGIS : port hôte 5434 (abc-postgis occupe 5433)
psql -h localhost -p 5434 -U znieff -d znieff
```

Les données INPN brutes ne sont **pas** dans le dépôt : bind mount en lecture
seule depuis l'Observatoire (`C:/wamp64/www/abc_scrapper/data/inpn-data` →
`/data/inpn-data` dans le conteneur, voir `docker-compose.yml`).

### Cycle d'import (itération (a) : un département test, ex. Eure 27)

```bash
docker compose exec app php artisan portail:refresh-communes --dept=27 --skip-abc
docker compose exec app php artisan portail:import-inpn --source=all --dept=27
docker compose exec app php artisan portail:check           # fixtures Louviers/Acquigny
docker compose exec app php artisan portail:export-sql --driver=pgsql   # storage/app/portail/deploy/portail-deploy-pgsql.sql
```

- `--dept` est **destructif par design** : les tables ne contiennent plus que
  le département.
- L'import est idempotent (upsert + purge du périmètre), journalisé dans
  `referentiel_imports` (version de référentiel datée, affichée en pied de
  page).
- Sans l'option `--dept` : France entière (CAF/DOM inclus, communes hors COG
  filtrées).

## Pièges connus (gains de la vieille équipe)

- **Espèces confidentielles** : le flag `confidentielle` (ZNIEFF : `FG_CONF=true`
  ou `FG_ESP=C` dans REF_ESPECE.csv) est importé en base mais ne doit **jamais**
  sortir : toutes les lectures passent par `App\Support\Especes` qui pose
  `where('confidentielle', false)` — listes comme compteurs. Ne jamais ajouter
  une requête brute sur `znieff_especes` ailleurs.
- `REF_ESPECE.csv` référence les zones par `ID_ZNIEFF` (numérique) **et**
  `NM_SFFZN` (national) : on filtre directement sur `NM_SFFZN` = clé de
  `zonages.id`.
- **Composer lock** : plate-forme épinglée `php 8.3.36`
  (`config.platform.php`) — l'image `composer:2` tourne en PHP 8.4. Toujours
  régénérer le lock dans l'image app.
- Bind mount Windows : `storage/` doit appartenir à `www-data`
  (l'entrypoint le fait, sinon « tempnam() » en erreur 500).
- Une commande d'import qui échoue en plein vol laisse des tables
  partiellement créées en base PostGIS : reprendre par un
  `DROP SCHEMA public CASCADE; CREATE SCHEMA public;` **puis recréer
  l'extension** `postgis` (le DROP l'emporte aussi).
- **Un seul import à la fois sur la base locale** : ne jamais lancer deux
  `portail:import-inpn` en parallèle (même `--source` différent) — ils se
  bloquent mutuellement (deadlock Postgres, violations de FK) et laissent la
  base incohérente. Et ne jamais lancer d'import `--dept=…` pendant un import
  France entière : le `--dept` est destructif, il vide les tables pour ne
  garder que le département (les fiches des autres zones passent en 404).
  Pour remettre la France entière après un import `--dept` : relancer
  `portail:import-inpn --source=all` **sans** `--dept`, seul, et vérifier
  `SELECT count(*) FROM zonages;` (~20 078 zones).
- GPKG AP : jamais accumuler les géométries en mémoire (sig_metrop.gpkg =
  148 Mo doublé en hex) — déverser par lots de 50.
- FK auto-référente `zonages.id_parent` : jamais dans le gros `INSERT`
  (l'ordre n'est pas garanti) — `NULL` puis `UPDATE`.
- Clés de tableau numériques = **int** en PHP : caster `(string)` avant une
  comparaison stricte avec un identifiant INPN.
- Eloquent ne pluralise pas `ZonageCommune` correctement → `$table` déclarée
  explicitement sur tous les pivots.
- **Ziggy + SSR (itération e)** : les contraintes `where()` des routes sont
  compilées en RegExp **JavaScript** par Ziggy — jamais de drapeau PCRE
  inline `(?i)` (crash silencieux du rendu serveur) : utiliser des classes
  (`[Ff][Rr][0-9a-zA-Z]{6,10}`). La config Ziggy passe par la prop partagée
  `ziggy` (HandleInertiaRequests) → `use(ZiggyVue, props.initialPage.props.ziggy)`
  dans app.js **et** ssr.js ; plus de `@routes` en inline dans le blade.
- **SSR strict sur les props** : une page Vue qui lit une prop non déclarée
  dans `defineProps` fonctionne côté client (JSON) mais crashe le SSR en
  boucle de warning — toujours déclarer `meta`, etc.
- **larastan + withCount** : les compteurs attribués par `withCount('x as nb')`
  ne sont pas devinés → docblock `@property-read int $nb_x` sur le modèle.
- **`Illuminate\Contracts\Database\Eloquent\Builder` n'est pas générique** :
  typer les helpers de requête avec le Builder **concret**
  (`@return Builder<\App\Models\X>`, import `Illuminate\Database\Eloquent\Builder`)
  pour que `cursor()`/`get()` informent le type des lignes.
- **fputcsv (conteneur) quote les champs contenant des espaces** (enclosure
  RFC) : les tests d'exports découpent leurs assertions en fragments de
  champs, jamais sur des fragments chevauchant plusieurs champs.
- **`try_files` de nginx sert `public/robots.txt` avant le routage PHP** :
  le robots statique du socle a été supprimé — c'est la route
  `robots` (SitemapController) qui fait foi ; ne pas recréer de
  fichier `public/robots.txt`.
- **Workflows GitHub Actions** : `codeql.yml` a `runs-on: ubuntu-latest`
  **figé** — le contexte `runner` n'existe pas au niveau
  `jobs.<id>.runs-on` (uniquement dans les steps et les `if`) :
  `runs-on: ${{ runner.os }}` fait rejeter le workflow avant tout job
  (« Unrecognized named-value: 'runner' »). Dans les `with:` des steps
  (`${{ runner.os }}` de la clé cache composer), c'est en revanche valide.
- **Tests : toute classe qui interroge la base — même indirectement via une
  page qui calcule des compteurs — DOIT utiliser `RefreshDatabase`**.
  Sans le trait, aucune migration ne tourne : la base `:memory:` est vide
  et la moindre requête SQL échoue (« no such table: communes »), y compris
  quand le test passe seul ou en premier du process. Un `try/catch` qui
  renvoie des zéros factices peut masquer le problème (CI vert) et le
  révéler le jour où il saute — c'est exactement ce qui est arrivé à
  `AvisTest` (GET / → stats) quand le fix M3 a supprimé ce try/catch.
  Vérification rapide : `grep -L RefreshDatabase tests/Feature/*.php` ne
  doit lister que des classes sans aucun accès DB.
- **Tests : ne pas swapper le PDO de la connexion** dans une classe
  `RefreshDatabase` — cela désynchronise le compteur de transactions de
  Laravel du PDO et casse les tests SUIVANTS (« There is already an
  active transaction » en cascade, la CI exécutant toute la suite dans un
  process unique). Pour simuler une base indisponible, utiliser une classe
  de test **sans** `RefreshDatabase` (base `:memory:` vierge et isolée par
  test, « réparable » via `Artisan::call('migrate')` en cours de test) —
  cf. `tests/Feature/StatsBaseIndisponibleTest.php`.

## Tests

Commandes de référence. **Ne pas lancer la suite complète en local** (voir
« Vérifications ») : la CI GitHub les joue à chaque push.

```bash
docker compose run --rm app php artisan test   # PHPUnit (SQLite mémoire)
npm run test:js                                 # modules carte (sans navigateur)
docker compose run --rm app ./vendor/bin/pint --test
docker compose run --rm app ./vendor/bin/phpstan analyse --no-progress
```

Tests d'intégration PostGIS isolés (tables TEMP, skippés sans variable
d'environnement en CI SQLite) :

```bash
docker compose exec -e PORTAIL_TEST_POSTGIS_HOST=postgis app \
  php artisan test tests/Feature/SpatialStagingGuardTest.php tests/Feature/SpatialCroisementsTest.php
# Cas réels locaux supplémentaires (Git Bash : préfixer MSYS_NO_PATHCONV=1) :
docker compose exec -e PORTAIL_TEST_POSTGIS_HOST=postgis \
  -e PORTAIL_TEST_ZNIEFF_GUF=/data/inpn-data/ZNIEFF/SIG_ZNIEFF/GUF_ZNIEFF1_G2.shp \
  -e PORTAIL_TEST_ADMIN_EXPRESS_DIR=/data/inpn-data/admin-express \
  app php artisan test tests/Feature/SpatialStagingGuardTest.php tests/Feature/SpatialCroisementsTest.php
```

## Déploiement (Plesk / PulseHéberg)

**Mémoire : pas d'accès SSH en production** — le déploiement se fait
uniquement via des commandes `composer` / `npm` / `php artisan` (outils
Plesk : « PHP Composer », gestionnaire de tâches/Node, ou git pull depuis
le dépôt). Aucun transfert de fichier manuel en shell.

1. `composer install --no-dev` + `npm ci && npm run build` (assets commités
   interdits : build à chaque mise en prod).
2. `php artisan migrate --force` (avant les données : la migration
   `2026_12_10_000001` supprime `surface_ha`/`part_zonage`/`part_commune`
   de `zonage_communes`).
3. Importer le SQL portable **PGSQL** généré en local — **mémoire : c'est
   `portail-deploy-pgsql.sql` qui sert au déploiement**, produit par
   `php artisan portail:export-sql --driver=pgsql`
   (`storage/app/portail/deploy/portail-deploy-pgsql.sql`, ~480 Mo) —
   via l'outil d'import de la base de Plesk.
4. Copier `public/geo/` tel quel (généré par l'import local) via le
   gestionnaire de fichiers Plesk ; cache long sur `/geo/` (surcouches
   précalculées, exports GeoJSON les relisent).
5. `php artisan config:clear && php artisan route:clear && php artisan view:clear && php artisan optimize`
6. `.env` production : `APP_URL=https://znieff.fr`, `APP_ENV=production`,
   base MySQL du mutualisé, **`SESSION_DRIVER=file`** (ou `cookie`) — RGPD :
   avec le driver `database`, tout ce qui est flashé en session atterrit
   dans la table `sessions`. Les champs personnels des formulaires /contact
   et /avis ne sont plus flashés (`dontFlash` dans `bootstrap/app.php`, M16),
   mais un driver hors base est une défense en profondeur recommandée vu la
   politique « aucune donnée conservée » affichée sur ces pages.
7. **SSR (SEO — titles, descriptions, contenu rendus)** : lancer
   `node bootstrap/ssr/ssr.js` en service (SSR_PORT dédié sur 127.0.0.1 —
   le défaut 13714 est partagé par toutes les apps Inertia du serveur) puis
   `.env` : `INERTIA_SSR_ENABLED=true`,
   `INERTIA_SSR_URL=http://127.0.0.1:{port dédié}` ; un watchdog (cron)
   relance le service. Si le service tombe, les pages retombent sur le
   shell client (jamais d'erreur 500).
8. **Sitemap** : soumettre `https://znieff.fr/sitemap.xml` à Search Console
   (index + lots de 10 000 URLs par famille — toutes les fiches, toutes les
   communes même sans zonage). `robots.txt` est servi par la route `robots` :
   ne jamais recréer de `public/robots.txt` statique (nginx le servirait
   avant PHP).

## Licence

Code : AGPL-3.0 (`LICENSE`). Données : conditions INPN/MNHN, INSEE, IGN —
attribution MNHN sur chaque page du site.
