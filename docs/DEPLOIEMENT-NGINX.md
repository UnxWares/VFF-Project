# Déploiement : configuration nginx de référence

La configuration de référence du site `vff-project.org` est versionnée dans `deploy/nginx/`. Elle sert
les pages par PHP-FPM, envoie elle-même les fichiers statiques et l'archive PMTiles du fond de carte, et
pose pour ces fichiers les mêmes en-têtes de sécurité que Laravel (`SecurityHeaders`) pour ses réponses.
Elle n'est déployée par personne : c'est un modèle, posé sur le serveur par l'étape 14 du parcours
`docs/MISE-EN-PRODUCTION.md` (`deploy/bin/mise-en-production.sh --appliquer --etape nginx`).

## Fichiers

| Fichier                                      | Rôle                                                                                   |
| -------------------------------------------- | -------------------------------------------------------------------------------------- |
| `deploy/nginx/vff-project.org.conf`          | Site complet : contexte http (journaux, limites, gzip) et trois blocs `server`         |
| `deploy/nginx/snippets/vff-security-headers.conf` | En-têtes de sécurité des fichiers statiques                                       |
| `deploy/nginx/snippets/vff-php.conf`         | Transmission à PHP-FPM                                                                 |
| `deploy/nginx/snippets/vff-php-tuiles.conf`  | Transmission à PHP-FPM des tuiles versionnées de la carte, avec le cache disque de nginx |
| `deploy/nginx/snippets/vff-tls.conf`         | Protocoles et chiffrements TLS                                                         |
| `deploy/nginx/snippets/vff-reverb.conf`      | Proxy WebSocket vers Laravel Reverb (temps réel, inclus seulement s'il est activé)     |
| `deploy/nginx/optional/brotli.conf.example`  | Compression brotli, si le module est installé                                          |
| `deploy/nginx/optional/suivi.conf.example`   | Sites de Kener (`status.`) et de GlitchTip (`erreurs.`), sur la machine de chacun      |
| `deploy/php-fpm/vff.conf`                    | Pool PHP-FPM du socket `vff_php` (compte `vff`, limites de dépôt, sans journal d'accès) |

Installation : `vff-project.org.conf` dans `/etc/nginx/conf.d/`, `snippets/` dans `/etc/nginx/snippets/`,
puis `nginx -t` et rechargement. Le fichier contient des directives du contexte `http` (`map`,
`log_format`, `limit_req_zone`, `gzip_*`) : le placer dans `conf.d/` (inclus dans `http`), pas dans un bloc
`server`. Le dossier `/etc/nginx/vff-optional/` doit exister (vide ou non), le site en inclut les `*.conf`.

## Ce qu'il faut adapter

1. **Racine du dépôt** : `/srv/vff` (`root /srv/vff/public` et l'`alias` de `/_basemap/`).
2. **Socket PHP-FPM** : `upstream vff_php`, `unix:/run/php/php8.5-fpm-vff.sock`, celui du pool
   `deploy/php-fpm/vff.conf` (à poser dans `/etc/php/8.5/fpm/pool.d/`).
3. **Certificats** : `/etc/letsencrypt/live/vff-project.org/` (le certificat doit couvrir `www.` si le bloc
   de redirection `www` est gardé), et le dossier du défi ACME (`/var/www/acme`).
4. **Archive PMTiles** : l'`alias` doit être le dossier `VFF_BASEMAP_DIRECTORY` (par défaut
   `storage/app/data/pmtiles/`), avec la barre finale.
5. **`.env` de production** : `VFF_BASEMAP_ACCEL_REDIRECT=/_basemap/` (sinon les 6 Go passent par PHP),
   `VFF_BASEMAP_ONLINE=true` (fond libre en ligne pour toutes les cartes, décision du 23/11/2026), et **`CSP_ENFORCE=true`** (politique
   de sécurité du contenu bloquante dès la mise en ligne, décision du 22/11/2026 ; `docs/SECURITE-CSP.md`), puis
   `php artisan config:cache`. Vérifier : `curl -sI https://vff-project.org/ | grep -i content-security` doit
   montrer `Content-Security-Policy:` et non `Content-Security-Policy-Report-Only:`.
6. **PHP** : `upload_max_filesize = 11M` et `post_max_size = 12M` (dépôts d'image de 10 Mo au plus), posés par le
   pool `deploy/php-fpm/vff.conf`.
7. **Agrafage OCSP** : désactivé dans `vff-tls.conf` (`ssl_stapling off`). Let's Encrypt a retiré l'adresse OCSP de
   ses certificats en 2025 ; le remettre, avec un `resolver` du serveur, seulement pour une autorité qui publie encore
   un répondeur.
8. **Derrière un répartiteur ou un CDN** : `$remote_addr` serait celle du relais. Ajouter `set_real_ip_from`
   et `real_ip_header` (module realip), et déclarer le relais comme proxy de confiance dans Laravel.
9. **Vignettes de Commons** : `VFF_COMMONS_PROXY=true` et `VFF_COMMONS_PROXY_ACCEL_REDIRECT=/_commons/`, et
   l'`alias` de `/_commons/` égal au dossier `VFF_COMMONS_PROXY_CACHE_PATH`, et **construire la liste des
   fichiers cités avant d'activer** : `php artisan vff:commons-allowlist --refresh` (voir la section « Relais
   des vignettes de Commons »).

## Bloc par bloc

### Contexte http

- **`upstream vff_php`** : un point d'entrée unique vers PHP-FPM, connexions gardées ouvertes.
- **Journaux sans adresse complète** (`map $remote_addr $vff_ip_anonyme`, `log_format vff`) : une adresse IPv4
  est écrite `a.b.c.0`, une IPv6 est coupée après deux groupes. Le chemin est écrit sans la chaîne de
  requête (`$uri` et non `$request_uri`), car elle peut contenir un jeton de réinitialisation ou une adresse
  électronique. L'agent utilisateur est gardé. La page de confidentialité annonce « adresse IP, page,
  date, navigateur, 12 mois au plus » : ce journal garde moins, ce qui est cohérent. La conservation reste
  à régler : par exemple `logrotate` mensuel avec `rotate 12` sur `/var/log/nginx/vff-*.log`. La
  limitation de débit utilise l'adresse réelle, en mémoire seulement.
- **`$vff_journaliser`** : aucun journal d'accès pour `/up` et `/up/details` (Kener les appelle chaque
  minute). La condition `if=` est portée par `access_log`, donc elle vaut aussi après la redirection
  interne vers `index.php`. Les erreurs de nginx restent dans `vff-error.log`.
- **`limit_req_zone vff_basemap`** : 10 requêtes par seconde et par adresse pour l'archive, filet de sécurité
  devant PHP (les 600 par minute de `VFF_BASEMAP_REQUESTS_PER_MINUTE`).
- **gzip** : `gzip on;` et `server_tokens off;` sont dans les blocs `server`, pas dans `http` : le `nginx.conf` de
  Debian les pose déjà dans `http`, et nginx refuse la même directive deux fois dans un contexte (essai du
  jour J : « "gzip" directive is duplicate »). Compressé : texte, JSON, JavaScript, SVG, tuiles vectorielles et glyphes. Pas pour l'archive PMTiles ni les
  images, déjà compressées. **Brotli** : l'image officielle nginx n'a pas le module ; voir
  `optional/brotli.conf.example` (modules à charger dans `nginx.conf`, fichier à copier dans
  `/etc/nginx/vff-optional/`). Sans lui, gzip seul suffit.
- **`server_tokens off`** : pas de numéro de version.
- **`fastcgi_cache_path … vff_tuiles`**, `map … $vff_tuile_gzip`, `map … $vff_tuile_sans_version` : cache disque
  des tuiles versionnées de la carte, voir « Cache des tuiles de la carte » plus bas.

### Serveur HTTP (port 80)

Redirection 301 vers `https://vff-project.org` en gardant le chemin et la requête, sauf
`/.well-known/acme-challenge/` pour le renouvellement des certificats.

### Serveur `www` (port 443)

Redirection 301 vers le nom sans `www`. HTTP/2 s'active par `http2 on;` (nginx 1.25 et plus). HTTP/3 n'est
pas activé (UDP 443 à ouvrir et `listen 443 quic` à ajouter si souhaité).

### Serveur `vff-project.org`

- **Taille des corps** : `client_max_body_size 2m`, soit `api.max_body_bytes` (`API_MAX_BODY_BYTES`). C'est le
  plafond de GraphQL, MCP et l'API ; Laravel répond lui-même 413 avec un message clair. Si cette valeur
  change dans `.env`, changer aussi la ligne nginx. Les dépôts d'image (`/contribute/media` et
  `/contribute/series`, fichier de 10 Mo au plus) ont 12 Mo, dans la location d'origine **et** dans
  `@vff_php_upload` : nginx revérifie la limite dans la location finale après une redirection interne.
