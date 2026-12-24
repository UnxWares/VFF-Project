#!/usr/bin/env bash
# VFF : envoie une alerte par courriel (msmtp, relais SMTP de la messagerie d'UnxWares).
#   alerte.sh "<sujet>" ["<commande dont la sortie va dans le corps>"]   (corps aussi lu sur l'entrée standard)
# Tant que les alertes ne sont pas activées (deploy/podman/bin/activer-alertes.sh), écrit seulement dans journald.
set -euo pipefail
sujet="${1:?sujet manquant}"
commande="${2:-}"
corps="$( { [[ -t 0 ]] || cat; [[ -n "$commande" ]] && bash -c "$commande" 2>&1 | head -n 60; } || true)"
logger -t vff-alerte -- "$sujet"
if [[ ! -s /etc/msmtprc || ! -s /etc/vff/alertes.env ]]; then
    exit 0
fi
# shellcheck disable=SC1091
. /etc/vff/alertes.env
{
    printf 'From: %s\nTo: %s\nSubject: [VFF %s] %s\nContent-Type: text/plain; charset=utf-8\n\n' \
        "$ALERTE_EXPEDITEUR" "$ALERTE_DESTINATAIRE" "$(hostname -s)" "$sujet"
    printf '%s\n\n%s\n' "$(date -Is)" "$corps"
} | msmtp --file=/etc/msmtprc -t || logger -t vff-alerte "courriel non envoyé : $sujet"
