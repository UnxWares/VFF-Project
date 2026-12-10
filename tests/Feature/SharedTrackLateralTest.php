<?php

namespace Tests\Feature;

use App\Models\Era;
use App\Models\Line;
use App\Models\Station;
use App\Services\DataInvariants;
use App\Support\JunctionCurve;
use App\Support\TrackPriority;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Règle 3 bis de vff:build-shared-track : bout dessiné arrêté par une COUPE D'ÈRE (le tracé de référence continue devant
 * lui, la suite n'est pas encore ouverte à cette ère) à côté de la voie traversante d'une autre ligne, dans une gare
 * desservie par les deux : raccordé au dessin de cette ligne par une courbe tangente posée devant lui (0 m), ce que la
 * règle 11 de vff:build-line-references ne peut pas faire (elle ne voit que les bouts du tracé de référence). Cas réel :
 * 977000 en 1840 et 1850, arrêtée à 26,5 m de 420000 près de Viroflay-Rive-Gauche (ouverture 1902 de la suite).
 *
 * Géométries en Lambert-93 autour de (650 000, 6 860 000), coordonnées relatives en m. Ligne A (principale, en service)
 * le long de y = 0 ; ligne B (en service) qui la longe à 20 m au nord et s'arrête en x = 1000, cap à l'est.
 */
class SharedTrackLateralTest extends TestCase
{
    use RefreshDatabase;

    private const X0 = 650000;

    private const Y0 = 6860000;

    private Era $era;

    private Line $a;