- **Fichiers cachés, `.php`, `build/manifest.json`** : 404. Seul `index.php` est atteint, par redirection
  interne (`internal`). `/.well-known/` reste permis.
- **`/up` et `/up/details`** : passent par Laravel. `/up/details` demande le jeton `HEALTH_TOKEN` (en-tête
  `Authorization: Bearer`) et son limiteur `health` ; voir `docs/SUIVI-ERREURS.md`. La sonde de Kener
  sur `/up/details` doit envoyer cet en-tête.
- **`/build/assets/`** : fichiers hachés par Vite, donc `public, max-age=31536000, immutable`.
- **`/sw.js`, `/build/sw.js`, `/manifest.webmanifest`** : `no-cache` (revalidation à chaque chargement). Un
  service worker gardé trop longtemps empêcherait les mises à jour de la PWA. L'ETag de nginx rend la
  revalidation presque gratuite (304).
- **`/basemap/fonts/`** : glyphes `.pbf` des cartes, 30 jours.
- **Archive PMTiles** : `GET /basemap/<nom>.pmtiles` passe par Laravel (plages, limites, 416 si pas de
  `Range`), qui répond `X-Accel-Redirect: /_basemap/<nom>`. La location interne `/_basemap/` envoie les
  octets : nginx gère `Range` et `Accept-Ranges` pour un fichier statique, sans compression. Type MIME
  `application/octet-stream` (aucun type officiel), `Cache-Control`, `Content-Type` et `Accept-Ranges`
  viennent de Laravel, conservés lors de la redirection ; les en-têtes de sécurité sont ceux du snippet.
  Les lignes CORS sont en commentaire : à activer seulement si un autre site lit l'archive. Une requête
  directe vers `/_basemap/` renvoie 404 (`internal`).
