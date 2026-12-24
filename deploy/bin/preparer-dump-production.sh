#!/usr/bin/env bash
# Prépare, depuis la base du poste, le dump à envoyer sur le serveur (docs/MISE-EN-PRODUCTION.md, étape 4), SANS les
# données personnelles ni les secrets du poste.
#
#   deploy/bin/preparer-dump-production.sh [fichier-de-sortie]      (défaut : ~/vff-production.dump)
#
# Méthode : copie de la base source dans une base temporaire à nom littéral, nettoyage de cette copie, dump
# `--format=custom --compress=zstd:6` de la copie, contrôle. La base source n'est QUE LUE (pg_dump) ; elle n'est jamais
# modifiée. La base temporaire n'est jamais supprimée par ce script : à la fin il l'affiche avec la commande à
# lancer à la main (`dropdb`) quand tu n'en as plus besoin. Si elle existe déjà, le script s'arrête.
#
# Ce qui est vidé (TRUNCATE ... RESTART IDENTITY dans la copie), pourquoi, et ce qui est gardé :
#   users                    VIDÉE  adresses de courriel, mots de passe hachés, jetons de session « se souvenir de moi »,
#                                   double authentification (secret TOTP chiffré par l'APP_KEY du poste, empreintes des
#                                   codes de secours, dernier pas accepté) : colonnes two_factor_* vidées avec la table
#   two_factor_trusted_devices VIDÉE appareils de confiance de la double authentification (empreinte du jeton du cookie,
#                                   échéance) des comptes du poste, dépend de users ; les tentatives refusées sont comptées
#                                   dans le cache (Valkey), pas en base
#   personal_access_tokens   VIDÉE  jetons d'API (hachés) des comptes du poste
#   password_reset_tokens    VIDÉE  adresses de courriel et jetons de réinitialisation
#   sessions                 VIDÉE  (si la table existe : le pilote de session de production est Valkey)
#   webhook_subscriptions    VIDÉE  adresse, secret chiffré par l'APP_KEY du poste (illisible avec celle de production)
#   webhook_deliveries       VIDÉE  charges utiles envoyées aux abonnements, dépend des abonnements
#   notifications            VIDÉE  données de notifications destinées aux comptes du poste
#   contributions            VIDÉE  propositions faites par des comptes de test (charge utile, identités des relecteurs)
#   contribution_approvals   VIDÉE  approbations par des comptes (dépend de contributions et de users)
#   error_reports            VIDÉE  signalements : adresse de courriel de contact et texte libre de comptes de test
#   audit_events             VIDÉE  journal d'actions des comptes (acteur, contexte), dépend de contributions
#   failed_jobs              VIDÉE  charges utiles des travaux échoués (peuvent contenir des données du poste)
#   jobs, job_batches, cache, cache_locks, telescope_*, pulse_*  VIDÉES si elles existent (file et cache : éphémères)
# Gardé tel quel : tout le contenu encyclopédique (lignes, gares, tronçons, ères, événements, médias, sources, graphe,
#   accidents, audits de qualité des tronçons et des gares : segment_audits, station_audits), la table
#   `migrations`. Les colonnes `author` et `authors` de media, accident_images, bibliography_entries... sont les
#   crédits de tiers (auteurs des photos et des livres), exigés par les licences : gardées.
#   Aucune table gardée n'a de colonne qui désigne un compte du poste (clé étrangère vers users : seules
#   contributions, contribution_approvals, error_reports, audit_events, users, webhook_subscriptions et
#   two_factor_trusted_devices, toutes vidées).
#
# Variables : VFF_PG_EXEC (défaut « podman exec -i vff-db »), PGUSER (vff), SOURCE_DB (vff), TEMP_DB (nom littéral,
# défaut vff_prod_dump_tmp ; doit finir par _tmp ou _test et ne peut pas être la source).
set -euo pipefail

SORTIE="${1:-$HOME/vff-production.dump}"
read -r -a PGX <<< "${VFF_PG_EXEC:-podman exec -i vff-db}"
PGUSER="${PGUSER:-vff}"
SOURCE_DB="${SOURCE_DB:-vff}"
TEMP_DB="${TEMP_DB:-vff_prod_dump_tmp}"

die() { printf 'ERREUR : %s\n' "$*" >&2; exit 1; }
log() { printf '[%s] %s\n' "$(date +%H:%M:%S)" "$*"; }
psql_() { "${PGX[@]}" psql -U "$PGUSER" -v ON_ERROR_STOP=1 -X -At "$@"; }

[[ "$TEMP_DB" =~ ^vff_[a-z0-9_]+_(tmp|test)$ ]] || die "TEMP_DB « $TEMP_DB » : nom attendu vff_..._tmp ou vff_..._test"
[ "$TEMP_DB" != "$SOURCE_DB" ] || die "la base temporaire ne peut pas être la source"
[ "$TEMP_DB" != vff ] || die "la base temporaire ne peut pas être vff"
[[ "$SORTIE" == *.dump ]] || die "le fichier de sortie doit finir par .dump : $SORTIE"
[ ! -e "$SORTIE" ] || die "$SORTIE existe déjà : le renommer ou choisir un autre nom (rien n'est écrasé)"

