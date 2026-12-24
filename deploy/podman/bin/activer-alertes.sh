#!/usr/bin/env bash
# VFF : active les alertes par courriel (relais SMTP de la messagerie d'UnxWares chez Hetzner), une fois connus :
#   /etc/vff/alertes.env (root, 600) : SMTP_HOTE, SMTP_PORT (587 ou 465), SMTP_UTILISATEUR, SMTP_CHIFFREMENT
#       (starttls pour 587, ssltls pour 465), ALERTE_EXPEDITEUR, ALERTE_DESTINATAIRE ;
#   /etc/vff/secrets/smtp_password (root, 600).
#   sudo deploy/podman/bin/activer-alertes.sh
# Pose : /etc/msmtprc ; échec de n'importe quelle unité -> courriel (OnFailure=) ; connexions SSH et sudo toutes les
# 5 minutes ; bannissements de CrowdSec (plugin courriel). Puis envoie un courriel d'essai.
set -euo pipefail
# shellcheck source=SCRIPTDIR/lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
exiger_root
[[ -s /etc/vff/alertes.env && "$(stat -c %a /etc/vff/alertes.env)" == 600 ]] || die "/etc/vff/alertes.env (600) manquant"
[[ -s "$SECRETS/smtp_password" ]] || die "$SECRETS/smtp_password manquant"
# shellcheck disable=SC1091
. /etc/vff/alertes.env
: "${SMTP_HOTE:?}" "${SMTP_PORT:?}" "${SMTP_UTILISATEUR:?}" "${SMTP_CHIFFREMENT:?}" "${ALERTE_EXPEDITEUR:?}" "${ALERTE_DESTINATAIRE:?}"

etape "msmtp"
tls_starttls=on; [[ "$SMTP_CHIFFREMENT" == ssltls ]] && tls_starttls=off
( umask 077; cat >/etc/msmtprc <<FIN
# VFF : relais d'envoi des alertes (deploy/podman/bin/activer-alertes.sh). Mot de passe lu dans un fichier root 600.
defaults
auth on
tls on
tls_starttls $tls_starttls
tls_trust_file /etc/ssl/certs/ca-certificates.crt
syslog LOG_MAIL
account vff
host $SMTP_HOTE
port $SMTP_PORT
user $SMTP_UTILISATEUR
passwordeval "cat $SECRETS/smtp_password"
from $ALERTE_EXPEDITEUR
account default : vff
FIN
)

etape "échec d'unité systemd -> courriel"
install -d /etc/systemd/system/service.d /etc/systemd/system/vff-alerte-echec@.service.d
printf '[Unit]\nOnFailure=vff-alerte-echec@%%n.service\n' >/etc/systemd/system/service.d/90-vff-alerte.conf
printf '[Unit]\nOnFailure=\n' >/etc/systemd/system/vff-alerte-echec@.service.d/99-sans-alerte.conf
systemctl daemon-reload

etape "connexions SSH et sudo"
install -m 644 "$PODMAN_DIR/hote/systemd/vff-alertes-journal.timer" /etc/systemd/system/vff-alertes-journal.timer
systemctl daemon-reload
systemctl enable --now vff-alertes-journal.timer

etape "CrowdSec : courriel à chaque bannissement"
sed -e "s|@SMTP_HOTE@|$SMTP_HOTE|" -e "s|@SMTP_PORT@|$SMTP_PORT|" -e "s|@SMTP_UTILISATEUR@|$SMTP_UTILISATEUR|" \
    -e "s|@SMTP_CHIFFREMENT@|$( [[ "$SMTP_CHIFFREMENT" == ssltls ]] && echo ssltls || echo starttls )|" \
    -e "s|@ALERTE_EXPEDITEUR@|$ALERTE_EXPEDITEUR|" -e "s|@ALERTE_DESTINATAIRE@|$ALERTE_DESTINATAIRE|" \
    /etc/crowdsec/notifications/vff-courriel.yaml.modele >/etc/crowdsec/notifications/vff-courriel.yaml.nouveau
# Le mot de passe est inséré par awk depuis le fichier (jamais en argument de commande).
awk -v f="$SECRETS/smtp_password" 'BEGIN { getline mdp < f } { gsub(/@SMTP_MOT_DE_PASSE@/, mdp); print }' \
    /etc/crowdsec/notifications/vff-courriel.yaml.nouveau >/etc/crowdsec/notifications/vff-courriel.yaml
chmod 600 /etc/crowdsec/notifications/vff-courriel.yaml
unlink /etc/crowdsec/notifications/vff-courriel.yaml.nouveau
garder_copie /etc/crowdsec/profiles.yaml
sed -i -e 's/^#notifications:$/notifications:/' -e 's/^#  - vff_courriel$/  - vff_courriel/' /etc/crowdsec/profiles.yaml
crowdsec -c /etc/crowdsec/config.yaml -t
systemctl restart crowdsec

etape "courriel d'essai"
"$PODMAN_DIR/bin/alerte.sh" "essai des alertes" "uptime"
info "envoyé à $ALERTE_DESTINATAIRE (voir journalctl -t msmtp en cas de doute)"