- **`/media/commons/`** : vignettes de Wikimedia Commons relayées par VFF. La requête passe par Laravel, qui
  répond `X-Accel-Redirect: /_commons/<fichier>` ; la location interne `/_commons/` envoie le fichier du
  cache avec `Content-Security-Policy: default-src 'none'; sandbox` et `Cross-Origin-Resource-Policy:
  same-origin`. Une requête directe vers `/_commons/` renvoie 404 (`internal`).
- **`/storage/`** : fichiers déposés par des membres. En plus des en-têtes communs, `Content-Security-Policy:
  default-src 'none'; sandbox` : ouverts directement, ils ne peuvent rien exécuter.
- **`/docs/graphql`** : pages statiques de Magidoc, envoyées sans Laravel. nginx y pose donc la politique
  de sécurité du contenu, bloquante (`Content-Security-Policy`, comme `CSP_ENFORCE=true`), recopiée de celle de Laravel pour cette page
  (aucun `'unsafe-inline'` : scripts en fichiers, attributs `style` par empreinte). **Si `config/csp.php` ou `/docs/graphql`
  change** (`make docs-graphql`), mettre à jour cette ligne (`docs/SECURITE-CSP.md`) ; un test la compare à Laravel.
- **`/icons/`** : 30 jours. **`/`** (autres fichiers de `public/`, comme `robots.txt`, `favicon.ico`,
  `share/`) : un jour ; sinon la requête passe à Laravel.
