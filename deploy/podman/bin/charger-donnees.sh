#!/usr/bin/env bash
# Charge les données de production dans la pile Podman, sur une base NEUVE (docs/MISE-EN-PRODUCTION-PODMAN.md, étape 4) :
#   sudo charger-donnees.sh --dump /var/tmp/vff-import/vff-production-AAAA-MM-JJ.dump [--fond /var/tmp/vff-import/france-AAAAMMJJ.pmtiles]
#
# 1. Vérifie l'empreinte du dump (fichier .sha256 à côté, fait par deploy/bin/preparer-dump-production.sh).
# 2. Arrête le site (conteneurs ARRÊTÉS, jamais supprimés) et RENOMME la base actuelle (jamais supprimée) en
#    vff_avant_chargement_<date> ; droits.sql recrée une base vide, propriété de vff_owner, avec ses extensions.
# 3. Restaure le dump sous vff_owner SANS les objets du superutilisateur, qui existent déjà ou ne lui appartiennent pas :
#    extensions et leurs commentaires, données de public.spatial_ref_sys, schémas tiger et topology de PostGIS et leurs données.
# 4. Compte les lignes des tables clés et les compare au dump.
# 5. Avec --fond : pose l'archive PMTiles et règle VFF_BASEMAP_ONLINE et VFF_BASEMAP_ARCHIVE dans /etc/vff/vff.env.
# Ensuite, à lancer par l'administrateur : deployer.sh (droits, migrations restantes, redémarrage du site).
# Retour arrière : arrêter le site, renommer vff en vff_echec_<date>, renommer vff_avant_chargement_<date> en vff,
# puis deployer.sh.
set -euo pipefail
# shellcheck source=SCRIPTDIR/lib.sh
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
exiger_root

DUMP=""
FOND=""
while (($#)); do
    case "$1" in
        --dump) DUMP="${2:?--dump demande un fichier}"; shift 2 ;;
        --fond) FOND="${2:?--fond demande un fichier}"; shift 2 ;;
        *) die "option inconnue : $1" ;;
    esac
done
[[ -n "$DUMP" ]] || die "--dump obligatoire"
[[ -f "$DUMP" && -f "$DUMP.sha256" ]] || die "dump ou empreinte absents : $DUMP(.sha256)"
[[ -z "$FOND" || -f "$FOND" ]] || die "fond de carte absent : $FOND"
podman container exists vff-postgres || die "conteneur vff-postgres absent : lancer d'abord deployer.sh"
psql_su() { podman exec -i vff-postgres psql -X -q -v ON_ERROR_STOP=1 -U postgres -d postgres "$@"; }

etape "1. empreinte du dump"
(cd "$(dirname "$DUMP")" && sha256sum --quiet -c "$(basename "$DUMP").sha256") || die "empreinte du dump fausse"
info "empreinte vérifiée : $(basename "$DUMP") ($(du -h "$DUMP" | cut -f1))"
install -m 644 "$DUMP" /srv/vff/import/vff-production.dump

etape "2. liste de restauration sans les objets du superutilisateur"
podman exec vff-postgres pg_restore -l /import/vff-production.dump > /srv/vff/import/liste-complete.txt
grep -vE '; [0-9]+ [0-9]+ (EXTENSION - |COMMENT - EXTENSION )|TABLE DATA public spatial_ref_sys | (SCHEMA|COMMENT) - (SCHEMA )?(tiger|tiger_data|topology) | (TABLE DATA|SEQUENCE SET) (tiger|tiger_data|topology) ' \
    /srv/vff/import/liste-complete.txt > /srv/vff/import/liste.txt
chmod 644 /srv/vff/import/liste-complete.txt /srv/vff/import/liste.txt
info "$(grep -c '^[0-9]' /srv/vff/import/liste-complete.txt) entrées, $(grep -c '^[0-9]' /srv/vff/import/liste.txt) restaurées ; écartées :"
{ diff <(grep '^[0-9]' /srv/vff/import/liste-complete.txt) <(grep '^[0-9]' /srv/vff/import/liste.txt) || true; } | sed -n 's/^< /     /p'

