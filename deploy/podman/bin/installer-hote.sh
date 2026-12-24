#!/usr/bin/env bash
# VFF : préparation de l'HÔTE de production pour la pile Podman (docs/MISE-EN-PRODUCTION-PODMAN.md, étape 2).
# À lancer en root depuis le dépôt cloné, APRÈS deploy/bin/durcir-serveur.sh :
#   sudo deploy/podman/bin/installer-hote.sh                 # toutes les étapes
#   sudo deploy/podman/bin/installer-hote.sh parefeu crowdsec   # seulement celles-là (liste : --liste)
#
# Idempotent : relancé, il ne change que ce qui diffère ; tout fichier remplacé est copié dans /var/backups/vff-config/.
# Ne supprime rien, ne touche ni à /etc/ssh ni au jeu de règles nftables de base (seulement des chaînes et une table
# à VFF), ne redémarre pas le serveur, ne coupe pas les mises à jour automatiques. Chaque changement réseau est
# précédé d'un retour arrière automatique dans 10 minutes, à annuler après contrôle (commande affichée).
set -euo pipefail
# shellcheck source=SCRIPTDIR/lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

ETAPES=(paquets podman reseaux parefeu noyau complements journaux audit dossiers crowdsec logrotate unites aide)
CROWDSEC_EMPREINTE=6A89E3C2303A901A889971D3376ED5326E93CD0C
ADMIN_IPV4="${VFF_ADMIN_IPV4:-90.58.127.30}"
ADMIN_IPV6="${VFF_ADMIN_IPV6:-2a01:cb05:959:1b00::/64}"

# --- 1. paquets ---------------------------------------------------------------------------------------------------
etape_paquets() {
    etape "paquets"
    export DEBIAN_FRONTEND=noninteractive
    apt-get update -qq
    apt-get install -y -qq --no-install-recommends \
        podman crun netavark aardvark-dns conmon catatonit uidmap podman-compose skopeo \
        git jq curl ca-certificates gnupg openssl restic zstd logrotate \
        auditd aide aide-common lynis debsums needrestart \
        msmtp msmtp-mta bsd-mailx >/dev/null
    # docker-compose parlerait à Podman par un socket d'API : inutile avec podman-compose, donc retiré, et le socket
    # coupé (un service de moins qui écoute, même en local).
    if dpkg -s docker-compose >/dev/null 2>&1; then
        apt-get purge -y -qq docker-compose >/dev/null && info "docker-compose retiré (podman-compose suffit)"
    fi
    systemctl disable --now podman.socket >/dev/null 2>&1 || true
    info "podman $(podman --version | awk '{print $3}'), podman-compose $(podman-compose version 2>/dev/null | awk '/podman-compose version/{print $3}')"
}

# --- 2. podman ----------------------------------------------------------------------------------------------------
etape_podman() {
    etape "podman (journald, podman-compose, plages d'identifiants pour userns auto)"
    poser "$PODMAN_DIR/hote/containers/50-vff.conf" /etc/containers/containers.conf.d/50-vff.conf || true
    # userns=auto puise dans la plage du compte « containers » (podman(1), --userns=auto).
    local f
    for f in /etc/subuid /etc/subgid; do
        if ! grep -q '^containers:' "$f"; then
            garder_copie "$f"
            echo 'containers:2147483647:2147483648' >>"$f"
            info "plage containers ajoutée à $f"
        fi
    done
}