- **`/api/v1/what-was-here`** (page « Autour de moi ») : la requête porte la position arrondie de l'internaute
  (`?lat=…&lng=…`). Le journal d'accès ne l'écrit pas (`$uri`), mais une erreur de nginx (PHP-FPM injoignable,
  délai dépassé) écrit la ligne de requête entière avec l'adresse IP complète, quel que soit `log_format`
  (vérifié avec nginx 1.30 : `connect() … failed …, client: 127.0.0.1, request: "GET /…?lat=48.111&lng=2.222"`).
  Cette location n'a donc pas de journal d'erreurs (`error_log /dev/null`) et appelle PHP-FPM directement :
  après une redirection interne vers `/index.php`, c'est le journal de cette dernière location qui servirait.
  **La politique de confidentialité compte sur cette règle** (« ni dans ses journaux techniques ») : ne pas la
  retirer sans changer le texte. Côté PHP-FPM, ne pas activer `access.log` avec la chaîne de requête (`%q`, ou
  `%{REQUEST_URI}e`) ; le journal d'accès de PHP-FPM est désactivé par défaut.
- **PHP-FPM** : `location = /index.php` n'ajoute aucun `add_header`. Laravel pose HSTS, `nosniff`,
  `X-Frame-Options` (sauf `/embed/*`, intégrable ailleurs), `Referrer-Policy`, `Permissions-Policy` et la
  CSP des pages : les ajouter ici créerait des doublons. nginx ne met en cache aucune réponse PHP, sauf les tuiles
  versionnées de la carte (section suivante).

### Cache des tuiles de la carte

La carte `/maps` demande ses tracés par tuiles (`/api/v1/eras/{ère}/tiles/{z}/{x}/{y}.mvt?fields=map&v=…`), la
comparaison de deux ères (`/api/v1/eras/{ère}/compare/{autre}/tiles/…?v=…`) et les gares d'une ère
(`/api/v1/eras/{ère}/stations.geojson?v=…`). `v` est la version des données de l'ère
(`App\Services\MapDataCache::eraVersions`), donnée par la page : elle change quand un recalcul change l'ère, et
seulement alors. Une adresse versionnée sert donc toujours les mêmes octets : Laravel la déclare
`Cache-Control: public, max-age=31536000, immutable`, et nginx la garde sur disque.

- **Location** `~ ^/api/v1/eras/…(tiles|compare/…/tiles|stations.geojson)$` : appelle PHP-FPM par
  `snippets/vff-php-tuiles.conf` (pas de redirection interne vers `/index.php`).
- **Zone** `vff_tuiles` : `/var/cache/nginx/vff-tuiles`, 5 Go au plus (environ 100 000 tuiles de 10 à 160 Ko
  compressées), une entrée non lue depuis 30 jours est retirée. Le dossier parent `/var/cache/nginx` doit exister
  (étape nginx de `deploy/bin/mise-en-production.sh`) ; nginx crée `vff-tuiles` au démarrage.
- **Clé** : méthode, hôte, adresse complète (`$request_uri`, version comprise) et compression demandée (`gz` ou
  `brut`, `$vff_tuile_gzip`) : Laravel envoie le corps compressé ou brut selon `Accept-Encoding`.
- **Sans version** (`?v=` absent ou vide, clients de l'API) : ni lue ni gardée (`fastcgi_cache_bypass`,
  `fastcgi_no_cache`), réponse de Laravel avec une minute de cache navigateur.
- **Durée** : celle de Laravel (`Cache-Control`) : un an pour la version actuelle, un jour pour une autre (page
  ouverte avant un recalcul). Une erreur (404, 422, 429, 500) n'est pas gardée (`private` ou sans `max-age`).
- **Requêtes conditionnelles** : PHP reçoit toujours une requête complète (`If-None-Match` et
  `If-Modified-Since` retirés) ; nginx répond 304 lui-même d'après l'ETag gardé.
