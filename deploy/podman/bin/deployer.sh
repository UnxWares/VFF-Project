#!/usr/bin/env bash
# VFF : déploiement d'une version sur la pile Podman (docs/MISE-EN-PRODUCTION-PODMAN.md, étape 3).
#   sudo /srv/vff/code/deploy/podman/bin/deployer.sh [--ref origin/main] [--acme essai|production]
#        [--sans-sauvegarde] [--sans-construction]
#   sudo /srv/vff/code/deploy/podman/bin/deployer.sh --retour     # revient à la version précédente (images gardées)
#
# 1. code : /srv/vff/code (clone public de GitHub), positionné sur --ref (détaché) ;
# 2. images localhost/vff-app:<commit> et localhost/vff-web:<commit> construites si absentes ;
# 3. secrets générés une fois (openssl rand, /etc/vff/secrets, root 600) puis remis en secrets Podman ;
# 4. PostgreSQL et Valkey démarrés, rôles et droits appliqués (postgres/droits.sql) ;
# 5. sauvegarde contrôlée AVANT les migrations (si la base contient déjà des données), puis migrations sous le rôle
#    propriétaire (conteneur ponctuel vff-migrations) ;
# 6. conteneurs de l'application recréés sur la nouvelle image, puis contrôle (/up par Traefik et par nginx) :
#    en cas d'échec, retour automatique à l'image précédente (le schéma, lui, reste migré : voir la doc).
# Idempotent. Ne supprime ni image, ni volume, ni donnée.
set -euo pipefail
# shellcheck source=SCRIPTDIR/lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

# Empreinte et arguments de ce script tel qu'il est lancé : bash le lit au fil de l'eau depuis l'ancien fichier, même
# après la mise à jour du code (étape 1), qui le relance si sa version a changé.
EMPREINTE_SCRIPT="$(sha256sum <"${BASH_SOURCE[0]}")"
ARGUMENTS=("$@")

DEPOT=https://github.com/UnxWares/VFF-Project.git
CODE=/srv/vff/code
REF=origin/main
ACME=""
SAUVEGARDE=1
CONSTRUIRE=1
RETOUR=0
while [[ $# -gt 0 ]]; do
    case "$1" in
        --ref) REF="${2:?}"; shift 2 ;;
        --acme) ACME="${2:?}"; shift 2 ;;
        --sans-sauvegarde) SAUVEGARDE=0; shift ;;
        --sans-construction) CONSTRUIRE=0; shift ;;
        --retour) RETOUR=1; shift ;;
        *) die "option inconnue : $1" ;;
    esac
done
exiger_root
# Le masque des sessions root est 027 (login.defs) : le code cloné doit rester lisible par les conteneurs, qui en
# montent des fichiers de configuration (PostgreSQL, Traefik) sous d'autres utilisateurs.
umask 022

valeur_pile() { [[ -f "$PILE_ENV" ]] && sed -n "s/^$1=//p" "$PILE_ENV" | tail -n 1; return 0; }

ecrire_pile_env() {
    local version="${1:?}" precedente="${2:-}" resolveur="${3:?}"
    garder_copie "$PILE_ENV"
    ( umask 077; printf '%s\n' "# Écrit par deploy/podman/bin/deployer.sh le $(date -Is)." \
        "VFF_VERSION=$version" "VFF_VERSION_PRECEDENTE=$precedente" "VFF_ACME_RESOLVEUR=$resolveur" >"$PILE_ENV" )
}

# Configuration dynamique de Traefik : le modèle du dépôt avec le résolveur ACME choisi. Écrite à côté puis renommée
# (Traefik surveille le dossier et ne doit jamais lire un fichier à moitié écrit).
ecrire_traefik() {
    local resolveur="${1:?}" dossier=/srv/vff/config/traefik/dynamique
    install -d -m 755 "$dossier"
    sed "s/@RESOLVEUR@/$resolveur/g" "$PODMAN_DIR/traefik/dynamique/vff.yml" >"$dossier/.vff.yml.nouveau"
    chmod 644 "$dossier/.vff.yml.nouveau"
    mv -f "$dossier/.vff.yml.nouveau" "$dossier/vff.yml"
    # Passage de l'essai à la production : Traefik ne demande pas de certificat pour un nom qui en a déjà un, même
    # d'essai ; le magasin d'essai est donc mis de côté (renommé, pas supprimé).
    local essai=/srv/vff/donnees/traefik/acme-essai.json
    if [[ "$resolveur" == le && -s "$essai" ]]; then
        mv -- "$essai" "$essai.$(date +%F-%H%M%S)"
        info "certificat d'essai mis de côté : Traefik demandera celui de production à son redémarrage"
    fi
}