# --- 3. réseaux Podman --------------------------------------------------------------------------------------------
# Adresses et noms d'interface fixes : nftables (30-vff-sortie.nft), nginx (set_real_ip_from), PHP-FPM
# (listen.allowed_clients) et pg_hba.conf s'y réfèrent.
creer_reseau() {
    local nom="${1:?}" iface="${2:?}" sousreseau="${3:?}" interne="${4:?}" args=()
    if podman network exists "$nom"; then
        local actuel
        actuel="$(podman network inspect "$nom" --format '{{range .Subnets}}{{.Subnet}}{{end}} {{.NetworkInterface}} {{.Internal}}')"
        [[ "$actuel" == "$sousreseau $iface $interne" ]] || die "réseau $nom différent de l'attendu ($actuel)"
        return 0
    fi
    [[ "$interne" == "true" ]] && args+=(--internal)
    podman network create "${args[@]}" --interface-name "$iface" --subnet "$sousreseau" "$nom" >/dev/null
    info "réseau créé : $nom ($sousreseau, $iface, interne=$interne)"
}
etape_reseaux() {
    etape "réseaux Podman"
    creer_reseau vff-front vfffront0 10.89.20.0/24 true
    creer_reseau vff-donnees vffdonnees0 10.89.21.0/24 true
    creer_reseau vff-sortie vffsortie0 10.89.22.0/24 false
    creer_reseau vff-web vffweb0 10.89.23.0/24 false
}

# --- 4. pare-feu --------------------------------------------------------------------------------------------------
etape_parefeu() {
    etape "pare-feu (chaînes VFF dans inet filtre, table inet vff_sortie)"
    nft list table inet filtre >/dev/null 2>&1 || die "table inet filtre absente : lancer d'abord deploy/bin/durcir-serveur.sh"
    install -d -m 755 /etc/nftables.d
    # Retour arrière : nos chaînes vidées, notre table retirée, nos fichiers renommés (pas de « flush ruleset »).
    cat >/usr/local/sbin/vff-retour-parefeu-conteneurs <<'EOF'
#!/bin/sh
# Retour arrière automatique du pare-feu des conteneurs de VFF (deploy/podman/bin/installer-hote.sh).
nft destroy table inet vff_sortie
nft flush chain inet filtre vff_entree 2>/dev/null
nft flush chain inet filtre vff_transfert 2>/dev/null
[ -e /etc/nftables.d/10-vff-chaines.nft ] && mv /etc/nftables.d/10-vff-chaines.nft /etc/nftables.d/10-vff-chaines.nft.retour
[ -e /etc/nftables.d/20-vff-sauts.nft ] && mv /etc/nftables.d/20-vff-sauts.nft /etc/nftables.d/20-vff-sauts.nft.retour
[ -e /etc/nftables.d/30-vff-sortie.nft ] && mv /etc/nftables.d/30-vff-sortie.nft /etc/nftables.d/30-vff-sortie.nft.retour
logger -t vff "pare-feu des conteneurs retiré par le retour arrière automatique"
EOF
    chmod 700 /usr/local/sbin/vff-retour-parefeu-conteneurs
    retour_arriere_programme vff-retour-parefeu 10 /usr/local/sbin/vff-retour-parefeu-conteneurs

    local f
    for f in 10-vff-chaines.nft 20-vff-sauts.nft 30-vff-sortie.nft; do
        poser "$PODMAN_DIR/hote/nftables/$f" "/etc/nftables.d/$f" 0644 || true
    done
    # Chargement au démarrage : une ligne include à la fin de /etc/nftables.conf (après la table filtre).
    if ! grep -qxF 'include "/etc/nftables.d/*.nft"' /etc/nftables.conf; then
        garder_copie /etc/nftables.conf
        printf '\n# Ajouts de VFF (deploy/podman/hote/nftables) : chaînes et tables à VFF, jamais de flush.\ninclude "/etc/nftables.d/*.nft"\n' >>/etc/nftables.conf
        info "include ajouté à /etc/nftables.conf"
    fi
    nft -c -f /etc/nftables.conf || die "nftables.conf refusé par nft -c (rien n'est appliqué)"

    # À chaud : nos chaînes (vidées puis remplies), les sauts seulement s'ils manquent, notre table.
    nft -f /etc/nftables.d/10-vff-chaines.nft
    grep -q 'jump vff_entree' < <(nft list chain inet filtre entree) || nft -f /etc/nftables.d/20-vff-sauts.nft
    nft -f /etc/nftables.d/30-vff-sortie.nft
    nft list chain inet filtre entree | sed -n '/jump vff_entree/p' | sed 's/^/   /'
    nft list chain inet filtre vff_entree | sed 's/^/   /'
    echo "   À FAIRE après contrôle (NOUVELLE connexion SSH qui passe) : systemctl stop vff-retour-parefeu.timer"
}

