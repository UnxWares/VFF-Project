# Mise en production sous Podman

Ce document est le parcours de mise en ligne de VFF sur le serveur de production (Debian 13, 3 cœurs, 9,7 Go de
mémoire, 50 Go de disque, IPv4 45.152.70.72 derrière une traduction d'adresse vers 10.1.1.204, IPv6
2a12:5840:2411:74f:1:1ff:fe4a:f). Tout tourne en conteneurs Podman décrits par `deploy/podman/compose.yaml`. Les
réglages et leurs raisons viennent du parcours précédent (`docs/MISE-EN-PRODUCTION.md`, `docs/DEPLOIEMENT-NGINX.md`,
`docs/DEPLOIEMENT-SERVICES.md`, `docs/PLANIFICATION.md`, `docs/SAUVEGARDE.md`), éprouvé le 11/12/2026.

Règle de prudence (incident du 28/10/2026), valable pour chaque commande : jamais de `rsync --delete` ni d'option de
suppression de rsync, de `rm -r`, de `find -delete`, ni de `mv` en masse vers un chemin construit à partir d'une
variable. Les scripts de `deploy/podman/bin/` ne suppriment rien : un fichier remplacé est d'abord copié dans
`/var/backups/vff-config/`, une image ou un conteneur ancien reste jusqu'au ménage fait à la main.

## Architecture

```
                     Internet (IPv4 et IPv6)
                              │  80/TCP, 443/TCP, 443/UDP (HTTP/3)        22/TCP (SSH, clé seulement)
                              ▼
  ┌──────────── hôte Debian 13 ──────────────────────────────────────────────────────────────────────┐
  │ nftables : table inet filtre (entrée refusée sauf 22, 80, 443), chaînes vff_*, table vff_sortie,    │
  │            tables du bouncer CrowdSec (adresses bannies), table de Podman                           │
  │                                                                                                      │
  │ CrowdSec (hôte) : journaux SSH et Traefik, AppSec 127.0.0.1:7422, API locale 127.0.0.1:8080        │
  │        ▲ décisions / analyse de chaque requête                                                     │
  │  ┌─────┴──────────────┐                                                                              │
  │  │ vff-traefik        │ réseau de l'hôte, utilisateur 65532, seule capacité NET_BIND_SERVICE,        │
  │  │ TLS Let's Encrypt  │ plugin CrowdSec local, limites de débit, HSTS, www -> nom nu                 │
  │  └─────┬──────────────┘                                                                              │
  │        │ http://127.0.0.1:8081                                                                       │
  │  ┌─────▼──────┐ vff-web  ┌────────────┐ vff-front ┌─────────────┐                                    │
  │  │ vff-nginx  ├─────────►│ vff-php    │◄──────────┤ vff-reverb  │ (WebSocket /app/)                  │
  │  │ statiques, │ FastCGI  │ PHP-FPM    │           └──────┬──────┘                                    │
  │  │ X-Accel    │ :9000    └─────┬──────┘                  │                                           │
  │  └────────────┘                │ vff-donnees (interne, sans sortie)                                  │
  │        ┌───────────────────────┼─────────────────────────┼───────────────────┐                      │
  │  ┌─────▼──────┐ ┌──────────────▼─┐ ┌──────────────┐ ┌────▼─────────┐ ┌──────▼───────┐               │
  │  │vff-postgres│ │vff-valkey-file │ │vff-valkey-   │ │ vff-queue    │ │ vff-schedule │               │
  │  │PostGIS 18  │ │noeviction, AOF │ │cache (LRU)   │ │ queue:work   │ │ schedule:work│               │
  │  └────────────┘ └────────────────┘ └──────────────┘ └──────┬───────┘ └──────┬───────┘               │
  │                                         vff-sortie : php, file, planificateur ─► 443, 465, 587      │
  └──────────────────────────────────────────────────────────────────────────────────────────────────────┘
```

| Conteneur | Image | Utilisateur | Réseaux | Particularités |
| --- | --- | --- | --- | --- |
| `vff-traefik` | `traefik:v3.8.3` (condensé) | 65532, pas d'espace de noms (réseau de l'hôte) | hôte | 80, 443 TCP et UDP ; tableau de bord coupé ; fournisseur fichier seulement |
| `vff-nginx` | `localhost/vff-web:<commit>` (nginx 1.30.9 alpine-slim) | 101 (+ groupe 82) | vff-web, vff-front | publié sur `127.0.0.1:8081` seulement |
| `vff-php` | `localhost/vff-app:<commit>` (PHP 8.5.14 FPM alpine) | 82 (www-data) | vff-front, vff-donnees, vff-sortie | pool web restreint (`disable_functions`, `open_basedir`) |
| `vff-queue`, `vff-schedule` | `vff-app` | 82 | vff-donnees, vff-sortie | `queue:work`, `schedule:work` |
| `vff-reverb` | `vff-app` | 82 | vff-front, vff-donnees | `reverb:start` sur 8080 |
| `vff-postgres` | `postgis/postgis:18-3.7-alpine` (condensé) | 70 | vff-donnees | `postgresql.conf` et `pg_hba.conf` du dépôt |
| `vff-valkey-file`, `vff-valkey-cache` | `valkey:9.2.2-alpine3.25` (condensé) | 999 | vff-donnees | file en `noeviction` et AOF ; cache en `allkeys-lru` sans disque |
| `vff-migrations` (ponctuel) | `vff-app` | 82 | vff-donnees | seul à porter le rôle propriétaire de la base |

Durcissement de chaque conteneur (contrôlé par `verifier.sh`) : espace de noms utilisateur propre (`userns: auto` : le
root d'un conteneur est un utilisateur sans droit de l'hôte, différent pour chaque conteneur), système de fichiers en
lecture seule avec `/tmp` en mémoire, aucune capacité, `no-new-privileges`, limites de mémoire et de processus,
journaux dans journald. Les données sont des dossiers de `/srv/vff/donnees` montés en « idmap » : sur le disque, leurs
propriétaires restent ceux du conteneur (70 PostgreSQL, 82 PHP, 101 nginx, 999 Valkey), quel que soit l'espace de
noms tiré au sort. Aucun secret dans l'image ni dans l'environnement des conteneurs : `.env`, mots de passe et
configuration de Valkey sont des secrets Podman montés en fichiers lisibles par le seul utilisateur du conteneur.

