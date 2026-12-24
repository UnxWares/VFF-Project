#!/usr/bin/env bash
# Démarre la pile Podman au démarrage du serveur (vff-pile.service), conteneur par conteneur dans l'ordre des
# dépendances, avec des reprises : `podman compose start` lançait tout en même temps, et le 24/12/2026 un conteneur
# Valkey relancé par sa propre règle de redémarrage a fait échouer le planificateur (« container state improper »).
# Ne crée ni ne recrée jamais de conteneur : il démarre ceux que deployer.sh a créés. Code 1 si l'un ne tourne pas
# (l'unité échoue alors et vff-alerte-echec@ prévient).
set -uo pipefail

ORDRE=(vff-postgres vff-valkey-file vff-valkey-cache vff-php vff-queue vff-schedule vff-reverb vff-nginx vff-traefik)
ESSAIS=5

tourne() { [[ "$(podman inspect -f '{{.State.Running}}' "$1" 2>/dev/null)" == true ]]; }

demarrer() {
    local c="$1" i
    podman container exists "$c" || { echo "absent : $c (lancer deployer.sh)"; return 1; }
    for i in $(seq 1 "$ESSAIS"); do
        tourne "$c" && { echo "en marche : $c"; return 0; }
        podman start "$c" > /dev/null 2>&1 || true
        sleep $((i * 2))
    done
    tourne "$c" && { echo "en marche : $c"; return 0; }
    echo "ÉCHEC : $c ne démarre pas après $ESSAIS essais"
    return 1
}

echecs=0
for c in "${ORDRE[@]}"; do
    demarrer "$c" || echecs=$((echecs + 1))
    if [[ "$c" == vff-postgres ]]; then
        for _ in $(seq 1 60); do
            podman exec vff-postgres pg_isready -q -h /var/run/postgresql -U postgres 2> /dev/null && break
            sleep 2
        done
    fi
done
# Un conteneur du projet que la liste ignore : le signaler sans le démarrer.
for c in $(podman ps -a --filter label=io.podman.compose.project=vff --format '{{.Names}}'); do
    [[ " ${ORDRE[*]} " == *" $c "* ]] || echo "hors liste (non démarré) : $c"
done
[[ "$echecs" == 0 ]] || { echo "$echecs conteneur(s) en échec"; exit 1; }
# Liste blanche du relais Commons : reconstruite tout de suite si le cache l'a perdue (photos en 503 sinon).
podman exec vff-php php artisan vff:commons-allowlist --refresh > /dev/null 2>&1 \
    || echo "liste blanche du relais Commons non reconstruite (le planificateur s'en charge dans les 10 minutes)"
# Pages les plus vues et tuiles des petits zooms demandées une à une, détaché (journalctl -t vff-prechauffage).
setsid -f "$(dirname "$0")/prechauffer.sh" < /dev/null > /dev/null 2>&1 || echo "préchauffage non lancé"
echo "pile démarrée"