controle_site() {
    local i code_traefik="" code_nginx=""
    for i in $(seq 1 40); do
        code_nginx="$(curl -s -o /dev/null -w '%{http_code}' -m 10 -H 'Host: vff-project.org' http://127.0.0.1:8081/up || true)"
        code_traefik="$(curl -s -o /dev/null -w '%{http_code}' -m 10 -k --resolve vff-project.org:443:127.0.0.1 https://vff-project.org/up || true)"
        [[ "$code_nginx" == 200 && "$code_traefik" == 200 ]] && { info "/up : 200 par nginx et par Traefik"; return 0; }
        sleep 3
    done
    avert "/up : nginx $code_nginx, Traefik $code_traefik"
    return 1
}

CONTENEURS=(vff-postgres vff-valkey-file vff-valkey-cache vff-php vff-queue vff-schedule vff-reverb vff-nginx vff-traefik)

# Toute la pile est recréée dans l'ordre des dépendances : podman-compose 1.3 recrée tout dès que compose.yaml (ou la
# version) change, et un service dont d'autres dépendent (PostgreSQL, Valkey) ne peut pas être recréé seul. Les
# données sont dans /srv/vff/donnees (montages), intactes. Coupure : une demi-minute environ.
recreer_application() {
    pile down
    # Traefik de dépannage lancé à la main (même réglages, hors compose) : il tient les ports 80 et 443.
    if podman container exists vff-traefik-essai; then podman stop vff-traefik-essai >/dev/null; fi
    pile up -d
    local c i
    for i in $(seq 1 30); do
        local arretes=()
        for c in "${CONTENEURS[@]}"; do
            [[ "$(podman inspect "$c" --format '{{.State.Status}}' 2>/dev/null)" == running ]] || arretes+=("$c")
        done
        [[ ${#arretes[@]} -eq 0 ]] && return 0
        [[ "$i" -ge 5 ]] && podman start "${arretes[@]}" >/dev/null 2>&1
        sleep 3
    done
    avert "conteneurs arrêtés : ${arretes[*]}"
    return 1
}

# --- retour à la version précédente ------------------------------------------------------------------------------
if [[ "$RETOUR" == 1 ]]; then
    actuelle="$(valeur_pile VFF_VERSION)"; precedente="$(valeur_pile VFF_VERSION_PRECEDENTE)"
    [[ -n "$precedente" ]] || die "aucune version précédente dans $PILE_ENV"
    podman image exists "localhost/vff-app:$precedente" || die "image localhost/vff-app:$precedente absente"
    etape "retour de $actuelle à $precedente"
    git -C "$CODE" checkout -q --detach "$precedente"
    chmod -R a+rX,go-w "$CODE/deploy/podman"
    ecrire_pile_env "$precedente" "$actuelle" "$(valeur_pile VFF_ACME_RESOLVEUR)"
    ecrire_traefik "$(valeur_pile VFF_ACME_RESOLVEUR)"
    recreer_application
    controle_site || die "la version précédente ne répond pas non plus : voir journalctl -t vff-php -t vff-nginx"
    etape "revenu à $precedente (si une migration a changé le schéma : restaurer la sauvegarde d'avant, doc)"
    exit 0
fi

# --- 1. code -----------------------------------------------------------------------------------------------------
etape "1. code ($REF)"
if [[ ! -d "$CODE/.git" ]]; then
    git clone -q "$DEPOT" "$CODE"
fi
git -C "$CODE" fetch -q --prune origin
git -C "$CODE" checkout -q --detach "$REF"
chmod -R a+rX,go-w "$CODE/deploy/podman"
VERSION="$(git -C "$CODE" rev-parse --short=12 HEAD)"
info "commit $VERSION : $(git -C "$CODE" log -1 --format=%s | cut -c1-100)"
# Un deployer.sh modifié par cette version se relance une fois : sans cela, ses nouvelles étapes n'auraient servi
# qu'au déploiement suivant (24/12/2026 : préchauffage et liste blanche de Commons sautés).
if [[ -z "${VFF_DEPLOYER_RELANCE:-}" && "$(sha256sum <"$CODE/deploy/podman/bin/deployer.sh")" != "$EMPREINTE_SCRIPT" ]]; then
    info "deployer.sh a changé dans $VERSION : relance de la nouvelle version"
    exec env VFF_DEPLOYER_RELANCE=1 "$CODE/deploy/podman/bin/deployer.sh" "${ARGUMENTS[@]}"
fi
[[ "$(cd "$CODE/deploy/podman" && pwd)" == "$PODMAN_DIR" ]] || avert "ce script ne vient pas de $CODE : relancer $CODE/deploy/podman/bin/deployer.sh pour utiliser la configuration de $VERSION"

# --- 2. images ---------------------------------------------------------------------------------------------------
etape "2. images localhost/vff-app:$VERSION et localhost/vff-web:$VERSION"
if [[ "$CONSTRUIRE" == 1 ]]; then
    for cible in app web; do
        if podman image exists "localhost/vff-$cible:$VERSION"; then
            info "vff-$cible:$VERSION déjà construite"
            continue
        fi
        # Réseau vff-sortie : la construction télécharge (apk, Composer, pnpm) par HTTPS seulement, filtrée comme les
        # conteneurs (table inet vff_sortie), sans accès aux services de l'hôte.
        ( cd "$CODE" && nice -n 10 podman build -q --network vff-sortie -f deploy/podman/Containerfile \
            --ignorefile deploy/podman/construction.ignore \
            --target "$cible" --build-arg "VFF_VERSION=$VERSION" \
            --label "org.opencontainers.image.revision=$VERSION" --label "org.opencontainers.image.source=$DEPOT" \
            -t "localhost/vff-$cible:$VERSION" . >/dev/null )
        info "vff-$cible:$VERSION construite"
    done
fi
if ! podman image exists "localhost/vff-app:$VERSION" || ! podman image exists "localhost/vff-web:$VERSION"; then
    die "images de $VERSION absentes (construction sautée ?)"
fi

# --- 3. secrets --------------------------------------------------------------------------------------------------
etape "3. secrets (générés une fois sur le serveur, jamais affichés)"
install -d -m 700 /etc/vff /etc/vff/secrets
if [[ ! -s "$SECRETS/app_key" ]]; then
    ( umask 077; printf 'base64:%s\n' "$(openssl rand -base64 32)" >"$SECRETS/app_key" )
    info "secret créé : $SECRETS/app_key (le changer déconnecte tout le monde et rend illisibles les secrets chiffrés)"
fi
for s in pg_superuser pg_owner pg_app valkey_file valkey_cache reverb_app_secret health_token; do secret_genere "$s" 32; done
secret_genere reverb_app_id 8
secret_genere reverb_app_key 16
[[ -s "$SECRETS/traefik_lapi" ]] || die "$SECRETS/traefik_lapi absent : lancer installer-hote.sh crowdsec"
[[ -f /etc/vff/vff.env ]] || install -m 600 "$PODMAN_DIR/app/vff.env.exemple" /etc/vff/vff.env
[[ -f "$SECRETS/smtp_password" ]] || install -m 600 /dev/null "$SECRETS/smtp_password"

# .env : modèle, puis réglages de l'administrateur (prioritaires), puis secrets. Clés uniques, la dernière l'emporte.
assembler_env() {
    local role="${1:?}" mdp_db="${2:?}"
    {
        cat "$PODMAN_DIR/app/app.env.modele" /etc/vff/vff.env
        printf 'APP_VERSION=%s\n' "$VERSION"
        printf 'DB_USERNAME=%s\n' "$role"
        printf 'DB_PASSWORD=%s\n' "$(lire_secret "$mdp_db")"
        printf 'APP_KEY=%s\n' "$(lire_secret app_key)"
        printf 'REDIS_PASSWORD=%s\n' "$(lire_secret valkey_file)"
        printf 'REDIS_CACHE_PASSWORD=%s\n' "$(lire_secret valkey_cache)"
        printf 'REVERB_APP_ID=%s\n' "$(lire_secret reverb_app_id)"
        printf 'REVERB_APP_KEY=%s\n' "$(lire_secret reverb_app_key)"
        printf 'REVERB_APP_SECRET=%s\n' "$(lire_secret reverb_app_secret)"
        printf 'HEALTH_TOKEN=%s\n' "$(lire_secret health_token)"
        printf 'MAIL_PASSWORD=%s\n' "$(lire_secret smtp_password)"
    } | awk -F= '/^[A-Z_][A-Z0-9_]*=/{ if (!($1 in v)) o[++n]=$1; v[$1]=$0 } END { for (i=1;i<=n;i++) print v[o[i]] }'
}
( umask 077
  assembler_env vff_app pg_app >"$SECRETS/app.env"
  assembler_env vff_owner pg_owner >"$SECRETS/migrate.env"
  { cat "$PODMAN_DIR/valkey/valkey-file.conf"; printf 'requirepass %s\n' "$(lire_secret valkey_file)"; } >"$SECRETS/valkey-file.conf"
  { cat "$PODMAN_DIR/valkey/valkey-cache.conf"; printf 'requirepass %s\n' "$(lire_secret valkey_cache)"; } >"$SECRETS/valkey-cache.conf" )
podman secret create --replace vff_app_env "$SECRETS/app.env" >/dev/null
podman secret create --replace vff_migrate_env "$SECRETS/migrate.env" >/dev/null
podman secret create --replace vff_pg_superuser "$SECRETS/pg_superuser" >/dev/null
podman secret create --replace vff_valkey_file_conf "$SECRETS/valkey-file.conf" >/dev/null
podman secret create --replace vff_valkey_cache_conf "$SECRETS/valkey-cache.conf" >/dev/null
podman secret create --replace vff_traefik_lapi "$SECRETS/traefik_lapi" >/dev/null
info "$(podman secret ls --format '{{.Name}}' | grep -c '^vff_') secrets Podman à jour"

# security.txt (RFC 9116) : contact de sécurité, expiration à un an, renouvelée à chaque déploiement.
contact="${VFF_SECURITE_CONTACT:-mailto:security@vff-project.org}"
{
    printf 'Contact: %s\n' "$contact"
    printf 'Contact: mailto:contact@vff-project.org\n'
    printf 'Expires: %s\n' "$(date -u -d '+365 days' +%Y-%m-%dT00:00:00.000Z)"
    printf 'Preferred-Languages: fr, en\n'
    printf 'Canonical: https://vff-project.org/.well-known/security.txt\n'
    printf 'Policy: https://vff-project.org/legal\n'
} >/srv/vff/config/security.txt.nouveau
chmod 644 /srv/vff/config/security.txt.nouveau
mv -f /srv/vff/config/security.txt.nouveau /srv/vff/config/security.txt

# --- pile.env ----------------------------------------------------------------------------------------------------
actuelle="$(valeur_pile VFF_VERSION)"
resolveur="$(valeur_pile VFF_ACME_RESOLVEUR)"
case "$ACME" in
    essai) resolveur=le-essai ;;
    production) resolveur=le ;;
    "") resolveur="${resolveur:-le-essai}" ;;
    *) die "--acme essai|production" ;;
