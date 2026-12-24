#!/usr/bin/env bash
# VFF : sauvegarde de la base de production (pile Podman), décision du 24/12/2026 :
#   - sur le serveur, UNE seule sauvegarde, celle du jour : /srv/vff/sauvegardes/vff.dump.zst (+ .sha256, .counts).
#     La nouvelle est écrite à côté sous un nom provisoire, contrôlée (pg_restore --list, lecture complète,
#     SHA-256, nombre de lignes), puis remplace l'ancienne par un renommage atomique. Si elle échoue, celle de la
#     veille reste intacte.
#   - le dump est fait SANS compression (pg_dump --compress=0) ; sur le disque du serveur il est gardé compressé
#     par « zstd --rsyncable » (environ 1,8 Go au lieu de 8 : le disque fait 50 Go), et restic reçoit le flux
#     décompressé, octet pour octet celui de pg_dump : sa déduplication joue d'un jour à l'autre.
#   - hors du serveur : restic (chiffré côté serveur, avant envoi) vers Infomaniak Swiss Backup, historique de
#     7 jours, 4 semaines, 6 mois.
#     Envoyés aussi : les fichiers déposés (storage/app/public), /etc/vff (secrets, dont APP_KEY : indispensables
#     à une reprise), le compte ACME de Traefik.
#   sudo deploy/podman/bin/sauvegarder.sh            # sauvegarde locale puis envoi (si /etc/vff/sauvegarde.env)
#   sudo deploy/podman/bin/sauvegarder.sh --local    # sauvegarde locale seulement (deployer.sh, avant migration)
# Aucune suppression récursive ; la seule suppression est celle du fichier provisoire d'un passage en échec.
set -euo pipefail
# shellcheck source=SCRIPTDIR/lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

DOSSIER=/srv/vff/sauvegardes
FINAL="$DOSSIER/vff.dump.zst"
PROVISOIRE="$DOSSIER/vff.dump.zst.partiel"
CONF=/etc/vff/sauvegarde.env
TABLES="${VFF_TABLES_COMPTEES:-lines stations eras line_sections line_segments line_events media users migrations}"
LOCAL_SEUL=0
[[ "${1:-}" == "--local" ]] && LOCAL_SEUL=1
exiger_root

log() { printf '%s %s\n' "$(date -Is)" "$*" >&2; }
battement() {
    local url="${1:-}"
    [[ -n "$url" ]] || return 0
    curl -fsS -m 15 --retry 2 -o /dev/null "$url" 2>/dev/null || log "battement non reçu par le suivi"
}

if [[ -f "$CONF" ]]; then
    [[ "$(stat -c '%a' "$CONF")" == 600 ]] || die "$CONF doit être en mode 600"
    set -a
    # shellcheck disable=SC1090
    . "$CONF"
    set +a
fi

echec() {
    local code=$?
    [[ -f "$PROVISOIRE" ]] && unlink "$PROVISOIRE"
    log "ÉCHEC de la sauvegarde (code $code) ; la sauvegarde précédente est intacte"
    battement "${HEARTBEAT_URL:-}${HEARTBEAT_URL:+${HEARTBEAT_FAIL_SUFFIX:-}}"
    exit "$code"
}
trap echec ERR

install -d -m 700 "$DOSSIER"
exec 9>"$DOSSIER/.verrou"
flock -n 9 || die "une autre sauvegarde est en cours"
podman container exists vff-postgres || die "conteneur vff-postgres absent"

# Place : la moitié de la base (le dump compressé en fait environ le quart ; la base de production fait 8 Go).
taille_base="$(podman exec vff-postgres psql -X -At -U postgres -d vff -c 'select pg_database_size(current_database())')"
libre="$(df --output=avail -B1 -- "$DOSSIER" | tail -n 1 | tr -d ' ')"
[[ "$libre" -gt $((taille_base / 2 + 2147483648)) ]] || die "place insuffisante (libre $((libre / 1048576)) Mio, base $((taille_base / 1048576)) Mio)"

log "pg_dump de vff ($((taille_base / 1048576)) Mio sur disque), sans compression, gardé par zstd --rsyncable"
umask 077
podman exec vff-postgres pg_dump -U postgres --format=custom --compress=0 --no-password vff \
    | zstd -q -3 -T2 --rsyncable -o "$PROVISOIRE"
