#!/usr/bin/env bash
# Arrête la pile Podman (vff-pile.service, ExecStop) après avoir fait enregistrer les deux Valkey sur disque : le
# processus d'amorçage de leur image ne leur transmet pas le signal d'arrêt (« Permission denied », 24/12/2026), si bien
# qu'ils étaient tués au bout du délai sans enregistrer, et le cache repartait vide (pages lentes) après un redémarrage.
set -uo pipefail
for v in file cache; do
    c="vff-valkey-$v"
    secret="/etc/vff/secrets/valkey_$v"
    tourne="$(podman inspect -f '{{.State.Running}}' "$c" 2>/dev/null || true)"
    if [[ "$tourne" == true && -s "$secret" ]]; then
        # Mot de passe transmis par l'environnement (`-e REDISCLI_AUTH` sans valeur le recopie), jamais en argument.
        if REDISCLI_AUTH="$(tr -d '\n' < "$secret")" podman exec -e REDISCLI_AUTH "$c" valkey-cli SAVE > /dev/null 2>&1; then
            echo "$c : enregistré sur disque"
        else
            echo "$c : enregistrement impossible (arrêt quand même)"
        fi
    fi
done
exec podman compose --env-file /etc/vff/pile.env -f /srv/vff/code/deploy/podman/compose.yaml stop