esac
precedente="$actuelle"
[[ "$actuelle" == "$VERSION" ]] && precedente="$(valeur_pile VFF_VERSION_PRECEDENTE)"
ecrire_pile_env "$VERSION" "$precedente" "$resolveur"
info "VFF_VERSION=$VERSION (précédente : ${precedente:-aucune}), certificats : $resolveur"
ecrire_traefik "$resolveur"

# --- 4. données ----------------------------------------------------------------------------------------------------
etape "4. PostgreSQL et Valkey"
# Première installation : création ; sinon les conteneurs existent (recréés à l'étape 6) et sont seulement démarrés.
# Instantané du cache Valkey sur disque (depuis le 24/12/2026) : dossier créé ici pour les serveurs déjà installés, et
# conteneur recréé une fois s'il n'a pas encore son volume /data (sa configuration vient d'un secret lu à la création).
install -d -m 700 -o 999 -g 1000 /srv/vff/donnees/valkey-cache
if podman container exists vff-valkey-cache \
    && ! podman inspect -f '{{range .Mounts}}{{.Destination}} {{end}}' vff-valkey-cache | grep -qw /data; then
    pile up -d --force-recreate --no-deps valkey-cache
    info "vff-valkey-cache recréé avec son instantané sur disque"
fi
# Valkey lancé directement en PID 1 (depuis le 24/12/2026) : le tini de l'image ne lui transmettait pas le signal
# d'arrêt (« Permission denied ») et l'arrêtait sans enregistrement. Conteneurs recréés une fois, après un SAVE.
for v in file cache; do
    c="vff-valkey-$v"
    if podman container exists "$c" && [[ "$(podman inspect -f '{{index .Config.Entrypoint 0}}' "$c")" != valkey-server ]]; then
        REDISCLI_AUTH="$(lire_secret "valkey_$v")" podman exec -e REDISCLI_AUTH "$c" valkey-cli SAVE >/dev/null 2>&1 \
            || avert "$c : enregistrement avant recréation impossible"
        pile up -d --force-recreate --no-deps "valkey-$v"
        info "$c recréé (Valkey en PID 1, enregistré à l'arrêt)"
    fi