log "contrôle 1 : table des matières"
# pg_restore --list ne lit que la table des matières puis ferme le tube : zstd reçoit alors SIGPIPE (code 141) dès que
# le dump dépasse le tampon du tube (ici 5 Go), ce qui n'est pas une erreur. Le code de pg_restore seul tranche.
{ zstd -q -dc -- "$PROVISOIRE" || [[ $? == 141 ]]; } | podman exec -i vff-postgres pg_restore --list >/dev/null
log "contrôle 2 : lecture complète"
zstd -q -dc -- "$PROVISOIRE" | podman exec -i vff-postgres pg_restore --file=/dev/null
log "contrôle 3 : empreintes et comptes de lignes"
empreinte="$(zstd -q -dc -- "$PROVISOIRE" | sha256sum | cut -d' ' -f1)"
empreinte_zst="$(sha256sum -- "$PROVISOIRE" | cut -d' ' -f1)"
for t in $TABLES; do
    [[ "$t" =~ ^[a-z_][a-z0-9_]*$ ]] || die "nom de table invalide : $t"
    printf '%s=%s\n' "$t" "$(podman exec vff-postgres psql -X -At -U postgres -d vff -c "select count(*) from public.\"$t\"" 2>/dev/null || echo absente)"
done >"$PROVISOIRE.counts"
printf '%s  vff.dump\n%s  vff.dump.zst\n' "$empreinte" "$empreinte_zst" >"$PROVISOIRE.sha256"

# Remplacement atomique (même système de fichiers) : la sauvegarde de la veille n'existe plus qu'une fois la
# nouvelle contrôlée.
mv -f -- "$PROVISOIRE.counts" "$FINAL.counts"
mv -f -- "$PROVISOIRE.sha256" "$FINAL.sha256"
mv -f -- "$PROVISOIRE" "$FINAL"
log "sauvegarde locale : $FINAL ($(du -h -- "$FINAL" | cut -f1), sha256 ${empreinte:0:16}…)"

if [[ "$LOCAL_SEUL" == 1 ]]; then
    trap - ERR
    exit 0
fi

# Envoi hors du serveur, chiffré côté client : sans le mot de passe du dépôt, rien n'est lisible chez l'hébergeur.
if [[ -n "${RESTIC_REPOSITORY:-}" ]]; then
    : "${RESTIC_PASSWORD_FILE:?RESTIC_PASSWORD_FILE manquant dans $CONF}"
    export RESTIC_REPOSITORY RESTIC_PASSWORD_FILE AWS_ACCESS_KEY_ID AWS_SECRET_ACCESS_KEY
    restic cat config >/dev/null 2>&1 || { log "initialisation du dépôt restic"; restic init; }
    # Le dump décompressé (celui de pg_dump, --compress=0) : restic le découpe, déduplique et compresse.
    restic backup --quiet --tag vff-db --host vff-prod --stdin-filename vff.dump \
        --stdin-from-command -- zstd -q -dc -- "$FINAL"
    restic backup --quiet --tag vff-fichiers --host vff-prod --exclude-caches -- \
        "$FINAL.sha256" "$FINAL.counts" /srv/vff/donnees/storage/app/public /etc/vff /srv/vff/donnees/traefik
    if [[ "${RESTIC_OUBLI_DEPUIS_SERVEUR:-1}" == 1 ]]; then
        restic forget --quiet --host vff-prod --group-by host,tags --keep-daily "${RETENTION_JOURS:-7}" \
            --keep-weekly "${RETENTION_SEMAINES:-4}" --keep-monthly "${RETENTION_MOIS:-6}" --prune
    else
        log "oubli et élagage laissés à la machine de confiance (RESTIC_OUBLI_DEPUIS_SERVEUR=0)"
    fi
    restic check --quiet --read-data-subset=2%
    restic snapshots --compact --host vff-prod | tail -n 4 >&2
else
    log "RESTIC_REPOSITORY vide ($CONF) : sauvegarde locale seulement, aucune copie hors du serveur"
fi

trap - ERR
battement "${HEARTBEAT_URL:-}"
log "terminé"