# --- 5. noyau -----------------------------------------------------------------------------------------------------
etape_noyau() {
    etape "noyau (sysctl, modules inutiles, vidages mémoire)"
    poser "$PODMAN_DIR/hote/sysctl/95-vff-noyau.conf" /etc/sysctl.d/95-vff-noyau.conf || true
    poser "$PODMAN_DIR/hote/modprobe/vff-modules.conf" /etc/modprobe.d/vff-modules.conf || true
    sysctl --quiet --system
    install -d /etc/security/limits.d /etc/systemd/coredump.conf.d
    printf '# VFF : aucun vidage mémoire (ils peuvent contenir des secrets).\n* hard core 0\n' >/etc/security/limits.d/90-vff-core.conf
    printf '[Coredump]\nStorage=none\nProcessSizeMax=0\n' >/etc/systemd/coredump.conf.d/90-vff.conf
}

# --- 5 bis. compléments (suggestions de Lynis raisonnables ici) ---------------------------------------------------
reglage_login_defs() {
    local cle="${1:?}" valeur="${2:?}"
    if grep -qE "^${cle}[[:space:]]" /etc/login.defs; then
        grep -qE "^${cle}[[:space:]]+${valeur}\$" /etc/login.defs && return 0
        sed -i -E "s/^${cle}[[:space:]].*/${cle}\t${valeur}/" /etc/login.defs
    else
        printf '%s\t%s\n' "$cle" "$valeur" >>/etc/login.defs
    fi
    info "login.defs : $cle $valeur"
}
etape_complements() {
    etape "compléments (Lynis) : comptes, bannière, droits, debsums"
    export DEBIAN_FRONTEND=noninteractive
    # Pas de libpam-tmpdir (suggestion de Lynis) : son TMPDIR=/tmp/user/0 dans les sessions sudo fait échouer crun
    # sur les montages idmap (« intermediate-mountpoint : Permission denied »), donc tout déploiement.
    apt-get install -y -qq --no-install-recommends apt-show-versions >/dev/null
    if dpkg -s libpam-tmpdir >/dev/null 2>&1; then apt-get purge -y -qq libpam-tmpdir >/dev/null; fi
    garder_copie /etc/login.defs
    reglage_login_defs UMASK 027
    reglage_login_defs PASS_MAX_DAYS 365
    reglage_login_defs PASS_MIN_DAYS 1
    reglage_login_defs SHA_CRYPT_MIN_ROUNDS 65536
    reglage_login_defs SHA_CRYPT_MAX_ROUNDS 65536
    local banniere='Accès réservé aux administrateurs de VFF (UnxWares SAS). Toute connexion est journalisée.'
    printf '%s\n' "$banniere" >/etc/issue
    printf '%s\n' "$banniere" >/etc/issue.net
    chmod 600 /boot/grub/grub.cfg 2>/dev/null || true
    chmod 700 /etc/cron.d /etc/cron.daily /etc/cron.weekly /etc/cron.monthly 2>/dev/null || true
    if [[ -f /etc/default/debsums ]] && ! grep -q '^CRON_CHECK=weekly' /etc/default/debsums; then
        garder_copie /etc/default/debsums
        sed -i 's/^CRON_CHECK=.*/CRON_CHECK=weekly/' /etc/default/debsums
        info "debsums : contrôle hebdomadaire des paquets installés"
    fi
}

# --- 6. journaux --------------------------------------------------------------------------------------------------
etape_journaux() {
    etape "journald persistant et borné"
    install -d -m 2755 -g systemd-journal /var/log/journal
    if poser "$PODMAN_DIR/hote/journald/vff.conf" /etc/systemd/journald.conf.d/90-vff.conf; then
        systemctl restart systemd-journald
    fi
    journalctl --disk-usage | sed 's/^/   /'
}

