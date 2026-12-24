#!/usr/bin/env bash
# VFF : connexions SSH réussies et usages de sudo depuis le passage précédent (curseur de journald), envoyés en
# UN courriel (vff-alertes-journal.timer, toutes les 5 minutes, activé par activer-alertes.sh).
set -euo pipefail
install -d -m 700 /var/lib/vff-alertes
lignes="$(journalctl --cursor-file=/var/lib/vff-alertes/curseur -q -o short-iso --no-pager \
    _SYSTEMD_UNIT=ssh.service + SYSLOG_IDENTIFIER=sudo | grep -E 'Accepted (publickey|password|keyboard)|COMMAND=' || true)"
[[ -n "$lignes" ]] || exit 0
n="$(printf '%s\n' "$lignes" | wc -l)"
printf '%s\n' "$lignes" | "$(dirname "$0")/alerte.sh" "$n connexion(s) SSH ou commande(s) sudo"