[ "$(psql_ -d postgres -c "select count(*) from pg_database where datname = '$SOURCE_DB'")" = 1 ] || die "base source $SOURCE_DB introuvable"
[ "$(psql_ -d postgres -c "select count(*) from pg_database where datname = '$TEMP_DB'")" = 0 ] \
    || die "la base temporaire $TEMP_DB existe déjà. La renommer (ALTER DATABASE $TEMP_DB RENAME TO ${TEMP_DB%_tmp}_ancienne_tmp) ou la supprimer à la main (dropdb -U $PGUSER $TEMP_DB), puis relancer"

# Tables vidées (liste fermée). Celles qui n'existent pas (file, cache, sessions en base) sont ignorées.
VIDEES=(users personal_access_tokens password_reset_tokens sessions webhook_subscriptions webhook_deliveries notifications
    contributions contribution_approvals error_reports audit_events two_factor_trusted_devices failed_jobs jobs job_batches
    cache cache_locks)
# Tables clés dont le nombre de lignes doit rester identique entre la source et le dump.
CLES=(lines stations line_segments line_geometries line_events eras station_eras line_stops media sncf_gares
    segment_audits station_audits migrations)

log "création de la base temporaire $TEMP_DB"
psql_ -d postgres -c "create database \"$TEMP_DB\""

log "copie de $SOURCE_DB (lecture seule) vers $TEMP_DB"
"${PGX[@]}" pg_dump -U "$PGUSER" --format=custom --compress=0 "$SOURCE_DB" \
    | "${PGX[@]}" pg_restore -U "$PGUSER" --dbname="$TEMP_DB" --exit-on-error --no-privileges

log "nettoyage de $TEMP_DB"
existantes=()
for t in "${VIDEES[@]}" telescope_entries pulse_entries pulse_values pulse_aggregates; do
    if [ "$(psql_ -d "$TEMP_DB" -c "select to_regclass('public.$t') is not null")" = t ]; then existantes+=("public.$t"); fi
done
if [ "${#existantes[@]}" -gt 0 ]; then
    liste="$(IFS=,; echo "${existantes[*]}")"
    psql_ -d "$TEMP_DB" -c "truncate table $liste restart identity cascade"
    log "vidées : ${existantes[*]}"
fi

log "dump de $TEMP_DB vers $SORTIE"
"${PGX[@]}" pg_dump -U "$PGUSER" --format=custom --compress=zstd:6 "$TEMP_DB" > "$SORTIE"
"${PGX[@]}" pg_restore --list < "$SORTIE" > /dev/null || die "le dump n'est pas lisible : $SORTIE"

log "contrôle"
erreurs=0
for t in "${CLES[@]}"; do
    a="$(psql_ -d "$SOURCE_DB" -c "select count(*) from public.$t" 2>/dev/null || echo absente)"
    b="$(psql_ -d "$TEMP_DB" -c "select count(*) from public.$t" 2>/dev/null || echo absente)"
    if [ "$a" = "$b" ]; then printf '  OK   %-22s %s lignes\n' "$t" "$b"; else printf '  ECART %-21s source %s, copie %s\n' "$t" "$a" "$b"; erreurs=$((erreurs + 1)); fi
done
for t in "${existantes[@]}"; do
    n="$(psql_ -d "$TEMP_DB" -c "select count(*) from $t")"
    # Dans le dump lui-même : la section de données de la table ne contient aucune ligne.
    lignes="$("${PGX[@]}" pg_restore --data-only --table="${t#public.}" -f - < "$SORTIE" | awk '/^COPY /{d=1;next} /^\\\.$/{d=0} d' | wc -l)"
    if [ "$n" = 0 ] && [ "$lignes" = 0 ]; then printf '  OK   %-22s vide (copie et dump)\n' "$t"; else printf '  NON VIDE %-17s copie %s, dump %s\n' "$t" "$n" "$lignes"; erreurs=$((erreurs + 1)); fi
done
[ "$erreurs" = 0 ] || die "$erreurs contrôle(s) en échec : ne pas envoyer $SORTIE"

# Condensé et taille, pour retrouver le fichier après l'envoi.
sha="$(sha256sum "$SORTIE" | cut -d' ' -f1)"
printf '%s  %s\n' "$sha" "$(basename "$SORTIE")" > "$SORTIE.sha256"
log "dump prêt : $SORTIE ($(du -h "$SORTIE" | cut -f1)), SHA-256 dans $SORTIE.sha256"
log "base temporaire $TEMP_DB LAISSÉE EN PLACE. Quand le dump est envoyé et contrôlé : ${PGX[*]} dropdb -U $PGUSER $TEMP_DB   (à lancer à la main)"