# --- 7. audit -----------------------------------------------------------------------------------------------------
etape_audit() {
    etape "auditd"
    if poser "$PODMAN_DIR/hote/audit/vff.rules" /etc/audit/rules.d/90-vff.rules 0640; then
        augenrules --load >/dev/null
    fi
    systemctl enable --now auditd >/dev/null 2>&1
    info "$(auditctl -l | wc -l) règles d'audit chargées"
}

# --- 8. dossiers --------------------------------------------------------------------------------------------------
# Propriétaires numériques des conteneurs (montages idmap : le disque garde les identifiants du conteneur).
dossier() { install -d -m "${2:?}" -o "${3%%:*}" -g "${3##*:}" "${1:?}"; }
etape_dossiers() {
    etape "dossiers de /srv/vff et /etc/vff"
    # Compte système de l'hôte pour Traefik (conteneur sans espace de noms utilisateur, uid 65532) : propriétaire
    # nommé de son journal et de son compte ACME (logrotate exige un nom).
    getent group vff-traefik >/dev/null || groupadd --system --gid 65532 vff-traefik
    getent passwd vff-traefik >/dev/null || useradd --system --uid 65532 --gid 65532 --no-create-home \
        --home-dir /nonexistent --shell /usr/sbin/nologin --comment "VFF Traefik (conteneur)" vff-traefik
    dossier /srv/vff 0711 root:root
    dossier /srv/vff/donnees 0711 root:root
    dossier /srv/vff/donnees/postgres 0700 70:70
    dossier /srv/vff/donnees/valkey-file 0700 999:1000
    dossier /srv/vff/donnees/valkey-cache 0700 999:1000
    dossier /srv/vff/donnees/storage 0750 82:82
    local d
    for d in app app/public app/data app/data/pmtiles app/cache app/cache/commons framework framework/cache \
        framework/cache/data framework/sessions framework/views logs; do
        dossier "/srv/vff/donnees/storage/$d" 0750 82:82
    done
    dossier /srv/vff/donnees/cache-nginx 0700 101:101
    dossier /srv/vff/donnees/traefik 0700 65532:65532
    dossier /srv/vff/import 0755 root:root
    dossier /srv/vff/config 0755 root:root
    dossier /srv/vff/sauvegardes 0700 root:root
    dossier /var/log/vff 0755 root:root
    dossier /var/log/vff/traefik 0750 65532:65532
    dossier /etc/vff 0700 root:root
    dossier /etc/vff/secrets 0700 root:root
    # Archive du fond de carte et vignettes : déposées par l'administrateur, elles doivent être à 82:82 (lisibles par
    # PHP et, par le groupe, par nginx). Sans effet si le dossier est vide.
    find /srv/vff/donnees/storage/app/data/pmtiles -xdev -maxdepth 1 -type f ! -user 82 -exec chown 82:82 {} + 2>/dev/null || true
}

