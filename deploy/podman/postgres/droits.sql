-- VFF, rôles et droits de PostgreSQL (conteneur vff-postgres), idempotent : lancé par deploy/podman/bin/deployer.sh
-- à chaque déploiement, en superutilisateur par le socket du conteneur. Les mots de passe arrivent par l'entrée
-- standard (variables psql pw_owner et pw_app), jamais en argument de commande.
--
-- Découpage (docs/MISE-EN-PRODUCTION-PODMAN.md, « Droits de PostgreSQL ») :
--   vff_owner : propriétaire de la base, du schéma public et de toutes les tables ; ne sert qu'aux migrations
--               (conteneur ponctuel vff-migrations) et aux commandes d'administration (REFRESH MATERIALIZED VIEW
--               line_signalling_map après un import de la signalisation).
--   vff_app   : site, file, planificateur, Reverb. SELECT, INSERT, UPDATE, DELETE sur les tables, usage des
--               séquences, tables TEMPORAIRES (le moteur vff:refresh-current-era et LinePhases en créent, avec leurs
--               index, TRUNCATE et ANALYZE : sur une table temporaire, son créateur en est propriétaire). Ni DDL ni
--               TRUNCATE sur les tables permanentes, ni CREATE sur le schéma. pg_read_all_stats : RefreshCurrentEra
--               lit pg_stat_activity pour voir une reconstruction en cours lancée sous un autre rôle.
--   postgres  : superutilisateur, seulement par le socket du conteneur (pg_hba : peer), pour ce script, les
--               extensions et la sauvegarde (pg_dump).
\set ON_ERROR_STOP on

SELECT format('CREATE ROLE vff_owner LOGIN PASSWORD %L', :'pw_owner')
 WHERE NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'vff_owner') \gexec
SELECT format('CREATE ROLE vff_app LOGIN PASSWORD %L', :'pw_app')
 WHERE NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'vff_app') \gexec
SELECT format('ALTER ROLE vff_owner LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS CONNECTION LIMIT 5 PASSWORD %L', :'pw_owner') \gexec
SELECT format('ALTER ROLE vff_app LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS CONNECTION LIMIT 80 PASSWORD %L', :'pw_app') \gexec

SELECT 'CREATE DATABASE vff OWNER vff_owner ENCODING ''UTF8'' TEMPLATE template0'
 WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = 'vff') \gexec
ALTER DATABASE vff OWNER TO vff_owner;
REVOKE ALL ON DATABASE vff FROM PUBLIC;
GRANT CONNECT, TEMPORARY ON DATABASE vff TO vff_app;
REVOKE ALL ON DATABASE postgres FROM PUBLIC;
REVOKE ALL ON DATABASE template1 FROM PUBLIC;

\connect vff

-- Extensions (créées par le superutilisateur : PostGIS n'est pas une extension « de confiance »). Celles du dump
-- du poste (postgis_topology, fuzzystrmatch, postgis_tiger_geocoder) sont créées d'avance : pg_restore les
-- retrouve (CREATE EXTENSION IF NOT EXISTS).
CREATE EXTENSION IF NOT EXISTS postgis;
CREATE EXTENSION IF NOT EXISTS pg_trgm;
CREATE EXTENSION IF NOT EXISTS unaccent;
-- Celles-ci seulement si l'image les fournit (l'image Alpine de PostGIS n'a pas le géocodeur TIGER).
SELECT format('CREATE EXTENSION IF NOT EXISTS %I CASCADE', name) FROM pg_available_extensions
 WHERE name IN ('fuzzystrmatch', 'postgis_topology', 'postgis_tiger_geocoder') ORDER BY name \gexec

ALTER SCHEMA public OWNER TO vff_owner;
REVOKE ALL ON SCHEMA public FROM PUBLIC;
GRANT USAGE ON SCHEMA public TO vff_app;
REVOKE CREATE ON SCHEMA public FROM vff_app;

GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO vff_app;
REVOKE TRUNCATE, REFERENCES, TRIGGER, MAINTAIN ON ALL TABLES IN SCHEMA public FROM vff_app;
GRANT USAGE, SELECT, UPDATE ON ALL SEQUENCES IN SCHEMA public TO vff_app;
GRANT EXECUTE ON ALL FUNCTIONS IN SCHEMA public TO vff_app;
SELECT format('GRANT USAGE ON SCHEMA %I TO vff_app', nspname) FROM pg_namespace WHERE nspname IN ('topology', 'tiger') \gexec
SELECT format('GRANT SELECT ON ALL TABLES IN SCHEMA %I TO vff_app', nspname) FROM pg_namespace WHERE nspname IN ('topology', 'tiger') \gexec

-- Tables créées plus tard par les migrations (sous vff_owner) : mêmes droits d'office.
ALTER DEFAULT PRIVILEGES FOR ROLE vff_owner IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO vff_app;
ALTER DEFAULT PRIVILEGES FOR ROLE vff_owner IN SCHEMA public GRANT USAGE, SELECT, UPDATE ON SEQUENCES TO vff_app;
ALTER DEFAULT PRIVILEGES FOR ROLE vff_owner IN SCHEMA public GRANT EXECUTE ON FUNCTIONS TO vff_app;

GRANT pg_read_all_stats TO vff_app;
