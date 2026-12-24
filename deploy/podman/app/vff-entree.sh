#!/bin/sh
# VFF, point d'entrée des conteneurs de l'application (php, file, planificateur, Reverb, migrations).
# 1. masque 027 : les fichiers écrits dans storage/ sont lisibles par le groupe www-data (nginx en fait partie),
#    jamais par les autres ;
# 2. dossiers de storage/ (volume) créés s'ils manquent ;
# 3. caches de Laravel (configuration, routes, évènements) écrits dans /tmp (tmpfs), le code étant en lecture seule :
#    .env (le secret Podman) est lu une fois ici, puis plus jamais par les requêtes.
set -eu
umask 0027

for d in app/public app/data/pmtiles app/cache/commons framework/cache/data framework/sessions framework/views logs; do
    [ -d "/app/storage/$d" ] || mkdir -p "/app/storage/$d"
done

export APP_CONFIG_CACHE=/tmp/laravel/config.php
export APP_ROUTES_CACHE=/tmp/laravel/routes-v7.php
export APP_EVENTS_CACHE=/tmp/laravel/events.php
# Schéma GraphQL compilé hors du code (en lecture seule) : sinon Lighthouse échoue à l'écrire et le recompile à chaque
# requête GraphQL. Lu par config:cache ci-dessous.
export LIGHTHOUSE_SCHEMA_CACHE_PATH=/tmp/laravel/lighthouse-schema.php
mkdir -p /tmp/laravel

# .env (secret vff_app_env) ; .env.production (secret vff_migrate_env) quand APP_ENV=production est posé, ce que
# seul le conteneur des migrations fait (Laravel lit alors .env.<APP_ENV>).
fichier_env=/app/.env
[ -n "${APP_ENV:-}" ] && fichier_env="/app/.env.${APP_ENV}"
if [ ! -r "$fichier_env" ]; then
    echo "vff-entree : $fichier_env illisible (secret Podman absent ?)" >&2
    exit 1
fi

php /app/artisan config:cache --no-interaction >/dev/null
php /app/artisan route:cache --no-interaction >/dev/null
php /app/artisan event:cache --no-interaction >/dev/null
php /app/artisan lighthouse:cache --no-interaction >/dev/null || echo "vff-entree : cache du schéma GraphQL non construit" >&2

exec "$@"
