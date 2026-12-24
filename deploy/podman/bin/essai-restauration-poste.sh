#!/usr/bin/env bash
# VFF : essai mensuel de restauration, SUR LE POSTE de Baptiste (le disque du serveur n'a pas la place d'une
# seconde base de 8 Go). Lit la dernière sauvegarde restic, la restaure dans un PostgreSQL jetable (même image que la
# production, épinglée par condensé), compare les comptes de lignes, puis arrête le conteneur (--rm).
#   RESTIC_REPOSITORY=... RESTIC_PASSWORD_FILE=... AWS_ACCESS_KEY_ID=... AWS_SECRET_ACCESS_KEY=... \
#       deploy/podman/bin/essai-restauration-poste.sh <dossier de travail vide, 20 Go libres>
# Ne supprime rien : le dossier de travail garde le dump restauré ; le vider soi-même après l'essai.
set -euo pipefail
TRAVAIL="${1:?usage : $0 <dossier de travail vide>}"
IMAGE=docker.io/postgis/postgis:18-3.7-alpine@sha256:ff98c115b17f2291395442fc1f376e20591a3e64f3c10758624532c4f2e2d7a6
NOM="vff-essai-restauration-$$"
[[ -d "$TRAVAIL" ]] || mkdir -p -- "$TRAVAIL"
[[ -z "$(ls -A -- "$TRAVAIL")" ]] || { echo "le dossier $TRAVAIL doit être vide" >&2; exit 1; }
: "${RESTIC_REPOSITORY:?}" "${RESTIC_PASSWORD_FILE:?}"

echo "== 1. restic : dernière sauvegarde de la base"
restic snapshots --tag vff-db --latest 1
restic restore latest --tag vff-db --target "$TRAVAIL"
restic restore latest --tag vff-fichiers --target "$TRAVAIL" --include /srv/vff/sauvegardes
dump="$(find "$TRAVAIL" -name vff.dump -type f | head -n 1)"
[[ -n "$dump" ]] || { echo "vff.dump introuvable dans la sauvegarde" >&2; exit 1; }
cp -n "$TRAVAIL/srv/vff/sauvegardes/vff.dump.zst.sha256" "$(dirname -- "$dump")/vff.dump.sha256"
cp -n "$TRAVAIL/srv/vff/sauvegardes/vff.dump.zst.counts" "$(dirname -- "$dump")/vff.dump.counts"
( cd "$(dirname -- "$dump")" && grep '  vff.dump$' vff.dump.sha256 | sha256sum --check )

echo "== 2. PostgreSQL jetable ($NOM)"
podman run -d --rm --name "$NOM" -e POSTGRES_PASSWORD=essai -v "$(dirname -- "$dump"):/sauvegarde:ro,z" "$IMAGE" >/dev/null
trap 'podman stop -t 5 "$NOM" >/dev/null 2>&1 || true' EXIT
for _ in $(seq 1 60); do podman exec "$NOM" pg_isready -q -U postgres && break; sleep 2; done
podman exec "$NOM" psql -q -U postgres -c "create role vff_owner; create role vff_app; create database vff owner vff_owner"
for e in postgis pg_trgm unaccent fuzzystrmatch postgis_topology postgis_tiger_geocoder; do
    podman exec "$NOM" psql -q -U postgres -d vff -c "create extension if not exists $e"
done

echo "== 3. restauration"
podman exec "$NOM" pg_restore -U postgres --dbname=vff --no-owner --role=vff_owner --no-privileges --no-comments \
    --exit-on-error --jobs=4 /sauvegarde/vff.dump

echo "== 4. comptes de lignes (sauvegarde / restaurée)"
ecart=0
while IFS='=' read -r table attendu; do
    obtenu="$(podman exec "$NOM" psql -X -At -U postgres -d vff -c "select count(*) from public.\"$table\"" 2>/dev/null || echo absente)"
    etat=ok; [[ "$obtenu" == "$attendu" ]] || { etat=ÉCART; ecart=1; }
    printf '  %-16s %-10s %-10s %s\n' "$table" "$attendu" "$obtenu" "$etat"
done <"$(dirname -- "$dump")/vff.dump.counts"
if [[ "$ecart" != 0 ]]; then echo "essai de restauration : ÉCARTS" >&2; exit 1; fi
echo "essai de restauration RÉUSSI"