# --- 9. CrowdSec --------------------------------------------------------------------------------------------------
etape_crowdsec() {
    etape "CrowdSec (dépôt épinglé par clé, AppSec, bouncer nftables, liste blanche)"
    local tmp empreinte
    tmp="$(mktemp -d)"
    if [[ ! -s /usr/share/keyrings/crowdsec-vff.gpg ]]; then
        curl -fsSL https://packagecloud.io/crowdsec/crowdsec/gpgkey -o "$tmp/crowdsec.asc"
        empreinte="$(gpg --homedir "$tmp" --show-keys --with-colons "$tmp/crowdsec.asc" 2>/dev/null | awk -F: '/^fpr/{print $10; exit}')"
        [[ "$empreinte" == "$CROWDSEC_EMPREINTE" ]] || die "clé du dépôt CrowdSec inattendue : $empreinte"
        gpg --homedir "$tmp" --dearmor <"$tmp/crowdsec.asc" >/usr/share/keyrings/crowdsec-vff.gpg
        info "clé CrowdSec vérifiée : $empreinte"
    fi
    unlink "$tmp/crowdsec.asc" 2>/dev/null || true
    rmdir "$tmp" 2>/dev/null || true
    echo 'deb [signed-by=/usr/share/keyrings/crowdsec-vff.gpg] https://packagecloud.io/crowdsec/crowdsec/any any main' >"$tmp.list"
    poser "$tmp.list" /etc/apt/sources.list.d/crowdsec.list || true
    unlink "$tmp.list"
    # Le dépôt tiers ne fournit QUE CrowdSec et son bouncer (priorité 100 pour tout le reste) ; il passe devant le
    # crowdsec 1.4 de Debian, sans AppSec.
    printf '%s\n' '# VFF : du dépôt de CrowdSec, seulement CrowdSec et son bouncer nftables.' \
        'Package: *' 'Pin: origin packagecloud.io' 'Pin-Priority: 100' '' \
        'Package: crowdsec crowdsec-firewall-bouncer-nftables' 'Pin: origin packagecloud.io' 'Pin-Priority: 990' \
        >"$tmp.pref"
    poser "$tmp.pref" /etc/apt/preferences.d/vff-crowdsec || true
    unlink "$tmp.pref"
    # Mises à jour de sécurité automatiques : CrowdSec en fait partie.
    printf '%s\n' '// VFF : CrowdSec (dépôt packagecloud) mis à jour avec les correctifs de sécurité.' \
        'Unattended-Upgrade::Origins-Pattern { "site=packagecloud.io,component=main"; };' >"$tmp.uu"
    poser "$tmp.uu" /etc/apt/apt.conf.d/52vff-crowdsec || true
    unlink "$tmp.uu"
    export DEBIAN_FRONTEND=noninteractive
    apt-get update -qq
    apt-get install -y -qq crowdsec >/dev/null
    apt-get install -y -qq crowdsec-firewall-bouncer-nftables >/dev/null
    info "$(cscli version 2>&1 | awk '/^version:/{print "crowdsec " $2}')"

    cscli hub update >/dev/null
    cscli collections install crowdsecurity/linux crowdsecurity/sshd crowdsecurity/traefik crowdsecurity/http-cve \
        crowdsecurity/base-http-scenarios crowdsecurity/appsec-virtual-patching crowdsecurity/appsec-generic-rules \
        crowdsecurity/appsec-crs >/dev/null
    cscli hub upgrade >/dev/null

    local f change=0
    for f in vff-ssh.yaml vff-traefik.yaml vff-appsec.yaml; do
        poser "$PODMAN_DIR/crowdsec/acquis.d/$f" "/etc/crowdsec/acquis.d/$f" 0644 && change=1
    done
    poser "$PODMAN_DIR/crowdsec/parsers/s02-enrich/vff-liste-blanche.yaml" /etc/crowdsec/parsers/s02-enrich/vff-liste-blanche.yaml && change=1
    poser "$PODMAN_DIR/crowdsec/profiles.yaml" /etc/crowdsec/profiles.yaml && change=1
    poser "$PODMAN_DIR/crowdsec/notifications/vff-courriel.yaml.modele" /etc/crowdsec/notifications/vff-courriel.yaml.modele 0600 || true
    # Le fichier de journal de Traefik doit exister pour l'acquisition.
    [[ -e /var/log/vff/traefik/access.log ]] || install -m 0640 -o 65532 -g 65532 /dev/null /var/log/vff/traefik/access.log
    crowdsec -c /etc/crowdsec/config.yaml -t 2>&1 | tail -n 2 | sed 's/^/   /'
    if [[ "$change" == 1 ]] || ! systemctl is-active --quiet crowdsec; then
        systemctl restart crowdsec
    fi
    systemctl enable --quiet crowdsec crowdsec-firewall-bouncer
    systemctl restart crowdsec-firewall-bouncer

    # Liste blanche centralisée (couvre aussi AppSec et la liste communautaire).
    cscli allowlists inspect vff-admin >/dev/null 2>&1 || cscli allowlists create vff-admin -d "administration de VFF" >/dev/null
    cscli allowlists add vff-admin "$ADMIN_IPV4" "$ADMIN_IPV6" -d "poste de Baptiste" >/dev/null 2>&1 || true

    # Clé du bouncer de Traefik (secret, jamais affichée).
    if [[ ! -s "$SECRETS/traefik_lapi" ]]; then
        if grep -q '^vff-traefik,' < <(cscli bouncers list -o raw 2>/dev/null); then cscli bouncers delete vff-traefik >/dev/null; fi
        ( umask 077; cscli bouncers add vff-traefik -o raw >"$SECRETS/traefik_lapi" )
        info "clé du bouncer vff-traefik créée : $SECRETS/traefik_lapi"
    fi
    cscli bouncers list -o human 2>/dev/null | sed -n '1,8p' | sed 's/^/   /'
}