### Choix et écarts justifiés

- **Podman rootful** : seule façon simple d'avoir l'adresse réelle des clients (CrowdSec, limites de débit) et la
  double pile IPv4/IPv6 sur les ports 80 et 443. L'espace de noms utilisateur de chaque conteneur rend le root du
  conteneur sans pouvoir sur l'hôte.
- **podman-compose plutôt que docker-compose** (`podman compose` passe par lui, `/etc/containers/containers.conf.d/50-vff.conf`) :
  docker-compose parle à Podman par un socket d'API qui donne le contrôle de tout l'hôte ; podman-compose appelle
  `podman` directement, sans socket. docker-compose (2.26 de Debian) perdait en plus l'option de montage `idmap`.
  podman-compose 1.3 ne la connaît pas non plus : elle passe par le champ `bind.selinux` du fichier compose, recopié tel
  quel dans l'option `-v` (contrôlé par `verifier.sh`). Le socket `podman.socket` est coupé.
- **Traefik sans espace de noms utilisateur** : partager le réseau de l'hôte et ouvrir les ports 80 et 443 exige la
  capacité `NET_BIND_SERVICE` dans l'espace de noms initial. Traefik tourne donc sous l'utilisateur 65532 (compte
  système `vff-traefik` de l'hôte, sans connexion), avec cette seule capacité, en lecture seule. C'est le seul processus
  exposé ; il ne voit ni la base, ni les secrets de l'application.
- **nginx gardé derrière Traefik** : sa configuration éprouvée (X-Accel-Redirect du fond PMTiles et du relais Commons,
  cache disque des tuiles, en-têtes des fichiers statiques, journaux anonymisés) est reprise presque telle quelle
  (`deploy/podman/nginx/`) ; Traefik fait TLS, HTTP/3, CrowdSec et les limites de débit.
- **CrowdSec sur l'hôte** (dépôt officiel épinglé par l'empreinte de sa clé, `6A89 E3C2 303A 901A 8899 71D3 376E D532 6E93 CD0C`) :
  il lit journald (SSH) et le journal de Traefik, et son bouncer nftables bannit au niveau du pare-feu. Le dépôt ne
  fournit que CrowdSec et son bouncer (`/etc/apt/preferences.d/vff-crowdsec`) ; leurs correctifs passent par les mises
  à jour automatiques.
- **WAF** : CrowdSec AppSec (moteur Coraza) interrogé par le plugin de Traefik pour chaque requête, corps compris
  (12 Mo). Patchs virtuels de CrowdSec et règles génériques **bloquants** ; OWASP CRS **hors bande** (la requête passe,
  une adresse qui récidive est bannie) : en blocage, le CRS donnerait des faux positifs sur l'API REST et GraphQL. Pas de
  second WAF Coraza : mêmes règles, doublons de faux positifs. Le plugin est une copie relue et épinglée
  (`deploy/podman/traefik/plugins-local/`, v1.8.5, archive de la version : sha256
  `aad878b5a1ff9e2e6dd1258748b57479a50ba39b03558598ffff13d0a69829ad`), jamais téléchargé au démarrage.