    private Line $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->era = Era::factory()->current()->create(['year' => 2030, 'label' => 'Aujourd\'hui']);
        $this->a = Line::factory()->create(['slug' => 'a', 'name' => 'Ligne A', 'code' => '900001', 'network' => 'principal', 'gauge_mm_default' => 1435]);
        $this->b = Line::factory()->create(['slug' => 'b', 'name' => 'Ligne B', 'code' => '900002', 'network' => 'principal', 'gauge_mm_default' => 1435]);
    }

    private function wkt(array $pts): string
    {
        return 'LINESTRING('.implode(',', array_map(fn ($p) => (self::X0 + $p[0]).' '.(self::Y0 + $p[1]), $pts)).')';
    }

    private function segment(Line $line, array $pts): void
    {
        DB::table('line_segments')->insert([
            'line_id' => $line->id, 'era_id' => $this->era->id, 'status' => 'in_service', 'traffic_type' => 'mixed',
            'is_heritage' => false, 'created_at' => now(), 'updated_at' => now(),
            'geom' => DB::raw("ST_Transform(ST_GeomFromText('".$this->wkt($pts)."', 2154), 4326)"),
        ]);
    }

    private function reference(Line $line, array $pts): void
    {
        DB::table('line_reference_parts')->insert([
            'line_id' => $line->id, 'source' => 'bdtopo', 'source_trace_ids' => '[]', 'length_m' => 0, 'created_at' => now(), 'updated_at' => now(),
            'geom' => DB::raw("ST_Multi(ST_Transform(ST_GeomFromText('".$this->wkt($pts)."', 2154), 4326))"),
        ]);
    }

    private function trace(string $wkt, array $props): void
    {
        DB::table('source_traces')->insert([
            'source' => 'bdtopo', 'source_ref' => 'bdtopo-'.uniqid('', true), 'layer' => 'Voie ferrée principale', 'line_id' => null,
            'properties' => json_encode($props), 'seen_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            'geom' => DB::raw("ST_Multi(ST_Transform(ST_GeomFromText('".$wkt."', 2154), 4326))"),
        ]);
    }

    private function station(string $name, array $xy, Line ...$lines): void
    {
        $id = Station::factory()->create(['name' => $name, 'description' => null])->id;
        DB::update('UPDATE stations SET geom = ST_Transform(ST_SetSRID(ST_MakePoint(?, ?), 2154), 4326) WHERE id = ?', [self::X0 + $xy[0], self::Y0 + $xy[1], $id]);
        foreach ($lines as $l) {
            DB::table('station_lines')->insert(['station_id' => $id, 'line_id' => $l->id, 'method' => 'test', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /**
     * A en service d'ouest en est ; B en service venue du nord-ouest, qui longe A à 20 m sur ses 600 derniers m et
     * s'arrête en x = 1000. $cut : le tracé de référence de B continue devant ce bout (coupe d'ère : suite pas encore
     * ouverte) ; sinon il s'arrête là (bout de la référence, terminus : affaire de la règle 11).
     */
    private function network(bool $cut = true): void
    {
        $this->segment($this->a, [[-2000, 0], [4000, 0]]);
        $this->reference($this->a, [[-2000, 0], [4000, 0]]);
        $this->segment($this->b, [[-300, 300], [400, 20], [1000, 20]]);
        $this->reference($this->b, $cut ? [[-300, 300], [400, 20], [1000, 20], [1800, 20], [2400, 400]] : [[-300, 300], [400, 20], [1000, 20]]);
    }

    private function build(): void
    {
        $this->artisan('vff:build-shared-track', ['--era' => 2030])->assertSuccessful();
    }

    /** Dessin de B (parties non masquées) fusionné, du bout libre le plus à l'est vers l'amont. */
    private function drawnFromEast(Line $line): array
    {
        $wkt = DB::selectOne(<<<'SQL'
            WITH m AS (
                SELECT (ST_Dump(ST_LineMerge(ST_Collect(ST_Transform(part.g, 2154))))).geom AS g FROM line_segments ls
            SQL.' '.TrackPriority::partsJoinSql('ls').<<<'SQL'
                WHERE ls.line_id = ? AND NOT part.covered AND NOT ST_IsEmpty(part.g)
            )
            SELECT ST_AsText(CASE WHEN ST_X(ST_StartPoint(m.g)) >= ST_X(ST_EndPoint(m.g)) THEN m.g ELSE ST_Reverse(m.g) END) AS w
            FROM m ORDER BY ST_Length(m.g) DESC LIMIT 1
            SQL, [$line->id])->w;
        preg_match('/^LINESTRING\((.*)\)$/', $wkt, $m);

        return array_map(function ($t) {
            [$px, $py] = array_map('floatval', explode(' ', trim($t)));

            return [$px - self::X0, $py - self::Y0];
        }, explode(',', $m[1]));
    }

    private function distanceToA(array $p): float
    {
        return (float) DB::selectOne('SELECT MIN(ST_Distance(ST_Transform(part.g, 2154), ST_SetSRID(ST_MakePoint(?, ?), 2154))) AS d FROM line_segments ls '
            .TrackPriority::partsJoinSql('ls').' WHERE ls.line_id = ? AND NOT part.covered', [self::X0 + $p[0], self::Y0 + $p[1], $this->a->id])->d;
    }

    /** @return array<string, int> nombre de cas par invariant de jonction */
    private function junctionInvariants(): array
    {
        return collect((new DataInvariants(['lines.junction_gap', 'lines.junction_gap_lateral']))->run())->pluck('count', 'key')->all();
    }

    public function test_branch_cut_by_the_era_beside_a_through_line_in_a_shared_station_now_ends_on_it(): void
    {
        $this->network();
        $this->station('Gare Commune', [1000, 10], $this->a, $this->b);
        $this->assertSame(['lines.junction_gap' => 0, 'lines.junction_gap_lateral' => 1], $this->junctionInvariants());

        $this->build();

        $pts = $this->drawnFromEast($this->b);
        // Bout posé sur le dessin de A (0 m), DEVANT l'ancien bout (dans le sens de B), sans coude ni arrivée en équerre.
        $this->assertLessThan(0.01, $this->distanceToA($pts[0]));
        $this->assertGreaterThan(1000, $pts[0][0]);
        $this->assertLessThan(1300, $pts[0][0]);
        $c = JunctionCurve::cumul($pts);
        for ($s = 10.0; $s <= 300.0; $s += 2.0) {
            $this->assertLessThan(10.0, JunctionCurve::turn(JunctionCurve::at($pts, $c, $s + 10), JunctionCurve::at($pts, $c, $s), JunctionCurve::at($pts, $c, $s - 10)), "coude à {$s} m du bout");
        }
        $this->assertLessThanOrEqual(15.5, JunctionCurve::lineAngle([$pts[1][0] - $pts[0][0], $pts[1][1] - $pts[0][1]], [1.0, 0.0]));
        // La branche garde tout son dessin (départ de la courbe au bout même) : elle passe encore par (1000, 20).
        $this->assertLessThan(0.05, (float) DB::selectOne('SELECT ST_Distance(ST_GeomFromText(?, 2154), ST_SetSRID(ST_MakePoint(?, ?), 2154)) AS d',
            [$this->wkt($pts), self::X0 + 1000, self::Y0 + 20])->d);
        $this->assertSame(['lines.junction_gap' => 0, 'lines.junction_gap_lateral' => 0], $this->junctionInvariants());
    }

    public function test_end_of_the_reference_trace_is_left_to_rule_11(): void
    {
        $this->network(cut: false);
        $this->station('Gare Commune', [1000, 10], $this->a, $this->b);

        $this->build();

        $this->assertEqualsWithDelta(1000, $this->drawnFromEast($this->b)[0][0], 0.01);
        $this->assertEqualsWithDelta(20, $this->drawnFromEast($this->b)[0][1], 0.01);
    }

    public function test_no_shared_station_no_junction(): void
    {
        $this->network();
        $this->station('Gare de B', [1000, 25], $this->b);
        $this->station('Gare de A', [1000, -5], $this->a);

        $this->build();

        $this->assertEqualsWithDelta(1000, $this->drawnFromEast($this->b)[0][0], 0.01);
    }

    public function test_tunnel_beside_a_surface_line_is_not_joined_nor_counted(): void
    {
        $this->network();
        $this->station('Gare Commune', [1000, 10], $this->a, $this->b);
        // B en souterrain (gare sous la gare de surface de A, comme le RER à Châtelet ou Paris-Gare-de-Lyon), A au sol.
        $this->trace($this->wkt([[400, 20], [1800, 20]]), ['position_par_rapport_au_sol' => '-1']);
        $this->trace($this->wkt([[-2000, 0], [4000, 0]]), ['position_par_rapport_au_sol' => '0']);

        $this->build();

        $this->assertEqualsWithDelta(1000, $this->drawnFromEast($this->b)[0][0], 0.01);
        $this->assertSame(['lines.junction_gap' => 0, 'lines.junction_gap_lateral' => 0], $this->junctionInvariants());
    }

    public function test_secondary_line_of_unknown_gauge_beside_a_main_line_is_not_joined_nor_counted(): void
    {
        $this->b->update(['network' => 'secondaire', 'gauge_mm_default' => null]);
        $this->network();
        $this->station('Gare Commune', [1000, 10], $this->a, $this->b);

        $this->build();

        $this->assertEqualsWithDelta(1000, $this->drawnFromEast($this->b)[0][0], 0.01);
        $this->assertSame(['lines.junction_gap' => 0, 'lines.junction_gap_lateral' => 0], $this->junctionInvariants());
    }
}