# --- 10. logrotate ------------------------------------------------------------------------------------------------
etape_logrotate() {
    etape "logrotate (journal d'accès de Traefik, 14 jours)"
    poser "$PODMAN_DIR/hote/logrotate/vff-traefik" /etc/logrotate.d/vff-traefik || true
    if grep -q '^error' < <(logrotate --debug /etc/logrotate.d/vff-traefik 2>&1); then
        die "logrotate refuse /etc/logrotate.d/vff-traefik"
    fi
    info "logrotate : configuration valide"
}

# --- 11. unités systemd -------------------------------------------------------------------------------------------
etape_unites() {
    etape "unités systemd (pile au démarrage ; sauvegarde, alertes, export des journaux posés mais NON activés)"
    local u
    for u in vff-pile.service vff-sauvegarde.service vff-sauvegarde.timer vff-alerte-echec@.service \
        vff-alertes-journal.service vff-alertes-journal.timer vff-journaux-export.service vff-journaux-export.timer; do
        poser "$PODMAN_DIR/hote/systemd/$u" "/etc/systemd/system/$u" || true
    done
    systemctl daemon-reload
    systemd-analyze verify /etc/systemd/system/vff-pile.service 2>&1 | grep -v '^$' | sed 's/^/   /' || true
    systemctl enable --quiet vff-pile.service
    info "vff-pile.service activée au démarrage ; vff-sauvegarde.timer, vff-alertes-journal, vff-journaux-export : à activer (doc)"
}

# --- 12. AIDE -----------------------------------------------------------------------------------------------------
etape_aide() {
    etape "AIDE (contrôle d'intégrité : base initiale, passage quotidien)"
    poser "$PODMAN_DIR/hote/aide/90_vff_exclusions" /etc/aide/aide.conf.d/90_vff_exclusions || true
    if [[ ! -s /var/lib/aide/aide.db ]]; then
        info "base initiale en cours (quelques minutes)"
        nice -n 10 aideinit --yes --force >/dev/null 2>&1 || die "aideinit a échoué"
    fi
    stat -c '   %n : %s octets, %y' /var/lib/aide/aide.db
    systemctl enable --now --quiet dailyaidecheck.timer
    systemctl list-timers dailyaidecheck.timer --no-pager --no-legend | sed 's/^/   /'
}

# --- programme ----------------------------------------------------------------------------------------------------
exiger_root
# shellcheck source=/dev/null
. /etc/os-release
[[ "${VERSION_CODENAME:-}" == "trixie" ]] || die "Debian 13 (trixie) attendue, trouvé : ${PRETTY_NAME:-?}"
if [[ "${1:-}" == "--liste" ]]; then printf '%s\n' "${ETAPES[@]}"; exit 0; fi
choisies=("$@")
[[ ${#choisies[@]} -gt 0 ]] || choisies=("${ETAPES[@]}")
for e in "${choisies[@]}"; do
    [[ " ${ETAPES[*]} " == *" $e "* ]] || die "étape inconnue : $e (liste : --liste)"
    "etape_$e"
done
etape "fait. Copies des fichiers remplacés : $SAUVEGARDE_CONFIG (s'il y en a)"