- **Fichiers statiques et données de la carte en cache sans AppSec** (24/12/2026) : les routeurs `vff-statique`
  (`/build/assets/`, `/icons/`, `/i18n/`, `/basemap/`, `/media/commons/`) et `vff-tuiles` (tuiles des tracés, gares
  d'une ère), en lecture seule (GET, HEAD), passent par le middleware `crowdsec-bannis` : adresses bannies refusées,
  journal de Traefik toujours lu par CrowdSec, mais pas d'inspection AppSec. Une page en demande des dizaines, qui
  attendaient chacune AppSec (premier octet à 14 ms par Traefik contre 1 ms à nginx). Ces adresses sont des fichiers
  servis tels quels ou des réponses en cache dont l'adresse est entièrement validée, sans corps ni cookie lu ; les
  patchs virtuels visent les chemins applicatifs (pages, API, GraphQL, formulaires, connexion), qui gardent AppSec.
- **AppSec injoignable** (redémarrage ou mise à jour de CrowdSec) : le site reste ouvert, les bannissements gardés en
  mémoire par le plugin continuent de s'appliquer, et l'échec de l'unité déclenche une alerte. Pour tout refuser tant
  qu'AppSec ne répond pas : `crowdsecAppsecUnreachableBlock: true` dans `deploy/podman/traefik/dynamique/vff.yml`
  (chaque mise à jour de CrowdSec coupe alors le site quelques secondes).
- **Images construites sur le serveur** (jamais sur un poste), sur le réseau `vff-sortie` : les téléchargements de la
  construction (Alpine, Composer, pnpm, PECL) passent par le même filtrage de sortie que les conteneurs (HTTPS seulement).
  phpredis est pris à version fixe (6.3.0) : sans elle, l'installeur d'extensions interroge PECL en HTTP clair.
- **PostgreSQL sans `no-new-privileges`** : avec cette option, toute connexion par le socket du conteneur (psql,
  pg_isready, le script d'initialisation) reste bloquée à l'étape d'authentification (reproduit avec cinq conteneurs
  d'essai, cause non trouvée). Le risque que l'option couvre (un binaire setuid) est nul ici : utilisateur 70, aucune
  capacité, système de fichiers en lecture seule, espace de noms utilisateur propre.
- **Traefik** refuse en plus les en-têtes dont le nom imite un autre (`X_Forwarded_For`, `aliasHeadersStrategy:
  delete`) et les caractères encodés ambigus dans le chemin (`%2F`, `%5C`, `%00`, `%3B`, `%3F`, `%23` : réponse 400).
- **L'unité `vff-pile.service`** démarre et arrête les conteneurs tels que `deployer.sh` les a créés (`podman compose
  start` / `stop`), sans jamais les recréer : un `compose.yaml` modifié n'est appliqué que par un déploiement.

## Ce que Baptiste doit fournir

| Quoi | Pour | Sans lui |
| --- | --- | --- |
| Relais SMTP de la messagerie d'UnxWares (Hetzner) : hôte, port, utilisateur, mot de passe ; boîtes `contact@`, `privacy@`, `security@` | courriels du site, alertes | `MAIL_MAILER=log` : rien ne part ; alertes écrites dans journald seulement |
| Compartiment de sauvegarde (Infomaniak Swiss Backup) : URL, clés S3 ; phrase de passe restic rangée dans le coffre | copie hors du serveur | sauvegarde locale seulement (une seule copie, sur le même disque) |
| Décision HSTS `preload` | inscription dans les navigateurs | HSTS d'un an avec `includeSubDomains`, sans `preload` |
| Choix du stockage immuable des sauvegardes (voir « Sauvegardes immuables ») | protection contre un serveur compromis | la clé S3 du serveur peut effacer le dépôt |
| Adresse IPv4 du poste si la box en change | liste blanche de CrowdSec | ne sert qu'à éviter un bannissement de l'administrateur |
| Inscription à la console CrowdSec (compte) | tableau de bord, listes de blocage en plus | aucune : la liste communautaire marche sans compte |
| Une autre machine pour Kener (page d'état) | surveillance indépendante du serveur | rien ne surveille le site de l'extérieur |

## DNS (posé et signé par DNSSEC le 24/12/2026)

| Nom | Type | Valeur | Rôle |
| --- | --- | --- | --- |
| `vff-project.org` | A | `45.152.70.72` | site, IPv4 |
| `vff-project.org` | AAAA | `2a12:5840:2411:74f:1:1ff:fe4a:f` | site, IPv6 |
| `www.vff-project.org` | CNAME | `vff-project.org.` | redirigé vers le nom nu (301) |
| `vff-project.org` | CAA | `0 issue "letsencrypt.org"`, `0 issuewild ";"`, `0 iodef "mailto:contact@vff-project.org"` | seul Let's Encrypt émet, aucun certificat joker |
| `vff-project.org` | CAA (à ajouter) | `0 issue "letsencrypt.org; accounturi=<URI du compte ACME>; validationmethods=http-01"` | réserve l'émission au compte de ce serveur (URI dans le rapport de mise en production) |
| `vff-project.org` | TXT | `v=spf1 -all` tant que la messagerie n'existe pas, puis `v=spf1 mx <relais> -all` | courriel |
| `_dmarc.vff-project.org` | TXT | `v=DMARC1; p=reject` (puis `rua=mailto:contact@vff-project.org`) | courriel |
| `vff-project.org` | MX | `10 <serveur de réception d'UnxWares chez Hetzner>.` (absent) | réception de `contact@`, `privacy@`, `security@` |
| `<sélecteur>._domainkey` | TXT | clé DKIM donnée par la messagerie (absente) | signature des courriels |
| `erreurs.vff-project.org` | A, AAAA | mêmes adresses que le site (GlitchTip, plus tard) | suivi des erreurs |
| `status.vff-project.org` | A, AAAA | adresses de la machine de Kener (plus tard) | page d'état |

Contrôle : `dig +short A vff-project.org @1.1.1.1`, `dig +short AAAA vff-project.org @1.1.1.1`,
`dig +dnssec vff-project.org SOA` (drapeau `ad` avec un résolveur validant), `dig CAA vff-project.org`.

## Le parcours

Chaque étape donne la commande, le contrôle et le retour arrière. Toutes se lancent sur le serveur (`ssh vff-prod`),
en root par `sudo`, depuis le dépôt cloné dans `/srv/vff/code`.

### 0. Durcissement de base (fait le 24/12/2026)

`deploy/bin/durcir-serveur.sh` : SSH par clé seulement, sans root ni redirection ; nftables (entrée refusée sauf SSH
limité, 80, 443, ICMP ; transfert refusé) ; LLMNR et mDNS coupés ; réglages réseau ; mises à jour de sécurité
automatiques. Sa table de base se termine désormais par `include "/etc/nftables.d/*.nft"` (ajouts de VFF).

### 1. Code

```bash
sudo install -d -m 0711 /srv/vff
sudo git clone https://github.com/UnxWares/VFF-Project.git /srv/vff/code
```

Le dépôt est public : pas de clé de déploiement. `deployer.sh` le met ensuite à la version voulue.

### 2. Hôte : `installer-hote.sh`

```bash
sudo /srv/vff/code/deploy/podman/bin/installer-hote.sh            # tout ; --liste pour les étapes
sudo /srv/vff/code/deploy/podman/bin/installer-hote.sh parefeu    # une seule
```

| Étape | Ce qu'elle pose | Contrôle | Retour arrière |
| --- | --- | --- | --- |
| `paquets` | Podman 5.4, crun, netavark, aardvark-dns, podman-compose, skopeo, restic, zstd, auditd, AIDE, Lynis, debsums, needrestart, msmtp ; retire docker-compose, coupe `podman.socket` | `podman info` | `apt purge` du paquet |
| `podman` | journald pour les journaux, podman-compose comme fournisseur, plage `containers` de `/etc/subuid` et `/etc/subgid` (userns auto) | `grep containers /etc/subuid` | copie dans `/var/backups/vff-config/` |
| `reseaux` | `vff-front` (10.89.20.0/24, interne), `vff-donnees` (10.89.21.0/24, interne), `vff-sortie` (10.89.22.0/24), `vff-web` (10.89.23.0/24) | `podman network ls` | `podman network rm <nom>` (pile arrêtée) |
| `parefeu` | `/etc/nftables.d/10-vff-chaines.nft`, `20-vff-sauts.nft`, `30-vff-sortie.nft`, include dans `/etc/nftables.conf` ; **retour arrière automatique dans 10 minutes** | nouvelle connexion SSH, puis `sudo systemctl stop vff-retour-parefeu.timer` | automatique, ou `/usr/local/sbin/vff-retour-parefeu-conteneurs` |
| `noyau` | `/etc/sysctl.d/95-vff-noyau.conf`, `/etc/modprobe.d/vff-modules.conf`, pas de vidage mémoire | `sysctl kernel.yama.ptrace_scope` | renommer le fichier, `sysctl --system` |
| `complements` | suggestions de Lynis : `login.defs` (masque 027, durée des mots de passe), bannière, droits de `grub.cfg` et des dossiers de cron, debsums hebdomadaire | relancer Lynis | copies dans `/var/backups/vff-config/` |
| `journaux` | journald persistant, 3 Go au plus, 12 mois au plus | `journalctl --disk-usage` | renommer `/etc/systemd/journald.conf.d/90-vff.conf` |
| `audit` | `/etc/audit/rules.d/90-vff.rules` (sudo, SSH, comptes, configuration, binaires, modules, heure) | `auditctl -l`, `ausearch -k sudo -i` | renommer le fichier, `augenrules --load` |
| `dossiers` | `/srv/vff/{donnees,import,config,sauvegardes}`, `/etc/vff/secrets` (700), compte `vff-traefik` | `ls -ln /srv/vff/donnees` | aucun |
| `crowdsec` | dépôt épinglé, CrowdSec 1.8, bouncer nftables, collections (Linux, SSH, Traefik, CVE HTTP, AppSec : patchs virtuels, règles génériques, CRS), acquisitions, profils, liste blanche, clé du bouncer de Traefik | `cscli metrics`, `cscli bouncers list` | `systemctl disable --now crowdsec crowdsec-firewall-bouncer` |
| `logrotate` | journal d'accès de Traefik, 14 jours | `logrotate --debug /etc/logrotate.d/vff-traefik` | renommer le fichier |
| `unites` | `vff-pile.service` (activée : démarre et arrête la pile déployée) ; sauvegarde, alertes, export des journaux (posés, non activés) | `systemctl is-enabled vff-pile` | `systemctl disable vff-pile` |
| `aide` | base initiale d'AIDE, `dailyaidecheck.timer` | `systemctl list-timers dailyaidecheck.timer` | `systemctl disable --now dailyaidecheck.timer` |

### 3. Déploiement : `deployer.sh`

```bash
sudo /srv/vff/code/deploy/podman/bin/deployer.sh --ref origin/main --acme essai       # certificat d'essai
sudo /srv/vff/code/deploy/podman/bin/deployer.sh --ref origin/main --acme production  # une fois tout vert
```

1. met `/srv/vff/code` sur la version demandée (détachée) ;
2. construit `localhost/vff-app:<commit>` et `localhost/vff-web:<commit>` si elles manquent (environ 10 minutes la
   première fois, 3 cœurs) ;
3. crée une fois les secrets (`openssl rand` dans `/etc/vff/secrets`, root, 600 : `APP_KEY`, mots de passe de
   PostgreSQL et de Valkey, clés de Reverb, jeton de `/up/details`), assemble le `.env` (modèle
   `deploy/podman/app/app.env.modele`, puis `/etc/vff/vff.env`, puis les secrets) et les remet en secrets Podman ;
   écrit `/srv/vff/config/security.txt` (expiration à un an) ;
4. démarre PostgreSQL et Valkey, applique `deploy/podman/postgres/droits.sql` ;
5. sauvegarde contrôlée si la base contient déjà des données, puis migrations sous le rôle propriétaire ;
6. recrée les conteneurs de l'application, contrôle `/up` par nginx et par Traefik ; en cas d'échec, revient tout seul
   à l'image précédente ;
7. lance détaché `deploy/podman/bin/prechauffer.sh` (aussi après chaque démarrage du serveur, par `demarrer-pile.sh`) :
   les pages les plus vues demandées une à une à nginx, puis les tuiles des petits zooms de l'ère actuelle si elles
   manquent au cache ; résumé dans `journalctl -t vff-prechauffage`.

PHP-FPM garde ses connexions à PostgreSQL d'une page à l'autre (`DB_PERSISTENT=true` dans le modèle du `.env`,
`config/database.php`) : une connexion neuve et son catalogue à relire coûtaient 230 à 280 ms à une grande fiche de ligne.

- Contrôle : `sudo /srv/vff/code/deploy/podman/bin/verifier.sh` (« bilan : 0 échec(s) »).
- Retour arrière : `sudo /srv/vff/code/deploy/podman/bin/deployer.sh --retour` (version précédente, images gardées).
  Si une migration a changé le schéma : restaurer la sauvegarde faite juste avant (« Restaurer » plus bas), puis
  `--retour`. Jamais `migrate:rollback` en production.
- Certificat : `--acme essai` d'abord (Let's Encrypt staging : pas de limite consommée, certificat non reconnu), puis
  `--acme production`. Traefik ne redemande pas de certificat pour un nom qui en a déjà un, même d'essai : au passage en
  production, `deployer.sh` met de côté (renomme) `acme-essai.json`. La configuration dynamique de Traefik est écrite
  par `deployer.sh` dans `/srv/vff/config/traefik/dynamique/vff.yml` depuis le modèle du dépôt (résolveur choisi).
  Le compte ACME est dans `/srv/vff/donnees/traefik/acme.json` (600, `vff-traefik`) ; son URI sert au CAA
  `accounturi` : `sudo jq -r '.le.Account.Registration.uri' /srv/vff/donnees/traefik/acme.json`. Certificat de
  production obtenu le 24/12/2026 (Let's Encrypt, `vff-project.org` et `www.vff-project.org`, jusqu'au 24/03/2027,
  renouvelé seul par Traefik) ; compte `https://acme-v02.api.letsencrypt.org/acme/acct/4155522856`.
- Coupure : `deployer.sh` recrée toute la pile dans l'ordre des dépendances (podman-compose recrée tout dès que la
  configuration ou la version change, et un service requis par d'autres ne peut pas être recréé seul) : une demi-minute
  environ, données intactes.

### 4. Données (le coordinateur)

Script : `sudo deploy/podman/bin/charger-donnees.sh --dump <dump> --fond <archive.pmtiles>` (empreinte, site arrêté, base actuelle RENOMMÉE en `vff_avant_chargement_<date>`, base neuve par `droits.sql`, restauration sous `vff_owner` sans les objets du superutilisateur : extensions et leurs commentaires, données de `spatial_ref_sys` et du schéma `topology`, comptes de lignes, fond de carte et `/etc/vff/vff.env`), puis `deployer.sh`. Le détail à la main :

Le dump de production (`deploy/bin/preparer-dump-production.sh`) et l'archive du fond de carte sont copiés sur le
serveur, jamais construits dessus.

```bash
# Dump : dans le dossier d'import, monté en lecture seule dans vff-postgres.
sudo install -m 644 /tmp/vff-production.dump /srv/vff/import/
cd /srv/vff/import && sha256sum -c /tmp/vff-production.dump.sha256
sudo podman exec vff-postgres pg_restore -U postgres --dbname=vff --no-owner --role=vff_owner --no-privileges \
    --exit-on-error --jobs=3 /import/vff-production.dump
sudo /srv/vff/code/deploy/podman/bin/deployer.sh --ref origin/main --sans-construction   # droits, migrations restantes
# Fond de carte : propriétaire 82:82 (PHP), lisible par nginx (groupe).
sudo install -o 82 -g 82 -m 640 /tmp/france-20261120.pmtiles /srv/vff/donnees/storage/app/data/pmtiles/
sudo -e /etc/vff/vff.env     # VFF_BASEMAP_ONLINE=true, VFF_BASEMAP_ARCHIVE=france-20261120.pmtiles
sudo /srv/vff/code/deploy/podman/bin/deployer.sh --ref origin/main --sans-construction
```

`pg_restore` sous `--role=vff_owner` : les tables appartiennent au propriétaire, les extensions (créées d'avance par
`droits.sql`) à `postgres`. Retour arrière : la base est neuve ; la renommer (`ALTER DATABASE vff RENAME TO
vff_essai_<date>`) plutôt que la supprimer, puis relancer `deployer.sh` (qui recrée une base vide).

### 5. Sauvegarde (à activer quand les clés arrivent)

```bash
sudo install -m 600 /srv/vff/code/deploy/podman/sauvegarde/sauvegarde.env.exemple /etc/vff/sauvegarde.env
sudo -e /etc/vff/sauvegarde.env                     # RESTIC_REPOSITORY, clés S3, HEARTBEAT_URL
( umask 077; openssl rand -base64 48 | sudo tee /etc/vff/secrets/restic_password >/dev/null )   # copie dans le coffre
sudo /srv/vff/code/deploy/podman/bin/sauvegarder.sh  # premier passage, à la main
sudo systemctl enable --now vff-sauvegarde.timer     # puis chaque nuit à 3 h 15
```

Voir « Sauvegardes » plus bas.

### 6. Alertes par courriel (à activer quand le relais SMTP arrive)

```bash
sudo install -m 600 /dev/null /etc/vff/alertes.env && sudo -e /etc/vff/alertes.env
#   SMTP_HOTE=…  SMTP_PORT=587  SMTP_UTILISATEUR=…  SMTP_CHIFFREMENT=starttls
#   ALERTE_EXPEDITEUR=alertes@vff-project.org  ALERTE_DESTINATAIRE=…
sudo install -m 600 /dev/null /etc/vff/secrets/smtp_password && sudo -e /etc/vff/secrets/smtp_password
sudo /srv/vff/code/deploy/podman/bin/activer-alertes.sh
```

Alertes posées : connexion SSH réussie et usage de `sudo` (un courriel par lot de 5 minutes), bannissement par CrowdSec
(plugin courriel de CrowdSec), échec de n'importe quelle unité systemd (`OnFailure=` posé pour tous les services).
Contrôle : le courriel d'essai arrive. Retour arrière : renommer `/etc/systemd/system/service.d/90-vff-alerte.conf`,
`systemctl disable --now vff-alertes-journal.timer`, recommenter `notifications` dans `/etc/crowdsec/profiles.yaml`.

### 7. Envoi des journaux hors du serveur (préparé, non activé)

`vff-journaux-export.timer` envoie chaque nuit les journaux de la veille (journald, format d'export, zstd) dans le dépôt
restic de la sauvegarde (étiquette `vff-journaux`). À activer avec la sauvegarde : `sudo systemctl enable --now
vff-journaux-export.timer`. Une autre cible (rsyslog vers un collecteur) se poserait dans
`/etc/systemd/journald.conf.d/` avec `ForwardToSyslog=yes` et un rsyslog vers l'adresse donnée.

## Contrôles : `verifier.sh`

```bash
sudo /srv/vff/code/deploy/podman/bin/verifier.sh            # ne change rien
sudo /srv/vff/code/deploy/podman/bin/verifier.sh --bannir   # bannit 2 minutes l'adresse du serveur, vérifie, lève
```

Il vérifie : la surface réseau (rien d'autre que 22, 80, 443 en public, aucun service interne publié) ; les tables
nftables ; pour chaque conteneur l'état, la lecture seule, les capacités, `no-new-privileges`, l'espace de noms
utilisateur, l'utilisateur, l'image épinglée ; les montages idmap ; le pool web de PHP-FPM par une vraie requête
FastCGI (`exec` et `proc_open` bloqués, `open_basedir`, `/etc/passwd` illisible) ; les droits du rôle `vff_app`
(table temporaire permise, `CREATE TABLE`, `TRUNCATE`, `ALTER`, `DROP` refusés) ; HTTPS en IPv4 et IPv6, HSTS une
seule fois, en-têtes, CSP, HTTP/3 annoncé, TLS 1.1 refusé, SNI strict, redirections, chemins interdits,
`security.txt` ; les pages, l'API, GraphQL, le WebSocket, un dépôt de 5 Mo ; la file, le planificateur, Valkey ;
CrowdSec et AppSec (attaques d'école bloquées et comptées) ; auditd, journald, AIDE, noyau, SSH, place libre.

Depuis le poste, les ports ouverts vus de l'extérieur :

```bash
for p in 22 80 443 5432 6379 8080 8081 7422 9000 6060; do nc -zv -w 3 45.152.70.72 $p; done
for p in 22 80 443 5432 8080 8081; do nc -6 -zv -w 3 2a12:5840:2411:74f:1:1ff:fe4a:f $p; done
```

## Mettre à jour

```bash
sudo /srv/vff/code/deploy/podman/bin/mettre-a-jour.sh --code origin/main   # nouvelle version (= deployer.sh)
sudo /srv/vff/code/deploy/podman/bin/mettre-a-jour.sh --images             # condensés publiés des images de base
sudo /srv/vff/code/deploy/podman/bin/mettre-a-jour.sh --systeme            # apt, règles du hub CrowdSec, contrôles
```

Les condensés des images sont dans le dépôt (`compose.yaml`, `Containerfile`) : une nouvelle image de base passe par
un commit, puis un déploiement normal. Les correctifs de sécurité de Debian et de CrowdSec s'installent seuls chaque
jour (`unattended-upgrades`). Ménage des anciennes images, à la main : `sudo podman image ls`, puis `sudo podman image
rm localhost/vff-app:<ancien commit>` (garder la version précédente pour `--retour`).

## Droits de PostgreSQL

| Rôle | Sert à | Droits |
| --- | --- | --- |
| `postgres` | `droits.sql`, extensions, `pg_dump` | superutilisateur, seulement par le socket du conteneur (`pg_hba` : `peer`) |
| `vff_owner` | migrations (conteneur ponctuel `vff-migrations`), commandes d'administration | propriétaire de la base, du schéma `public` et des tables ; 5 connexions au plus |
| `vff_app` | site, file, planificateur, Reverb | `SELECT`, `INSERT`, `UPDATE`, `DELETE` sur les tables ; usage des séquences ; `CONNECT` et `TEMPORARY` sur la base ; `pg_read_all_stats` ; 80 connexions au plus. Ni `CREATE` sur le schéma, ni `TRUNCATE`, `ALTER`, `DROP`, `REFERENCES`, `TRIGGER` sur les tables permanentes |

Relevé du code (24/12/2026) : rien de ce qui tourne tout seul (requêtes web, file, planificateur) ne fait de DDL sur
une table permanente. Le moteur `vff:refresh-current-era` (BuildEraSegments, EnrichEraSegments, ImportSncfVmax,
BuildSharedTrack, EraGraphBuilder) et `LinePhases` (fiches de ligne) créent des **tables temporaires**, avec index,
`TRUNCATE`, `ANALYZE` et `ALTER` : le créateur d'une table temporaire en est propriétaire, d'où le seul droit
`TEMPORARY`. `RefreshCurrentEra` lit `pg_stat_activity` pour repérer une reconstruction lancée par un autre rôle :
`pg_read_all_stats`. Manuel seulement, sous `vff_owner` : `REFRESH MATERIALIZED VIEW line_signalling_map` après un
import de la signalisation, les imports (`vff:import-*`, `vff:build-line-references`), une reconstruction complète :

```bash
sudo podman compose --env-file /etc/vff/pile.env -f /srv/vff/code/deploy/podman/compose.yaml --profile outils \
    run --rm migrations php artisan <commande>
```

Les accès sont restreints par `pg_hba.conf` : `vff_app` et `vff_owner` depuis le réseau `vff-donnees` seulement,
`postgres` par le socket du conteneur, tout le reste refusé.

## Pare-feu et sorties

- `table inet filtre` (durcissement de base) : n'est jamais vidée. VFF y ajoute deux chaînes appelées par un saut :
  `vff_entree` (443/UDP pour HTTP/3 ; DNS des conteneurs vers aardvark-dns, sur les ponts `vff*`) et `vff_transfert`
  (seul `vffsortie0` sort). Une règle `drop` d'une table l'emporte sur les `accept` des autres : ces ouvertures ne
  peuvent pas vivre ailleurs.
- `table inet vff_sortie` (à VFF, avant `filtre`) : depuis les conteneurs, seulement TCP 443, 465 et 587 vers des
  adresses publiques (ni réseau privé, ni lien local, ni l'hébergeur : protection contre la falsification de requêtes
  côté serveur). Le reste est refusé, compté (`nft list counter inet vff_sortie refus_sortie`) et journalisé (préfixe
  `vff-sortie-refus`, 6 par minute au plus). Les réseaux `vff-front` et `vff-donnees` sont internes (aucune route vers
  l'extérieur) ; `vff-web` (nginx) ne sort jamais.
- Destinations réelles du site en production (relevé du code) : `upload.wikimedia.org`, `commons.wikimedia.org`
  (relais des vignettes, médias de Commons), `data.geopf.fr` (vues aériennes des gares), l'hôte du DSN de GlitchTip,
  les webhooks des membres (443 seulement, adresses publiques seulement, vérifié aussi par l'application), le relais
  SMTP (587 ou 465). Les imports (`vff:import-*`) en contactent bien d'autres, tous en 443 sauf une source en 80 : ils
  ne tournent pas en production. Let's Encrypt (Traefik), CrowdSec (API centrale, hub), les dépôts Debian et le registre
  des images sortent de l'hôte, pas des conteneurs.
- Tables `ip crowdsec` et `ip6 crowdsec6` : adresses bannies (bouncer, priorité -10, entrée).
- Après un `systemctl restart nftables` (qui recharge `/etc/nftables.conf`, donc vide tout puis recharge la base et
  les ajouts de VFF) : `sudo podman network reload --all` et `sudo systemctl restart crowdsec-firewall-bouncer`, sinon
  les conteneurs et les bannissements perdent leurs règles jusqu'au prochain redémarrage.

## Journaux et confidentialité

| Journal | Contenu | Durée |
| --- | --- | --- |
| Traefik, `/var/log/vff/traefik/access.log` | JSON pour CrowdSec : adresse complète, méthode, chemin avec la chaîne de requête, statut, navigateur ; ni cookies ni en-têtes. « Autour de moi » (`/api/v1/what-was-here`, position dans la requête) et les sondes `/up` n'y entrent pas (routeurs sans journal) | 14 jours (logrotate) |
| nginx (journald, `vff-nginx`) | adresse tronquée, chemin sans la requête | 12 mois au plus (journald) |
| PHP, file, planificateur, Reverb, PostgreSQL, Valkey (journald) | erreurs | 12 mois au plus |
| auditd | commandes root, changements de configuration | rotation d'auditd (5 × 8 Mo) |
| CrowdSec | alertes et décisions (adresses attaquantes) | base locale de CrowdSec |

La politique de confidentialité (`lang/*/privacy.php`) annonce des journaux techniques de 12 mois au plus pour la
sécurité, et l'absence de la position de « Autour de moi » dans les journaux : les deux restent vrais. À décider par
Baptiste : CrowdSec envoie à son API centrale (CrowdSec SAS, France) les adresses qui ont déclenché un scénario, en
échange de la liste communautaire ; une phrase dans la politique (« les adresses à l'origine d'attaques sont
partagées avec CrowdSec ») serait plus exacte. Sans cela : `cscli capi` peut être coupé (liste communautaire perdue).

## Sauvegardes

- **Sur le serveur, une seule** : `/srv/vff/sauvegardes/vff.dump.zst` (+ `.sha256`, `.counts`), celle du jour. Le
  dump est fait sans compression (`pg_dump --compress=0`) ; sur le disque il est gardé par `zstd --rsyncable`. La
  nouvelle est écrite à côté (`.partiel`), contrôlée (table des matières, lecture complète, SHA-256 du flux et du
  fichier, nombre de lignes des tables clés), puis remplace l'ancienne par un renommage atomique : si elle échoue, celle
  de la veille reste.
- **Hors du serveur** : restic, chiffré avant l'envoi, vers Infomaniak Swiss Backup ; historique de 7 jours,
  4 semaines, 6 mois. restic reçoit le flux décompressé (octet pour octet celui de `pg_dump`) : sa déduplication par
  morceaux joue d'un jour à l'autre, et il compresse lui-même. Sont envoyés aussi les fichiers déposés
  (`storage/app/public`), `/etc/vff` (dont `APP_KEY` et les mots de passe : sans eux, une reprise perd les secrets
  chiffrés en base) et le compte ACME.
- **Place chez Swiss Backup (estimation)** : la base fait 8 Go ; le dump non compressé environ 7 à 9 Go (le dump
  zstd du 11/12/2026 fait 1,74 Go) ; restic le stocke compressé, environ 1,8 à 2 Go la première fois. Chaque jour, le
  recalcul de l'ère courante réécrit une part des tables d'ères : de l'ordre de 100 à 300 Mo nouveaux par jour après
  déduplication. Avec 17 instantanés gardés (7 + 4 + 6) : **environ 4 à 7 Go**, à mesurer après une semaine
  (`restic stats --mode raw-data`).
- **Sauvegardes immuables** : d'après la documentation d'Infomaniak, Swiss Backup (S3 sur OpenStack Swift) n'a ni
  verrouillage d'objets (Object Lock) ni clé « écriture sans suppression » ; l'immuabilité n'existe que dans l'offre
  Acronis. La clé posée sur le serveur peut donc effacer le dépôt. Parades, au choix de Baptiste : (1) le stockage
  objet du Public Cloud d'Infomaniak (Ceph, `s3.<région>.infomaniak.cloud`), qui a Object Lock (mode COMPLIANCE) et le
  versionnement : compartiment créé avec le verrouillage, rétention par défaut de 30 jours, clé du serveur sans droit
  sur les versions ; (2) un `rest-server --append-only` (ou `rclone serve restic --append-only`) sur une autre machine,
  devant Swiss Backup, les clés S3 n'étant que sur cette machine. Dans les deux cas,
  `RESTIC_OUBLI_DEPUIS_SERVEUR=0` dans `/etc/vff/sauvegarde.env`, et l'oubli (`restic forget --keep-within …
  --prune`) se fait depuis une machine de confiance avec une autre clé. `deploy/podman/bin/sauvegarder.sh` marche tel
  quel dans les deux cas.
- **Essai de restauration mensuel, sur le poste** (le disque du serveur n'a pas la place d'une seconde base de 8 Go) :
  `deploy/podman/bin/essai-restauration-poste.sh <dossier vide, 20 Go libres>` restaure la dernière sauvegarde de
  restic dans un PostgreSQL jetable (même image, épinglée) et compare les nombres de lignes. Variables `RESTIC_*` et
  clés S3 dans l'environnement.
- **Restaurer en production** : arrêter l'application (`podman stop vff-php vff-queue vff-schedule vff-reverb`), renommer
  la base (`ALTER DATABASE vff RENAME TO vff_avant_<date>`), relancer `deployer.sh --sans-construction --sans-sauvegarde`
  (base vide et droits), puis `zstd -dc /srv/vff/sauvegardes/vff.dump.zst | sudo podman exec -i vff-postgres
  pg_restore -U postgres --dbname=vff --no-owner --role=vff_owner --no-privileges --exit-on-error`, relancer les
  droits (`deployer.sh --sans-construction --sans-sauvegarde`), contrôler.

## Budget disque (50 Go)

Mesuré le 24/12/2026 sur le serveur (base vide) : 9,3 Go occupés, dont 5,9 Go pour Podman (images et cache de
construction) et 3,3 Go de fichiers temporaires du scan trivy (à retirer). Estimation avec les données de production :

| Poste | Régime normal | Remarque |
| --- | --- | --- |
| Debian, paquets, AIDE, CrowdSec | 2 Go | |
| Images en service (app 515 Mo, web 87 Mo, PostGIS 541 Mo, Traefik, Valkey) | 1,4 Go | |
| Images de la version précédente (pour `--retour`) | 0,6 Go | ménage à la main des plus anciennes |
| Cache de construction (couches Node, Composer, intermédiaires) | 2,6 Go | `podman image prune` après un déploiement réussi |
| PostgreSQL (base 8 Go, WAL jusqu'à 2 Go) | 10 Go | `max_wal_size = 2GB` |
| Fond de carte PMTiles | 6,2 Go | |
| Cache des vignettes de Commons | 2 Go au plus | `VFF_COMMONS_PROXY_CACHE_MB=2048`, élagué chaque heure |
| Cache disque des tuiles (nginx) | 5 Go au plus | `max_size=5g` |
| Fichiers déposés | moins de 1 Go aujourd'hui | à suivre |
| Sauvegarde locale (une seule, zstd) | 2 Go environ | dump non compressé d'environ 8 Go |
| journald, journal de Traefik (14 jours), auditd | 3,5 Go au plus | journald plafonné à 3 Go et garde 8 Go libres |
| **Total** | **environ 35 Go** | **15 Go libres** |

| Pointe | En plus | Total au pire |
| --- | --- | --- |
| Sauvegarde (nouvelle à côté de l'ancienne jusqu'au renommage) | 2 Go | 37 Go |
| Construction d'une image (couches, `node_modules`, assets) | 3 Go | 38 Go |
| Mise à jour du fond de carte (nouvelle archive avant la bascule) | 6,2 Go | 41 Go |
| Les trois à la fois | 11 Go | 46 Go : à éviter (ne pas construire ni sauvegarder pendant la copie d'une archive) |
| Import initial (dump de 1,7 Go dans `/srv/vff/import` pendant la restauration) | 1,7 Go | à retirer une fois la base chargée |
| Essai de restauration (base de 8 Go en plus du dump) | 16 Go | **pas sur le serveur** : sur le poste (`essai-restauration-poste.sh`) |

`verifier.sh` signale moins de 8 Go libres. Contrôles : `df -h /`, `sudo podman system df`, `journalctl --disk-usage`,
`sudo du -sh /srv/vff/donnees/*`.

## GlitchTip et Kener (pas encore installés)

- **GlitchTip** (erreurs), sur ce serveur : un conteneur de plus dans la pile (image `glitchtip/glitchtip`, épinglée),
  sur `vff-donnees` pour sa base (une base `glitchtip` dans `vff-postgres`, rôle à part) et un Valkey à lui, publié
  derrière Traefik sur `erreurs.vff-project.org` (routeur et certificat de plus dans `traefik/dynamique/`), avec le même
  durcissement. Mémoire : environ 500 Mo. Ses courriels passent par le relais SMTP (sortie 587 autorisée).
- **Kener** (page d'état) : sur une AUTRE machine (une page d'état hébergée sur le serveur qu'elle surveille tombe avec
  lui), avec `status.vff-project.org` pointé vers elle ; il appelle `/up/details` avec le jeton
  `/etc/vff/secrets/health_token`. Ses moniteurs « push » reçoivent le battement de la sauvegarde (`HEARTBEAT_URL`).

## HSTS : préchargement

Aujourd'hui : `Strict-Transport-Security: max-age=31536000; includeSubDomains` (Traefik, une seule fois). Le
préchargement (`preload`, puis inscription sur hstspreload.org) inscrit le domaine dans les navigateurs : tout
sous-domaine devra servir HTTPS pour toujours, et le retrait prend des mois. Prérequis remplis (redirection HTTP vers
HTTPS, `includeSubDomains`, un an). Pour l'ajouter, sur décision de Baptiste : dans
`deploy/podman/traefik/dynamique/vff.yml`, `Strict-Transport-Security: "max-age=63072000; includeSubDomains; preload"`,
puis déploiement et inscription.

## Audit

Le 24/12/2026, sur le serveur :

- **Lynis** (`lynis audit system`) : indice de durcissement **78**, 263 tests, 3 avertissements : dépôt de sécurité non
  reconnu (faux positif : le dépôt `trixie-security` est déclaré au format deb822 par un miroir), paquets vulnérables
  (corrigé : `unattended-upgrade` passé à la main, tous les correctifs installés ; le nouveau noyau 6.12.122 attend un
  redémarrage), modules iptables chargés sans règle (Podman utilise nftables ; sans effet). Appliqué : bannière,
  `login.defs` (masque 027, durée des mots de passe, tours de hachage), droits de `grub.cfg` et des dossiers de cron,
  contrôle hebdomadaire de debsums, apt-show-versions. Laissé, avec la raison : `kernel.modules_disabled` (Podman charge
  des modules netfilter à la demande), `net.ipv4.conf.all.forwarding` (indispensable aux conteneurs), durcissement de
  `sshd_config` (hors du périmètre : `/etc/ssh` n'est touché que par `deploy/bin/durcir-serveur.sh`), mot de passe de
  GRUB (machine virtuelle, console chez l'hébergeur seulement), partitions séparées, fail2ban (CrowdSec le remplace),
  antivirus, libpam-tmpdir (son `TMPDIR` dans les sessions `sudo` fait échouer les montages idmap de crun).
- **Trivy** 0.77 (en conteneur sur le serveur, HIGH et CRITICAL) : `vff-app` 3 et `vff-web` 9 (busybox d'Alpine,
  corrigés par `apk upgrade` dans le Containerfile à la construction suivante), Traefik 3 (busybox de l'image, non
  exécuté), Valkey 0, PostGIS 39 dont 1 critique (busybox, et la bibliothèque Go de `gosu`, que le conteneur ne lance
  jamais puisqu'il démarre directement sous l'utilisateur 70). Les images officielles se mettent à jour par leur
  condensé (`mettre-a-jour.sh --images`).
