#!/usr/bin/env bash
# Durcissement initial du serveur de production, avant le parcours de docs/MISE-EN-PRODUCTION.md (étape 0).
# Se lance en root sur le serveur : sudo bash durcir-serveur.sh
#
# 1. Filet de sécurité : un retour arrière automatique dans 10 minutes (SSH et pare-feu d'avant), à annuler
#    à la main APRÈS avoir vérifié qu'une NOUVELLE connexion par clé passe :
#      sudo systemctl stop vff-retour-durcissement.timer
# 2. SSH : clé seulement (aucun mot de passe, ni root, ni redirection), comptes listés dans ALLOW_USERS.
# 3. Pare-feu nftables : entrée refusée sauf SSH (limité à 10 nouvelles connexions par minute et par adresse),
#    HTTP et HTTPS, ICMP ; aucun transfert entre interfaces.
# 4. LLMNR et mDNS coupés (systemd-resolved écoutait sur le port 5355 de toutes les interfaces).
# 5. Réglages réseau du noyau prudents (pas de redirections ICMP, journal des paquets martiens).
#
# Idempotent. Rien n'est supprimé : les fichiers remplacés sont copiés dans /var/backups/vff-config/.
set -euo pipefail
ALLOW_USERS="${ALLOW_USERS:-debian}"
[[ $EUID -eq 0 ]] || { echo "à lancer en root (sudo)"; exit 1; }
B=/var/backups/vff-config/durcissement-$(date +%F-%H%M%S)
install -d -m 700 "$B"

echo "== 1. filet de sécurité (retour arrière dans 10 min sauf annulation)"
cp -a /etc/ssh/sshd_config.d "$B/sshd_config.d"
nft list ruleset > "$B/nft-avant.txt" 2>/dev/null || true
[[ -e /etc/nftables.conf ]] && cp -a /etc/nftables.conf "$B/"
cat > /usr/local/sbin/vff-retour-durcissement <<'EOF'
#!/bin/sh
# Retour arrière automatique du durcissement (connexion perdue) : SSH et pare-feu d'avant.
[ -e /etc/ssh/sshd_config.d/00-vff-durcissement.conf ] && mv /etc/ssh/sshd_config.d/00-vff-durcissement.conf /etc/ssh/sshd_config.d/00-vff-durcissement.conf.retour
nft flush ruleset
systemctl disable --now nftables
systemctl reload ssh
logger -t vff "durcissement annulé par le retour arrière automatique"
EOF
chmod 700 /usr/local/sbin/vff-retour-durcissement
systemctl stop vff-retour-durcissement.timer 2>/dev/null || true
systemd-run --quiet --unit=vff-retour-durcissement --on-active=10min /usr/local/sbin/vff-retour-durcissement
systemctl list-timers vff-retour-durcissement.timer --no-pager --no-legend || true

echo "== 2. SSH par clé seulement"
cat > /etc/ssh/sshd_config.d/00-vff-durcissement.conf <<EOF
# Durcissement VFF : clé seulement, pas de root, pas de redirection. Ce fichier passe avant 50-cloud-init.conf
# (qui autorisait les mots de passe) : pour sshd, la première valeur lue l'emporte.
PasswordAuthentication no
KbdInteractiveAuthentication no
PermitEmptyPasswords no
PubkeyAuthentication yes
AuthenticationMethods publickey
PermitRootLogin no
AllowUsers ${ALLOW_USERS}
MaxAuthTries 3
LoginGraceTime 20
X11Forwarding no
AllowAgentForwarding no
AllowTcpForwarding no
PermitTunnel no
ClientAliveInterval 300
ClientAliveCountMax 2
EOF
chmod 644 /etc/ssh/sshd_config.d/00-vff-durcissement.conf
sshd -t
systemctl reload ssh
sshd -T | grep -E '^(passwordauthentication|kbdinteractiveauthentication|permitrootlogin|authenticationmethods|allowusers|allowtcpforwarding) ' | sed 's/^/   /'

echo "== 3. pare-feu nftables"
apt-get update -qq && apt-get install -y -qq nftables > /dev/null
cat > /etc/nftables.conf <<'EOF'
#!/usr/sbin/nft -f
# Pare-feu de VFF : entrée refusée sauf SSH (limité), HTTP, HTTPS et ICMP. PostgreSQL, Valkey et Reverb n'écoutent
# que sur la boucle locale. Les conteneurs de la pile Podman ont leurs chaînes et leur table dans /etc/nftables.d/
# (deploy/podman/bin/installer-hote.sh), chargées par l'include de la fin.
flush ruleset

table inet filtre {
    set ssh4 { type ipv4_addr; flags dynamic; timeout 1m; }
    set ssh6 { type ipv6_addr; flags dynamic; timeout 1m; }

    chain entree {
        type filter hook input priority filter; policy drop;
        iif lo accept
        ct state established,related accept
        ct state invalid drop
        meta l4proto ipv6-icmp accept
        meta l4proto icmp accept
        tcp dport 22 ct state new update @ssh4 { ip saddr limit rate over 10/minute burst 20 packets } drop
        tcp dport 22 ct state new update @ssh6 { ip6 saddr limit rate over 10/minute burst 20 packets } drop
        tcp dport { 22, 80, 443 } accept
    }

    chain transfert {
        type filter hook forward priority filter; policy drop;
    }

    chain sortie {
        type filter hook output priority filter; policy accept;
    }
}

# Ajouts de VFF (deploy/podman/hote/nftables) : chaînes et tables à VFF, jamais de flush.
include "/etc/nftables.d/*.nft"
EOF
install -d -m 755 /etc/nftables.d
nft -c -f /etc/nftables.conf
nft -f /etc/nftables.conf
systemctl enable --quiet nftables
nft list chain inet filtre entree | sed 's/^/   /'

echo "== 4. LLMNR et mDNS coupés"
install -d /etc/systemd/resolved.conf.d
printf '[Resolve]\nLLMNR=no\nMulticastDNS=no\n' > /etc/systemd/resolved.conf.d/vff.conf
systemctl restart systemd-resolved
ss -tlnH | awk '{print "   écoute", $4}' | sort -u

echo "== 5. réglages réseau du noyau"
cat > /etc/sysctl.d/90-vff.conf <<'EOF'
# Durcissement réseau de VFF
net.ipv4.conf.all.accept_redirects = 0
net.ipv4.conf.default.accept_redirects = 0
net.ipv6.conf.all.accept_redirects = 0
net.ipv6.conf.default.accept_redirects = 0
net.ipv4.conf.all.send_redirects = 0
net.ipv4.conf.default.send_redirects = 0
net.ipv4.conf.all.accept_source_route = 0
net.ipv6.conf.all.accept_source_route = 0
net.ipv4.conf.all.log_martians = 1
net.ipv4.tcp_syncookies = 1
kernel.kptr_restrict = 2
kernel.dmesg_restrict = 1
EOF
sysctl --quiet --system

echo "== fait. Copies d'avant : $B"
echo "   À FAIRE depuis le poste : nouvelle connexion par clé, puis : sudo systemctl stop vff-retour-durcissement.timer"
