<?php

namespace App\Services;

use App\Enums\EraChange;
use App\Support\MapTiles;

/**
 * Toutes les ères empilées : chaque tronçon qui a été en service à au moins une décennie, avec
 * la première et la dernière décennie où la carte le montre en service. La carte colore le
 * tracé selon la dernière (érosion du réseau).
 *
 * Les tronçons sont regroupés par ligne et géométrie identique (empreinte md5 du WKB) : un même
 * tronçon recopié de décennie en décennie n'est envoyé qu'une fois.
 */
class NetworkErosion
{
    /**
     * Tuile (z, x, y) de toutes les ères empilées. Mise en cache par la route (MapDataCache::tile, sous la version
     * de toutes les ères, MapDataCache::stackVersion) : jusqu'au 10/12/2026, gardée dix minutes seulement et
     * jusqu'au zoom 7, faute de version des données.
     */
    public function tile(int $z, int $x, int $y): string
    {
        $open = EraChange::openStatusesSql();
        $geom = MapTiles::lineGeomSql('s.geom', $z);
        $extent = MapTiles::extent($z);

        return MapTiles::query(<<<SQL
            WITH bounds AS (
                SELECT ST_TileEnvelope(:z, :x, :y) AS env_3857,
                       ST_Transform(ST_TileEnvelope(:z, :x, :y), 4326) AS env_4326
            ),
            spans AS (
                SELECT ls.line_id,
                       (array_agg(ls.geom))[1] AS geom,
                       MIN(e.year) AS first_year,
                       MAX(e.year) AS last_year
                FROM line_segments ls
                JOIN eras e ON e.id = ls.era_id
                CROSS JOIN bounds
                WHERE ls.geom && bounds.env_4326 AND ls.status IN ({$open})
                GROUP BY ls.line_id, md5(ST_AsBinary(ls.geom))
            ),
            mvt_layer AS MATERIALIZED (
                SELECT s.first_year,
                       s.last_year,
                       l.slug AS line_slug,
                       l.name AS line_name,
                       l.code AS line_code,
                       {$geom} AS geom
                FROM spans s
                JOIN lines l ON l.id = s.line_id
                CROSS JOIN bounds
            )
            SELECT ST_AsMVT(mvt_layer.*, 'vff-stack', {$extent}) AS tile FROM mvt_layer WHERE geom IS NOT NULL
        SQL, ['z' => $z, 'x' => $x, 'y' => $y]);
    }
}
