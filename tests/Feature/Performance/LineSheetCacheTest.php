<?php

namespace Tests\Feature\Performance;

use App\Services\LineChronicle;
use App\Services\LinePhases;
use App\Services\LineStations;
use App\Services\LineStats;
use App\Support\LineDataSignature;
use Illuminate\Cache\ArrayStore;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\BuildsRailNetwork;
use Tests\TestCase;

/**
 * Calculs géographiques de la fiche de ligne gardés en cache (LinePhases::forLine, extrémités de
 * LineStations::terminals, longueurs de LineStats::forEra) : même résultat que sans cache, et recalcul dès
 * que les données lues changent (LineDataSignature), même par une écriture SQL brute sans `updated_at` et
 * dans la même transaction (les tests tournent dans une seule transaction, comme RefreshDatabase).
 */
class LineSheetCacheTest extends TestCase
{
    use BuildsRailNetwork;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRailNetwork();
        DB::table('station_lines')->insert([
            ['station_id' => $this->origin->id, 'line_id' => $this->line->id, 'method' => 'sncf_pk', 'pk_m' => 0, 'created_at' => now(), 'updated_at' => now()],
            ['station_id' => $this->destination->id, 'line_id' => $this->line->id, 'method' => 'sncf_pk', 'pk_m' => 17_000, 'created_at' => now(), 'updated_at' => now()],
        ]);
        Cache::flush();
    }

    /**
     * Résultat d'un appel et requêtes SQL qu'il a lancées.
     *
     * @return array{0: mixed, 1: list<string>}
     */
    private function measure(callable $call): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = $call();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return [$result, $queries];
    }

    /** @param list<string> $queries */
    private function hits(array $queries, string $needle): int
    {
        return count(array_filter($queries, fn (string $sql): bool => str_contains($sql, $needle)));
    }

    public function test_signature_changes_on_raw_writes_inside_one_transaction(): void
    {
        $id = $this->line->id;
        $before = LineDataSignature::segments($id);
        $this->assertSame($before, LineDataSignature::segments($id), 'stable sans écriture');

        DB::update('UPDATE line_segments SET status = status WHERE line_id = ?', [$id]);
        $afterUpdate = LineDataSignature::segments($id);
        $this->assertNotSame($before, $afterUpdate, 'mise à jour sans updated_at');

        $all = LineDataSignature::segmentsEventsAndEras($id);
        DB::update('UPDATE line_events SET description = description WHERE line_id = ?', [$id]);
        $this->assertNotSame($all, $all2 = LineDataSignature::segmentsEventsAndEras($id), 'événement réécrit');
        DB::update('UPDATE eras SET label = label WHERE id = ?', [$this->pastEra->id]);
        $this->assertNotSame($all2, $all3 = LineDataSignature::segmentsEventsAndEras($id), 'ère réécrite');
        DB::update('UPDATE lines SET name = name WHERE id = ?', [$id]);
        $this->assertNotSame($all3, LineDataSignature::segmentsEventsAndEras($id), 'ligne réécrite');

        DB::delete('DELETE FROM line_segments WHERE line_id = ? AND era_id = ?', [$id, $this->pastEra->id]);
        $this->assertNotSame($afterUpdate, LineDataSignature::segments($id), 'tronçon supprimé');
    }

    public function test_signature_follows_the_sncf_line_categories(): void
    {
        $id = $this->line->id;
        DB::update('UPDATE lines SET code = ? WHERE id = ?', ['999001', $id]);
        $before = LineDataSignature::segmentsEventsAndEras($id);

        // Catégorie d'une autre ligne : rien ne change.
        DB::table('sncf_line_catlig')->insert(['code_ligne' => '999002', 'catlig' => 'Ligne à grande vitesse']);
        $this->assertSame($before, LineDataSignature::segmentsEventsAndEras($id));

        // Catégorie SNCF de la ligne (lue par Lgv::sql dans les phases) : ajoutée, puis modifiée.
        DB::table('sncf_line_catlig')->insert(['code_ligne' => '999001', 'catlig' => 'Ligne à grande vitesse']);
        $this->assertNotSame($before, $added = LineDataSignature::segmentsEventsAndEras($id), 'catégorie ajoutée');
        DB::update("UPDATE sncf_line_catlig SET catlig = 'Ligne conventionnelle normale' WHERE code_ligne = '999001'");
        $this->assertNotSame($added, LineDataSignature::segmentsEventsAndEras($id), 'catégorie modifiée');
    }

    public function test_phases_are_read_once_and_recomputed_when_segments_change(): void
    {
        [$first, $q1] = $this->measure(fn () => LinePhases::forLine($this->line->fresh(), '2026-11-21'));
        [$second, $q2] = $this->measure(fn () => LinePhases::forLine($this->line->fresh(), '2026-11-21'));

        $this->assertNotEmpty($first['portions']);
        $this->assertSame($first, $second, 'même résultat lu dans le cache');
        $this->assertSame(1, $this->hits($q1, 'CREATE TEMP TABLE tmp_line_portions'));
        $this->assertSame(0, $this->hits($q2, 'CREATE TEMP TABLE tmp_line_portions'), 'second appel : rien de recalculé');

        // Le calcul dépend du jour : son résultat est gardé pour ce jour-là.
        Cache::flush();
        $this->assertSame(LinePhases::forLine($this->line->fresh(), '1990-01-01'), LinePhases::forLine($this->line->fresh(), '1990-01-01'));

        DB::update("UPDATE line_segments SET status = 'abandoned' WHERE line_id = ? AND era_id = ?", [$this->line->id, $this->currentEra->id]);
        [$third, $q3] = $this->measure(fn () => LinePhases::forLine($this->line->fresh(), '2026-11-21'));
        $this->assertSame(1, $this->hits($q3, 'CREATE TEMP TABLE tmp_line_portions'), 'tronçon modifié : recalcul');
        Cache::flush();
        $this->assertSame(LinePhases::forLine($this->line->fresh(), '2026-11-21'), $third, 'identique au calcul sans cache');
    }

    public function test_terminal_ends_are_cached_until_the_segments_change(): void
    {
        $stations = app(LineStations::class);
        [$first, $q1] = $this->measure(fn () => $stations->forLine($this->line->id));
        [$second, $q2] = $this->measure(fn () => $stations->forLine($this->line->id));

        $this->assertSame($first, $second);
        $this->assertSame(1, $this->hits($q1, 'ST_DistanceSphere(a.p, b.p)'));
        $this->assertSame(0, $this->hits($q2, 'ST_DistanceSphere(a.p, b.p)'));

        DB::update('UPDATE line_segments SET geom = ST_Reverse(geom) WHERE line_id = ?', [$this->line->id]);
        [, $q3] = $this->measure(fn () => $stations->forLine($this->line->id));
        $this->assertSame(1, $this->hits($q3, 'ST_DistanceSphere(a.p, b.p)'), 'tracé modifié : recalcul');
    }

    public function test_era_lengths_are_cached_and_follow_the_segments(): void
    {
        $stats = app(LineStats::class);
        $ids = $this->line->segments()->where('era_id', $this->currentEra->id)->pluck('id')->all();
        [$first, $q1] = $this->measure(fn () => $stats->forEra($this->line->fresh(), $ids, $this->currentEra->id, 1));
        [$second, $q2] = $this->measure(fn () => $stats->forEra($this->line->fresh(), $ids, $this->currentEra->id, 1));

        $this->assertSame($first, $second);
        $this->assertSame(1, $this->hits($q1, 'AS total_len_m'));
        $this->assertSame(0, $this->hits($q2, 'AS total_len_m'));
        $this->assertGreaterThan(0, $first['length_track_km']);

        DB::update("UPDATE line_segments SET status = 'abandoned' WHERE line_id = ?", [$this->line->id]);
        [$third] = $this->measure(fn () => $stats->forEra($this->line->fresh(), $ids, $this->currentEra->id, 1));
        $this->assertSame(0.0, $third['active_length_km'], 'statut changé en SQL brut : relu');
    }

    /**
     * Requêtes SQL d'une visite de page.
     *
     * @return list<string>
     */
    private function pageQueries(string $url): array
    {
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $this->get($url)->assertOk();
        DB::flushQueryLog();

        return $queries;
    }

    public function test_the_page_reads_the_segment_signature_once(): void
    {
        $url = '/lines/'.$this->line->slug;
        $segmentSignatures = fn (array $queries): int => count(array_filter($queries,
            fn (string $sql): bool => str_contains($sql, 'ctid::text') && str_contains($sql, 'FROM line_segments WHERE line_id = ?')));

        // Longueurs, extrémités, phases, longueurs par ère et départements lisaient chacun la signature des tronçons
        // (trois à quatre lectures de 20 ms sur Paris - Marseille) : une seule par page, première visite comme suivante.
        $first = $this->pageQueries($url);
        $next = $this->pageQueries($url);
        $this->assertSame([1, 1], [$segmentSignatures($first), $segmentSignatures($next)]);
        $this->assertSame(0, $this->hits($next, 'COUNT(*) AS n, MAX(updated_at) AS t'), 'départements : même signature');
    }

    public function test_a_raw_write_between_two_visits_is_seen_by_the_second_one(): void
    {
        $url = '/lines/'.$this->line->slug;
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('line.current_state', 'open'));

        // Mémoire des signatures effacée à la fin de la première réponse : la seconde relit la base.
        DB::update("UPDATE line_segments SET status = 'abandoned' WHERE line_id = ? AND era_id = ?", [$this->line->id, $this->currentEra->id]);

        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('line.current_state', 'closed'));
    }

    public function test_era_lengths_of_the_sheet_are_cached_until_the_segments_change(): void
    {
        $url = '/lines/'.$this->line->slug;
        $this->assertSame(1, $this->hits($this->pageQueries($url), 'AS heritage_all_km'));
        $this->assertSame(0, $this->hits($this->pageQueries($url), 'AS heritage_all_km'), 'seconde visite : lues dans le cache');

        DB::update('UPDATE line_segments SET length_meters = 30000 WHERE line_id = ? AND era_id = ?', [$this->line->id, $this->pastEra->id]);
        $this->assertSame(1, $this->hits($this->pageQueries($url), 'AS heritage_all_km'), 'tronçon modifié : relues');
    }

    public function test_chronicle_positions_are_cached_until_events_or_stations_change(): void
    {
        $id = $this->line->id;
        $event = (int) DB::table('line_events')->where('line_id', $id)->value('id');
        // Portion sans PK, résolue sur le tracé près de Versailles : PK de la gare la plus proche.
        DB::update("UPDATE line_events SET section_geom = ST_Multi(ST_GeomFromText('LINESTRING(2.14 48.81, 2.135 48.809)', 4326)) WHERE id = ?", [$event]);

        [$first, $q1] = $this->measure(fn () => LineChronicle::pkHints($id));
        [$second, $q2] = $this->measure(fn () => LineChronicle::pkHints($id));
        $this->assertSame([$event => 17_000], $first);
        $this->assertSame($first, $second);
        $this->assertSame(1, $this->hits($q1, 'ST_PointOnSurface'));
        $this->assertSame(0, $this->hits($q2, 'ST_PointOnSurface'), 'second appel : lu dans le cache');

        // Gare rattachée à un autre PK : recalcul.
        DB::update('UPDATE station_lines SET pk_m = 16500 WHERE station_id = ? AND line_id = ?', [$this->destination->id, $id]);
        $this->assertSame([$event => 16_500], LineChronicle::pkHints($id));

        // Gare déplacée près de l'autre bout : la plus proche change.
        DB::update('UPDATE stations SET geom = ST_SetSRID(ST_MakePoint(2.33, 48.88), 4326) WHERE id = ?', [$this->destination->id]);
        $this->assertSame([$event => 0], LineChronicle::pkHints($id));

        // PK donné par la source de l'événement : il l'emporte.
        DB::update('UPDATE line_events SET section_pk_start_m = 4200 WHERE id = ?', [$event]);
        $this->assertSame([$event => 4200], LineChronicle::pkHints($id));
    }

    public function test_the_stations_of_a_line_are_cached_until_what_they_read_changes(): void
    {
        $stations = app(LineStations::class);
        $read = fn (): array => $this->measure(fn () => $stations->forLine($this->line->id, $this->line->name));
        $computed = fn (array $queries): int => $this->hits($queries, "provenance->>'closed_after' AS closed_after");
        $origin = fn (array $result): array => (array) collect((array) $result['stations'])->firstWhere('slug', $this->origin->slug);

        [$first, $q1] = $read();
        [$second, $q2] = $read();
        $this->assertSame($first, $second, 'même résultat lu dans le cache');
        $this->assertSame([1, 0], [$computed($q1), $computed($q2)]);

        DB::update("UPDATE stations SET name = 'Paris-Saint-Lazare (grandes lignes)' WHERE id = ?", [$this->origin->id]);
        [$renamed, $q3] = $read();
        $this->assertSame([1, 'Paris-Saint-Lazare (grandes lignes)'], [$computed($q3), $origin($renamed)['name']], 'gare renommée');

        DB::update('UPDATE station_lines SET pk_m = 500 WHERE station_id = ? AND line_id = ?', [$this->origin->id, $this->line->id]);
        [$moved] = $read();
        $this->assertSame(500, $origin($moved)['pk_m'], 'rattachement modifié');

        DB::table('station_eras')->insert(['station_id' => $this->origin->id, 'era_id' => $this->pastEra->id, 'status' => 'declassified',
            'created_at' => now(), 'updated_at' => now()]);
        [$declassified, $q4] = $read();
        $this->assertSame([1, 'declassified'], [$computed($q4), $origin($declassified)['eras'][1960]['status']], 'état à une ère');

        DB::delete('DELETE FROM line_stops WHERE line_id = ? AND station_id = ?', [$this->line->id, $this->origin->id]);
        [$unstopped, $q5] = $read();
        $this->assertSame([1, false], [$computed($q5), $origin($unstopped)['eras'][2030]['stop']], 'arrêt retiré');

        // Fin de desserte comparée au jour : un autre jour, un autre calcul.
        $this->travel(1)->days();
        [, $q6] = $read();
        $this->assertSame(1, $computed($q6), 'jour suivant');
    }

    public function test_the_phases_of_the_day_are_kept_without_reading_the_inputs_again(): void
    {
        $first = LinePhases::forLine($this->line->fresh(), '2026-11-21');
        $store = Cache::getStore();
        $this->assertInstanceOf(ArrayStore::class, $store);
        $keys = array_keys($store->all(false));
        $ofTheDay = array_values(array_filter($keys, fn (string $key): bool => str_starts_with($key, 'line-phases:') && str_ends_with($key, ':2026-11-21')));
        $inputs = array_values(array_filter($keys, fn (string $key): bool => str_starts_with($key, 'line-phases:') && ! str_contains($key, ':day:')));
        $this->assertSame([1, 1], [count($ofTheDay), count($inputs)], 'lectures et résultat du jour gardés');

        // Lectures retirées du cache : le même jour, le résultat gardé suffit (ni relecture des 630 Ko de lectures de
        // Paris - Marseille, ni calcul).
        Cache::forget($inputs[0]);
        [$again, $sameDay] = $this->measure(fn () => LinePhases::forLine($this->line->fresh(), '2026-11-21'));
        $this->assertSame($first, $again);
        $this->assertSame(0, $this->hits($sameDay, 'CREATE TEMP TABLE tmp_line_portions'));

        // Autre jour : calcul refait, sur des lectures relues.
        [, $otherDay] = $this->measure(fn () => LinePhases::forLine($this->line->fresh(), '2026-11-22'));
        $this->assertSame(1, $this->hits($otherDay, 'CREATE TEMP TABLE tmp_line_portions'));
    }
}
