<?php

namespace Tests\Feature\NetworkGraph;

use App\Services\NetworkGraph\EraGraphBuilder;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Tracé d'une arête de gare à gare (EraGraphBuilder::STATION_EDGE_GEOM_SQL) : ses morceaux fusionnés, sans les morceaux
 * sans longueur. Entre deux gares confondues (Paris-Nord et Paris-Nord-Surface), un morceau de 1 m dont les deux bouts
 * sont recollés sur les gares tombe en un point doublé : seul, il faisait rendre une collection vide à la fusion, que la
 * colonne MultiLineString refuse, et toute l'ère 2030 échouait (copie de vff, 10/12/2026).
 */
class EraGraphBuilderStationEdgeGeometryTest extends TestCase
{
    /** @param  list<string|null>  $pieces  morceaux en WKT (WGS84), dans l'ordre de l'arête */
    private function geometry(array $pieces): ?string
    {
        $values = implode(', ', array_map(
            fn ($wkt, $i) => '('.($i + 1).', '.($wkt === null ? 'NULL::geometry' : "ST_GeomFromText('{$wkt}', 4326)").')',
            $pieces, array_keys($pieces)));

        return DB::selectOne('SELECT ST_AsText('.EraGraphBuilder::STATION_EDGE_GEOM_SQL.") AS g
            FROM (VALUES {$values}) AS p(ord, geom) CROSS JOIN LATERAL (SELECT p.ord) AS u")->g;
    }

    public function test_an_edge_made_only_of_pieces_without_length_has_no_geometry(): void
    {
        $this->assertNull($this->geometry(['LINESTRING(2.3553 48.8809, 2.3553 48.8809)']));
        $this->assertNull($this->geometry([null, 'LINESTRING(2.3553 48.8809, 2.3553 48.8809)']));
        $this->assertNull($this->geometry([null]));
    }

    public function test_pieces_without_length_are_left_out_of_a_drawn_edge(): void
    {
        $this->assertSame('MULTILINESTRING((2.35 48.88,2.36 48.88,2.37 48.89))', $this->geometry([
            'LINESTRING(2.35 48.88, 2.36 48.88)', 'LINESTRING(2.36 48.88, 2.36 48.88)', 'LINESTRING(2.36 48.88, 2.37 48.89)',
        ]));
    }
}