done
if ! podman container exists vff-postgres; then
    pile up -d postgres valkey-file valkey-cache
else
    podman start vff-postgres vff-valkey-file vff-valkey-cache >/dev/null
fi
for i in $(seq 1 60); do
    podman exec vff-postgres pg_isready -q -h /var/run/postgresql -U postgres && break
    [[ "$i" == 60 ]] && die "PostgreSQL ne répond pas (journalctl -t vff-postgres)"
    sleep 2
done
{
    printf '\\set pw_owner %s\n' "$(lire_secret pg_owner)"
    printf '\\set pw_app %s\n' "$(lire_secret pg_app)"
    cat "$PODMAN_DIR/postgres/droits.sql"
} | podman exec -i vff-postgres psql -X -q -v ON_ERROR_STOP=1 -U postgres -d postgres >/dev/null
info "rôles vff_owner et vff_app, droits appliqués"

# --- 5. sauvegarde puis migrations ---------------------------------------------------------------------------------
etape "5. sauvegarde puis migrations"
lignes="$(podman exec vff-postgres psql -X -At -U postgres -d vff -c "select coalesce((select count(*) from migrations), 0)" 2>/dev/null || echo 0)"
if [[ "$lignes" -gt 0 && "$SAUVEGARDE" == 1 ]]; then
    "$PODMAN_DIR/bin/sauvegarder.sh" --local || die "sauvegarde d'avant migration en échec : rien n'est migré"
