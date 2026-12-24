#!/usr/bin/env bash
# VFF, fonctions communes des scripts de deploy/podman/bin (à sourcer, jamais à lancer).
# Règles (incident du 28/10/2026) : aucune suppression récursive, aucun joker dans une suppression, aucun rsync
# avec suppression ; un fichier remplacé est d'abord copié dans /var/backups/vff-config/.

PODMAN_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
export PODMAN_DIR
SAUVEGARDE_CONFIG="/var/backups/vff-config/$(date +%F-%H%M%S)-$(basename -- "$0" .sh)"
SECRETS=/etc/vff/secrets
PILE_ENV=/etc/vff/pile.env

etape() { printf '\n== %s\n' "$*"; }
info() { printf '   %s\n' "$*"; }
avert() { printf '   ATTENTION : %s\n' "$*" >&2; }
die() { printf 'ERREUR : %s\n' "$*" >&2; exit 1; }

exiger_root() { [[ $EUID -eq 0 ]] || die "à lancer en root (sudo)"; }

# Copie la version en place d'un fichier avant de la remplacer (jamais de suppression).
garder_copie() {
    local f="${1:?}"
    [[ -e "$f" ]] || return 0
    install -d -m 700 "$SAUVEGARDE_CONFIG"
    cp -a -- "$f" "$SAUVEGARDE_CONFIG/"
}

# Pose un fichier s'il diffère (copie de l'ancien d'abord). Renvoie 0 si le fichier a changé, 1 sinon.
poser() {
    local src="${1:?}" dst="${2:?}" mode="${3:-0644}" proprio="${4:-root:root}"
    if [[ -f "$dst" ]] && cmp -s -- "$src" "$dst"; then
        chmod "$mode" -- "$dst"
        chown "$proprio" -- "$dst"
        return 1
    fi
    garder_copie "$dst"
    install -D -m "$mode" -o "${proprio%%:*}" -g "${proprio##*:}" -- "$src" "$dst"
    info "posé : $dst"
    return 0
}

# Secret aléatoire dans /etc/vff/secrets/<nom> (root, 600), créé une seule fois.
secret_genere() {
    local nom="${1:?}" octets="${2:-32}" f="$SECRETS/${1:?}"
    [[ "$nom" =~ ^[a-z0-9_]+$ ]] || die "nom de secret invalide : $nom"
    install -d -m 700 -o root -g root "$SECRETS"
    if [[ ! -s "$f" ]]; then
        ( umask 077; openssl rand -hex "$octets" >"$f" )
        info "secret créé : $f"
    fi
    chmod 600 -- "$f"
}

# Lit un secret (sans saut de ligne final) ; vide si absent.
lire_secret() {
    local f="$SECRETS/${1:?}"
    [[ -s "$f" ]] && tr -d '\n' <"$f"
    return 0
}

# Commande podman compose de la pile.
pile() {
    podman compose --env-file "$PILE_ENV" -f "$PODMAN_DIR/compose.yaml" "$@"
}

# Retour arrière automatique d'un changement réseau : programme une commande dans N minutes, sauf annulation.
retour_arriere_programme() {
    local unite="${1:?}" minutes="${2:?}" commande="${3:?}"
    systemctl stop "$unite.timer" 2>/dev/null || true
    systemctl reset-failed "$unite.service" 2>/dev/null || true
    systemd-run --quiet --unit="$unite" --on-active="${minutes}min" /bin/sh -c "$commande"
    info "retour arrière programmé dans $minutes min (annuler : systemctl stop $unite.timer)"
}
