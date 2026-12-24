#!/usr/bin/env bash
# VFF : mises à jour de la pile Podman (docs/MISE-EN-PRODUCTION-PODMAN.md, « Mettre à jour »).
#   sudo deploy/podman/bin/mettre-a-jour.sh --code [origin/main]   # nouvelle version du site (= deployer.sh --ref)
#   sudo deploy/podman/bin/mettre-a-jour.sh --images               # images de base : condensé épinglé / publié
#   sudo deploy/podman/bin/mettre-a-jour.sh --systeme              # paquets Debian et CrowdSec, règles du hub
# Les condensés des images sont dans le dépôt (compose.yaml, Containerfile) : --images ne change rien sur le serveur,
# il dit quelle ligne changer dans le dépôt ; la nouvelle image passe ensuite par un déploiement normal (--code).
set -euo pipefail
# shellcheck source=SCRIPTDIR/lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
exiger_root

case "${1:-}" in
    --code)
        exec "$PODMAN_DIR/bin/deployer.sh" --ref "${2:-origin/main}"
        ;;
    --images)
        etape "images épinglées : condensé du dépôt / condensé publié de la même étiquette"
        a_jour=0; perimees=0
        while IFS= read -r ref; do
            nom="${ref%@*}"; epingle="${ref##*@sha256:}"
            publie="$(skopeo inspect --raw "docker://$nom" 2>/dev/null | sha256sum | cut -d' ' -f1)"
            if [[ "$publie" == "$epingle" ]]; then
                info "à jour     $nom"; a_jour=$((a_jour + 1))
            else
                info "NOUVEAU    $nom : sha256:$publie (épinglé sha256:${epingle:0:12}…) ; lire les notes de version, puis"
                info "           remplacer le condensé dans deploy/podman/compose.yaml ou Containerfile et déployer"
                perimees=$((perimees + 1))
            fi
        done < <(grep -hoE '(docker\.io/[a-z0-9._/-]+:[A-Za-z0-9._-]+@sha256:[0-9a-f]{64})' \
            "$PODMAN_DIR/compose.yaml" "$PODMAN_DIR/Containerfile" | sort -u)
        info "$a_jour à jour, $perimees à revoir. Versions plus récentes (nouvelle étiquette) : skopeo list-tags docker://<image>"
        ;;
    --systeme)
        etape "paquets Debian (les correctifs de sécurité passent déjà chaque jour par unattended-upgrades)"
        export DEBIAN_FRONTEND=noninteractive
        apt-get update -qq
        apt-get upgrade -y -qq
        etape "règles de CrowdSec (hub)"
        cscli hub update >/dev/null
        cscli hub upgrade
        systemctl reload crowdsec
        [[ -f /run/reboot-required ]] && avert "redémarrage du noyau en attente (/run/reboot-required) : à planifier"
        etape "contrôles"
        "$PODMAN_DIR/bin/verifier.sh"
        ;;
    *)
        die "usage : $0 --code [ref] | --images | --systeme"
        ;;
esac