else
    info "sauvegarde d'avant migration sautée (base vide ou --sans-sauvegarde)"
fi
pile --profile outils run --rm migrations
# Les tables créées par les migrations appartiennent à vff_owner ; les droits par défaut les ouvrent à vff_app.
{
    printf '\\set pw_owner %s\n' "$(lire_secret pg_owner)"
    printf '\\set pw_app %s\n' "$(lire_secret pg_app)"
    cat "$PODMAN_DIR/postgres/droits.sql"
} | podman exec -i vff-postgres psql -X -q -v ON_ERROR_STOP=1 -U postgres -d postgres >/dev/null

# --- 6. application -----------------------------------------------------------------------------------------------
etape "6. application $VERSION"
if ! recreer_application || ! controle_site; then
    if [[ -n "$precedente" ]] && podman image exists "localhost/vff-app:$precedente"; then
        avert "échec : retour à $precedente"
        git -C "$CODE" checkout -q --detach "$precedente"
        chmod -R a+rX,go-w "$CODE/deploy/podman"
        ecrire_pile_env "$precedente" "$VERSION" "$resolveur"
        recreer_application
        controle_site || true
    fi
    die "la version $VERSION ne répond pas (journalctl -t vff-php -t vff-nginx -t vff-traefik)"
fi
podman ps --filter name=vff- --format '   {{.Names}}  {{.Status}}'
# Liste blanche du relais Commons reconstruite tout de suite : sans elle, les photos répondent 503 jusqu'au passage
# suivant du planificateur (toutes les 10 minutes).
if podman exec vff-php php artisan vff:commons-allowlist --refresh >/dev/null 2>&1; then
    info "liste blanche du relais Commons reconstruite"
else
    avert "liste blanche du relais Commons non reconstruite (le planificateur s'en charge dans les 10 minutes)"
fi
# Nouveau conteneur PHP, code à recompiler : pages les plus vues et tuiles des petits zooms demandées une à une, détaché.
if setsid -f "$PODMAN_DIR/bin/prechauffer.sh" </dev/null >/dev/null 2>&1; then
    info "préchauffage lancé en arrière-plan (journalctl -t vff-prechauffage)"
else
    avert "préchauffage non lancé"
fi
etape "déployé : $VERSION. Contrôles complets : sudo $CODE/deploy/podman/bin/verifier.sh"