etape "3. site arrêté, base actuelle renommée (rien n'est supprimé)"
for c in vff-php vff-queue vff-schedule vff-reverb; do
    podman container exists "$c" && podman stop -t 30 "$c" > /dev/null
done
info "conteneurs du site arrêtés (Traefik et nginx répondent 502 pendant le chargement)"
ANCIENNE="vff_avant_chargement_$(date +%Y%m%d%H%M)"
[[ "$(psql_su -At -c "select count(*) from pg_database where datname = '$ANCIENNE'")" == 0 ]] || die "$ANCIENNE existe déjà"
psql_su -c "select pg_terminate_backend(pid) from pg_stat_activity where datname = 'vff' and pid <> pg_backend_pid()" > /dev/null
psql_su -c "ALTER DATABASE vff RENAME TO $ANCIENNE"
info "base précédente gardée sous le nom $ANCIENNE"

etape "4. base neuve (droits.sql : propriétaire vff_owner, extensions, droits de vff_app)"
{
    printf '\\set pw_owner %s\n' "$(lire_secret pg_owner)"
    printf '\\set pw_app %s\n' "$(lire_secret pg_app)"
    cat "$PODMAN_DIR/postgres/droits.sql"
} | psql_su > /dev/null
info "base vff recréée vide"

etape "5. restauration sous vff_owner"
debut=$SECONDS
podman exec vff-postgres pg_restore -U postgres --dbname=vff --no-owner --role=vff_owner --no-privileges \
    --exit-on-error --jobs=3 -L /import/liste.txt /import/vff-production.dump
info "restaurée en $((SECONDS - debut)) s"

etape "6. comptes de lignes (dump contre base)"
echec=0
for t in stations line_segments line_events eras station_eras line_stops media lines migrations users personal_access_tokens; do
    attendu="$(grep -cE "^[0-9]+; [0-9]+ [0-9]+ TABLE DATA public $t " /srv/vff/import/liste.txt || true)"
    n="$(podman exec vff-postgres psql -X -At -U postgres -d vff -c "select count(*) from public.$t" 2>/dev/null || echo ERREUR)"
    [[ "$attendu" == 1 ]] || { avert "$t : absente du dump"; echec=1; continue; }
    info "$(printf '%-24s %s lignes' "$t" "$n")"
    [[ "$n" =~ ^[0-9]+$ ]] || echec=1
done
for t in users personal_access_tokens; do
    [[ "$(podman exec vff-postgres psql -X -At -U postgres -d vff -c "select count(*) from public.$t")" == 0 ]] \
        || { avert "$t n'est pas vide : le dump n'a pas été nettoyé"; echec=1; }
done
[[ "$echec" == 0 ]] || die "contrôles en échec : voir ci-dessus (retour arrière en tête du script)"

if [[ -n "$FOND" ]]; then
    etape "7. fond de carte PMTiles"
    install -d -o 82 -g 82 -m 750 /srv/vff/donnees/storage/app/data/pmtiles
    install -o 82 -g 82 -m 640 "$FOND" /srv/vff/donnees/storage/app/data/pmtiles/
    archive="$(basename "$FOND")"
    garder_copie /etc/vff/vff.env
    for kv in "VFF_BASEMAP_ONLINE=true" "VFF_BASEMAP_ARCHIVE=$archive"; do
        k="${kv%%=*}"
        if grep -q "^$k=" /etc/vff/vff.env; then sed -i "s|^$k=.*|$kv|" /etc/vff/vff.env; else printf '%s\n' "$kv" >> /etc/vff/vff.env; fi
    done
    info "archive $archive posée ($(du -h "$FOND" | cut -f1)), fond libre en ligne activé"
fi

etape "fait. À lancer maintenant : sudo $PODMAN_DIR/bin/deployer.sh --ref origin/main --sans-construction"
info "(droits sur les tables restaurées, migrations restantes, redémarrage du site), puis verifier.sh."
