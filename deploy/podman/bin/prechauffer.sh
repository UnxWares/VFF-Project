#!/usr/bin/env bash
# Préchauffe le site après un démarrage du serveur (demarrer-pile.sh) ou un déploiement (deployer.sh), qui le lancent
# détaché, en arrière-plan. Après un démarrage, PostgreSQL relit tout depuis le disque et chaque nouveau conteneur PHP
# recompile son code : les premières pages prenaient 4 à 5 s (24/12/2026). Ici, les pages les plus vues sont demandées
# à nginx par le réseau interne, UNE À LA FOIS (un seul processus PHP occupé sur les 12), puis les tuiles des petits
# zooms de l'ère actuelle sont calculées si elles manquent au cache (vff:warm-tiles, en priorité basse). Lecture
# seule : aucune écriture en base ; le cache se remplit comme lors d'une visite. Résumé dans le journal
# (journalctl -t vff-prechauffage).
set -uo pipefail

journal() { logger -t vff-prechauffage -- "$*" 2>/dev/null || echo "$*"; }

ip="$(podman inspect -f '{{with index .NetworkSettings.Networks "vff-web"}}{{.IPAddress}}{{end}}' vff-nginx 2>/dev/null)"
[[ -n "$ip" ]] || { journal "nginx introuvable : rien de préchauffé"; exit 0; }

# Lectures simples en base (ère actuelle, lignes soutenues présentées à l'accueil) ; vide si la base ne répond pas.
lire() { podman exec vff-postgres psql -X -At -U postgres -d vff -c "$1" 2>/dev/null; }
annee="$(lire "SELECT year FROM eras WHERE is_current ORDER BY year DESC LIMIT 1")"
mapfile -t soutenues < <(lire "SELECT slug FROM lines WHERE advocacy IS NOT NULL ORDER BY id LIMIT 12")

PAGES=(/ /maps /lines /stations /network /chronology /materials /accidents /tourist-railways /heritage /departments /companies)
[[ "$annee" =~ ^[0-9]{4}$ ]] && PAGES+=("/api/v1/eras/$annee/stations.geojson")
for slug in "${soutenues[@]}"; do
    [[ "$slug" =~ ^[a-z0-9-]+$ ]] && PAGES+=("/lines/$slug")
done

debut=$SECONDS
lentes=()
echecs=0
for chemin in "${PAGES[@]}"; do
    mesure="$(nice -n 19 curl -s -o /dev/null -m 120 -w '%{http_code} %{time_total}' \
        -H 'Host: vff-project.org' -H 'X-Forwarded-Proto: https' -H 'Accept-Encoding: gzip' "http://$ip:8080$chemin")" || true
    code="${mesure%% *}"
    duree="${mesure##* }"
    [[ "$code" == 200 ]] || echecs=$((echecs + 1))
    [[ "${duree%%.*}" =~ ^[0-9]+$ ]] && ((${duree%%.*} >= 2)) && lentes+=("$chemin ${duree%%.*} s")
done

tuiles="non"
if [[ "$annee" =~ ^[0-9]{4}$ ]] \
    && podman exec vff-php nice -n 19 php artisan vff:warm-tiles --era="$annee" --max-zoom=6 --fields=map --pause-ms=50 >/dev/null 2>&1; then
    tuiles="oui"
fi

journal "préchauffage : ${#PAGES[@]} pages en $((SECONDS - debut)) s, ${echecs} sans réponse 200, plus de 2 s : ${lentes[*]:-aucune} ; tuiles de l'ère ${annee:-?} : ${tuiles}"