- **`fastcgi_cache_lock`** : plusieurs visiteurs qui demandent la même tuile froide n'en font calculer qu'une.
- **En-têtes** : `X-RateLimit-Limit` et `X-RateLimit-Remaining` retirés (ils seraient ceux d'un autre visiteur),
  `X-Cache-Status` ajouté (`HIT`, `MISS`, `BYPASS`, `EXPIRED`, `STALE`, `UPDATING`). Une réponse avec `Set-Cookie`
  n'est jamais gardée (règle de nginx) ; les routes de l'API n'en posent pas.
- **Vider le cache** : inutile après un recalcul ou un déploiement, les adresses changent avec les données et avec le
  format des tuiles (`MapTiles::FORMAT`, `TileFields::MAP_FORMAT`, qui entrent dans la version). Les anciennes
  entrées sortent seules (`inactive`, `max_size`).

Contrôle au déploiement : deux appels de la même adresse versionnée, le second doit répondre `X-Cache-Status: HIT`
(une version quelconque suffit : elle est gardée un jour ; la version de la page, `eras[].tiles_version` des props de
`/maps`, donne `max-age=31536000, immutable`). Sans `&v=`, `BYPASS` et `max-age=60`.

```bash
for i in 1 2; do curl -s -o /dev/null -D - -H 'Accept-Encoding: gzip' \
  'https://vff-project.org/api/v1/eras/1930/tiles/5/16/11.mvt?fields=map&v=controle' | grep -iE 'cache-control|x-cache-status'; done
```

### Pourquoi le snippet d'en-têtes est répété

`add_header` n'est hérité d'un niveau supérieur que si la location n'en déclare aucun. Chaque location
qui envoie un fichier inclut donc `vff-security-headers.conf` (HSTS un an sans `includeSubDomains`,
`nosniff`, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy`, `Permissions-Policy`), avec `always` pour
qu'ils figurent aussi sur les 304. Si `SecurityHeaders::HSTS` ou `PERMISSIONS_POLICY` change, mettre ce
fichier à jour. Contrôle : `curl -sI https://vff-project.org/robots.txt` et
`curl -sI https://vff-project.org/` doivent montrer les mêmes cinq en-têtes, chacun une seule fois.

## Relais des vignettes de Commons

Sans relais, les fiches, le journal et les galeries chargent leurs images sur `upload.wikimedia.org` et
`thumb.wikimedia.org`. Le navigateur reçoit alors les cookies tiers de Wikimedia (`WMF-Uniq`,
`NetworkProbeLimit`) et Lighthouse retire environ 20 points en « bonnes pratiques ». Avec
`VFF_COMMONS_PROXY=true`, ces images sont servies par VFF à `/media/commons/<chemin>`
(`CommonsImageController`, `config/commons_proxy.php`) : le serveur les lit sur `upload.wikimedia.org` et les
garde sur disque. L'auteur, la licence et le lien vers la page Commons restent affichés.

Ce qui passe : seulement les vignettes aux largeurs utilisées par VFF (250, 330, 500, 568, 960 et 1 280 px)
et les originaux JPEG, PNG, GIF et WebP, avec un chemin dont les dossiers correspondent à l'empreinte MD5 du
nom du fichier, comme sur Commons. L'hôte lu est toujours `upload.wikimedia.org` en HTTPS, aucune adresse ne
vient de la requête et aucune redirection hors de la liste n'est suivie. Le type est vérifié sur l'en-tête et
sur le contenu : celui de l'extension, ou WebP pour une vignette (Commons convertit certaines vignettes JPEG
en WebP, plus légères). Un SVG n'est jamais servi (Commons en donne des vignettes PNG). Pas de session ni de
cookie sur ces réponses.

**Seuls les fichiers cités par VFF sont servis.** Une forme valable ne suffit pas (le MD5 d'un nom se calcule) :
le nom du fichier doit figurer dans la liste des fichiers que VFF cite, sinon le relais répond 404 (gardé 5
minutes par le navigateur) sans lire le cache ni appeler Commons. La liste est un ensemble précalculé dans
Valkey (clé `commons-allowlist:files` du cache, un `SISMEMBER` par image : aucune requête SQL ni lecture de
fichier au moment de servir). Elle est construite par `php artisan vff:commons-allowlist --refresh` à partir
de `media` (`thumb_url`, `display_url`), `accident_images`, `materials.image`, des articles du journal
(`resources/content/journal/*.md`) et des propositions de contribution en attente ; la clé est le nom du fichier,
quelle que soit la largeur demandée. La tâche planifiée `vff:commons-allowlist` la reconstruit toutes les dix
minutes en production (relais activé, lecture seule de la base, environ 2 secondes pour 56 000 fichiers) ; la
nouvelle liste remplace l'ancienne d'un coup (`RENAME`), et une liste vide ne la remplace jamais. Une image
ajoutée est donc servie au plus tard dix minutes après son entrée en base ; un fichier proposé par un
contributeur est autorisé aussitôt pour l'aperçu. Liste jamais construite (ou cache Valkey vidé) : le relais
répond 503 avec `Retry-After` (pas de 404 que le navigateur garderait) jusqu'au prochain rafraîchissement.
`php artisan vff:commons-allowlist` affiche l'état (nombre, date, adresses retenues par source), avec
`--dry-run` il compte sans rien écrire. Mesure du 22/11/2026 : 56 197 fichiers (112 634 adresses lues), ensemble
de 2,9 Mo dans Valkey, réponse du contrôleur à 0,95 ms au lieu de 0,8 ms (cache chaud, médiane de 1 000).

Réglages (`.env`) :

| Variable                                  | Défaut                     | Rôle                                                      |
| ----------------------------------------- | -------------------------- | --------------------------------------------------------- |
| `VFF_COMMONS_PROXY`                       | `false`                    | Active le relais ; désactivé, `/media/commons/` répond 404 |
| `VFF_COMMONS_PROXY_CACHE_PATH`            | `storage/app/cache/commons` | Dossier du cache (un `.nobackup` y est posé)              |
| `VFF_COMMONS_PROXY_CACHE_MB`              | `2048`                     | Taille maximale du cache                                  |
| `VFF_COMMONS_PROXY_TTL_DAYS`              | `30`                       | Durée de vie d'une vignette, et durée du cache navigateur |
| `VFF_COMMONS_PROXY_REQUESTS_PER_MINUTE`   | `600`                      | Requêtes par minute et par adresse IP                     |
| `VFF_COMMONS_PROXY_UPSTREAM_PER_MINUTE`   | `300`                      | Lectures sur Commons par minute pour tout le serveur      |
| `VFF_COMMONS_PROXY_UPSTREAM_PER_CLIENT`   | `120`                      | Les mêmes lectures, par adresse IP du visiteur            |
| `VFF_COMMONS_PROXY_MAX_BYTES`             | `8388608`                  | Poids maximal d'une image                                 |
| `VFF_COMMONS_PROXY_ACCEL_REDIRECT`        | vide                       | `/_commons/` en production : nginx envoie le fichier      |

Place disque : une vignette de 500 px pèse 65 Ko en moyenne et une de 1 280 px environ 330 Ko (échantillons
de 25 et 9 images, 22/11/2026). Le site affiche environ 71 000 vignettes de 500 px, soit 4,6 Go si toutes
étaient vues, et la visionneuse en ouvre en 1 280 px à la demande. 2 Go suffisent pour les pages les plus
lues ; prévoir 6 Go pour garder presque toutes les galeries.

Limite de Commons : Wikimedia refuse (429) une partie des vignettes absentes de son propre cache quand on
les demande vite (16 refus sur 25 vignettes de 1 280 px lues à 2,5 par seconde, le 22/11/2026 ; aucun sur
25 vignettes de 500 px, déjà calculées). Le relais s'arrête alors de lire Commons pendant le délai demandé
(`Retry-After`, 30 s par défaut, 5 min au plus), sert les copies qu'il a, même périmées, et répond 429 pour
les autres. Tous les visiteurs passent par la même adresse du serveur : surveiller ces 429 les premiers
jours, et baisser `VFF_COMMONS_PROXY_UPSTREAM_PER_MINUTE` s'ils sont fréquents. La tâche planifiée `vff:commons-cache-prune` (toutes les
heures, en production, relais activé) retire les vignettes périmées puis les plus anciennes au-delà de la
taille maximale, jusqu'à revenir à 90 %. Le relais fait aussi ce nettoyage, de temps en temps, après une
réponse. Le cache se reconstruit seul : il n'a pas besoin de sauvegarde.

Le dossier du cache doit être accessible en écriture par PHP-FPM et en lecture par nginx. Après
activation, la politique de sécurité du contenu (`img-src`) ne cite plus `upload.wikimedia.org` ni
`thumb.wikimedia.org` (`ContentSecurityPolicy::imageSources`).

## Temps réel (Laravel Reverb)

Le suivi des contributions en direct (`docs/API.md`, section « Temps réel ») est désactivé tant que la
production n'a pas de serveur temps réel. Pour l'activer :

1. **Processus Reverb** : `php artisan reverb:start` (il écoute `REVERB_SERVER_HOST:REVERB_SERVER_PORT`,
   par défaut `127.0.0.1:8080`), lancé et relancé par le superviseur du serveur (unité systemd prête dans
   `deploy/systemd/production/vff-reverb.service`, `docs/DEPLOIEMENT-SERVICES.md`), comme le travailleur de file d'attente `php artisan queue:work`, qui envoie les
   événements. Après un déploiement : `php artisan reverb:restart`.
2. **`.env` de production** (modèle dans `.env.example`) :
   - `REALTIME_ENABLED=true` et `BROADCAST_CONNECTION=reverb` ;
   - `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET` : valeurs aléatoires propres au serveur (la clé
     est publique, le secret ne quitte jamais le serveur) ;
   - `REVERB_HOST=127.0.0.1`, `REVERB_PORT=8080`, `REVERB_SCHEME=http` : Laravel publie directement
     auprès de Reverb, sans passer par nginx ;
   - `REALTIME_CLIENT_HOST=vff-project.org`, `REALTIME_CLIENT_PORT=443`, `REALTIME_CLIENT_SCHEME=https` :
     l'adresse qu'ouvre le navigateur, celle de nginx ; la CSP l'admet d'elle-même
     (`wss://vff-project.org`) ;
   - plusieurs serveurs Reverb : `REVERB_SCALING_ENABLED=true`, ils se relaient les messages par Valkey
     (connexion `REDIS_*`).
3. **nginx** : décommenter `include /etc/nginx/snippets/vff-reverb.conf;` dans le bloc `vff-project.org`.
   Seul `/app/` (la connexion WebSocket) est transmis à Reverb ; son API HTTP (`/apps/…`) reste locale.
   Une adresse IP garde au plus 20 connexions WebSocket ouvertes (`limit_conn vff_websocket`, zone déclarée
   en tête du site) : Reverb n'a qu'un plafond global, `REVERB_APP_MAX_CONNECTIONS` : 1000 connexions simultanées
   par défaut (`config/reverb.php`, valeur du `.env.example`), jamais illimité ; à relever si le site a plus de
   1000 lecteurs en direct au même moment.
4. `php artisan config:cache`, puis rechargement de PHP-FPM et de nginx.

Contrôle : `curl --http1.1 -s -o /dev/null -w '%{http_code}\n' -H 'Connection: Upgrade' -H 'Upgrade: websocket' -H
'Sec-WebSocket-Version: 13' -H 'Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==' -H 'Origin: https://vff-project.org'
https://vff-project.org/app/<REVERB_APP_KEY>` doit répondre `101`. Reverb répond aussi `101` à une origine
étrangère, puis envoie `pusher:error` (code 4009, `Origin not allowed`) et ferme : le refus se lit dans le premier
message, pas dans le code HTTP. Sur `/validate`, la liste se met à jour quand un autre validateur approuve une
contribution.

Droits et connexions : un canal privé n'est autorisé qu'à l'abonnement. Quand un compte est suspendu, change de
rôle ou est supprimé, le site demande à Reverb de couper ses connexions (`terminate_connections`, par l'API HTTP
locale de Reverb, donc `REVERB_HOST` et `REVERB_PORT` doivent joindre Reverb depuis PHP-FPM). Le navigateur se
reconnecte et redemande ses canaux, que `/broadcasting/auth` refuse alors. Le navigateur s'identifie auprès de Reverb
par `/broadcasting/user-auth` (seul le numéro du compte est signé). Seuls les canaux privés sont autorisés :
`presence-…` et `private-encrypted-…` répondent 403.

## Contrôle de la syntaxe

Fait avec l'image officielle, configuration montée en lecture seule et certificats factices :

```bash
T=$(mktemp -d); touch "$T/.nobackup"; mkdir -p "$T/confd" "$T/vffopt" "$T/tls"
cp deploy/nginx/vff-project.org.conf "$T/confd/"
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=vff-project.org \
  -keyout "$T/tls/privkey.pem" -out "$T/tls/fullchain.pem"
podman run --rm --network=none \
  -v "$T/confd:/etc/nginx/conf.d:ro,Z" -v "$PWD/deploy/nginx/snippets:/etc/nginx/snippets:ro,Z" \
  -v "$T/vffopt:/etc/nginx/vff-optional:ro,Z" -v "$T/tls:/etc/letsencrypt/live/vff-project.org:ro,Z" \
  docker.io/library/nginx:1.30-alpine nginx -t
```

Résultat attendu : `syntax is ok` et `test is successful` (plus d'avertissement `ssl_stapling` depuis que l'agrafage
OCSP est désactivé). Un essai avec un faux `public/` a aussi vérifié les en-têtes, les
caches, les redirections 301 et les journaux (adresse tronquée, `/up` absent, requête retirée du chemin).
Les chemins PHP-FPM et PMTiles n'ont pas pu être essayés sans serveur PHP : à contrôler au déploiement.

## Contrôles au déploiement

```bash
curl -sI https://vff-project.org/build/assets/<un fichier>.js   # immutable + 5 en-têtes de sécurité
curl -sI https://vff-project.org/sw.js                          # no-cache
curl -sI -H 'Accept-Encoding: gzip' 'https://vff-project.org/api/v1/eras/2030/tiles/5/16/11.mvt?fields=map&v=x'   # X-Cache-Status MISS puis HIT, sans X-RateLimit-*
curl -s -o /dev/null -w '%{http_code}\n' -r 0-16383 https://vff-project.org/basemap/<archive>.pmtiles   # 206
curl -sI https://vff-project.org/up/details                     # 401 sans jeton
curl -sI https://vff-project.org/media/commons/thumb/3/31/Parking_a%C3%A9rien_de_la_gare_st-Jean_%C3%A0_Bordeaux.jpg/500px-Parking_a%C3%A9rien_de_la_gare_st-Jean_%C3%A0_Bordeaux.jpg   # fichier cité : 200 image/jpeg, sandbox, sans Set-Cookie
curl -s -o /dev/null -w '%{http_code}\n' https://vff-project.org/media/commons/7/79/CFA-Morlaix.jpg   # bonne forme mais non cité : 404
curl -s -o /dev/null -w '%{http_code}\n' https://vff-project.org/_commons/x  # 404 (location interne)
curl -s -o /dev/null -w '%{http_code}\n' -X POST -H 'Content-Type: application/json' \
  --data-binary @gros-fichier.json https://vff-project.org/graphql   # 413 au-delà de 2 Mio
```

Planificateur : poser `schedule:run` chaque minute (minuteur systemd `deploy/systemd/production/`, `docs/DEPLOIEMENT-SERVICES.md`), puis
vérifier que `checks.scheduler.status` de `/up/details` (avec le jeton) passe à `ok`.

Tout le reste (Reverb, file, planificateur, `deploy/bin/verify-production.sh`) : `docs/DEPLOIEMENT-SERVICES.md`.
