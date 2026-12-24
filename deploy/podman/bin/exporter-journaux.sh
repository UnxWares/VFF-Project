#!/usr/bin/env bash
# VFF : envoie les journaux de la veille (journald, format d'export, compressé) dans le dépôt restic de la
# sauvegarde (/etc/vff/sauvegarde.env), étiquette vff-journaux. PRÉPARÉ : vff-journaux-export.timer à activer.
set -euo pipefail
CONF=/etc/vff/sauvegarde.env
[[ -f "$CONF" ]] || { echo "$CONF absent : rien à faire" >&2; exit 0; }
set -a
# shellcheck disable=SC1090
. "$CONF"
set +a
: "${RESTIC_REPOSITORY:?}" "${RESTIC_PASSWORD_FILE:?}"
jour="$(date -d yesterday +%F)"
journalctl --since "$jour 00:00:00" --until "$(date +%F) 00:00:00" -o export --no-pager | zstd -q -10 \
    | restic backup --quiet --host vff-prod --tag vff-journaux --stdin --stdin-filename "journal-$jour.export.zst"
