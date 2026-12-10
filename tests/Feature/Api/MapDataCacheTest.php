<?php

namespace Tests\Feature\Api;

use App\Enums\TileFields;
use App\Models\Era;
use App\Models\LineSegment;
use App\Services\EraComparison;
use App\Services\GeoExporter;
use App\Services\MapDataCache;
use Clickbar\Magellan\Data\Geometries\LineString;
use Clickbar\Magellan\Data\Geometries\Point;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsRailNetwork;
use Tests\TestCase;

/**
 * Performances de la carte /maps (rapport matin/carte-performance.md) : tuiles et gares d'une ère gardées
 * en cache jusqu'au prochain recalcul, requêtes conditionnelles (ETag, 304), réponses compressées, requête
 * de tuile sans compilation JIT et sous un temps borné.
 */
class MapDataCacheTest extends TestCase
{
    use BuildsRailNetwork;
    use RefreshDatabase;

    /** Tuile du zoom 8 qui contient le réseau témoin (Paris Saint-Lazare → Versailles). */
    private const TILE = '/api/v1/eras/2030/tiles/8/129/88.mvt';

    private const STATIONS = '/api/v1/eras/2030/stations.geojson';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRailNetwork();
    }

    /** Nombre de requêtes SQL qui calculent une tuile (ST_AsMVT) pendant `$run`. */
    private function tileQueries(callable $run): int
    {
        $count = 0;
        DB::listen(function (QueryExecuted $query) use (&$count): void {
            if (str_contains($query->sql, 'ST_AsMVT(')) {
                $count++;
            }
        });
        $run();

        return $count;
    }

    public function test_a_low_zoom_tile_is_computed_once_then_served_from_the_cache(): void
    {
        $first = '';
        $this->assertSame(1, $this->tileQueries(function () use (&$first): void {
            $first = (string) $this->get(self::TILE)->assertOk()->getContent();
        }));
        $this->assertStringContainsString('vff-lines', $first);

        $second = '';
        $this->assertSame(0, $this->tileQueries(function () use (&$second): void {
            $second = (string) $this->get(self::TILE)->assertOk()->getContent();
        }));
        $this->assertSame($first, $second);
    }

    public function test_a_fine_tile_is_not_kept_in_the_cache(): void
    {
        $z = MapDataCache::CACHED_MAX_ZOOM + 1;
        $this->assertSame(2, $this->tileQueries(function () use ($z): void {
            $this->get("/api/v1/eras/2030/tiles/{$z}/0/0.mvt")->assertOk();
            $this->get("/api/v1/eras/2030/tiles/{$z}/0/0.mvt")->assertOk();
        }));
    }

    public function test_a_recalculation_changes_the_version_and_the_tile(): void
    {
        $before = $this->get(self::TILE)->assertOk();
        $etag = (string) $before->headers->get('ETag');

        // Un tracé change (recalcul) une fois passée la durée de la version : la tuile est recalculée. La première
        // requête après cette durée sert encore l'ancienne version et relit les versions après sa réponse
        // (Cache::flexible) : aucune requête n'attend leur calcul.
        $this->travel(MapDataCache::VERSION_TTL + 1)->seconds();
        LineSegment::where('era_id', $this->currentEra->id)->firstOrFail()->update(['status' => 'abandoned']);
        $this->assertSame($etag, $this->get(self::TILE)->assertOk()->headers->get('ETag'));

        $after = $this->get(self::TILE)->assertOk();
        $this->assertNotSame($etag, $after->headers->get('ETag'));
        $this->assertNotSame($before->getContent(), $after->getContent());
    }

    /** ETag de la tuile témoin de l'ère `$year`. */
    private function etagOf(int $year): string
    {
        return (string) $this->get("/api/v1/eras/{$year}/tiles/8/129/88.mvt?fields=map")->assertOk()->headers->get('ETag');
    }

    public function test_recalculating_the_current_era_keeps_the_cache_of_past_eras(): void
    {
        $past = $this->etagOf(1960);
        $current = $this->etagOf(2030);

        // Recalcul quotidien de l'ère courante : seuls ses tracés et ses recouvrements changent.
        $this->travel(MapDataCache::VERSION_TTL + 1)->seconds();
        LineSegment::where('era_id', $this->currentEra->id)->firstOrFail()->update(['status' => 'abandoned']);
        app(MapDataCache::class)->refreshEraVersions();

        $this->assertNotSame($current, $this->etagOf(2030));
        $this->assertSame(0, $this->tileQueries(function () use ($past): void {
            $this->assertSame($past, $this->etagOf(1960));
        }), 'ère passée : tuile lue dans le cache');
    }

    public function test_line_and_station_edits_that_tiles_do_not_read_keep_the_tile_versions(): void
    {
        $cache = app(MapDataCache::class);
        $tiles = [$cache->eraVersion(1960), $cache->eraVersion(2030)];
        $stations = $cache->stationsVersion(2030);

        $this->travel(MapDataCache::VERSION_TTL + 1)->seconds();
        $this->line->update(['description' => 'Texte de la fiche revu.']);
        $this->origin->update(['name' => 'Paris-Saint-Lazare (gare)']);
        $cache->refreshEraVersions();

        $this->assertSame($tiles, [$cache->eraVersion(1960), $cache->eraVersion(2030)]);
        $this->assertNotSame($stations, $cache->stationsVersion(2030), 'gare renommée : fichier des gares périmé');

        // Le nom d'une ligne est lu par les tuiles de toutes les ères.
        $this->line->update(['name' => 'Ligne de Paris-Saint-Lazare à Versailles-Rive-Droite (renommée)']);
        $cache->refreshEraVersions();
        $this->assertNotSame($tiles[0], $cache->eraVersion(1960));
        $this->assertNotSame($tiles[1], $cache->eraVersion(2030));
    }

    public function test_a_deleted_segment_changes_the_version_of_its_era_only(): void
    {
        $cache = app(MapDataCache::class);
        [$past, $current] = [$cache->eraVersion(1960), $cache->eraVersion(2030)];

        DB::table('line_segments')->where('id', LineSegment::where('era_id', $this->currentEra->id)->value('id'))->delete();
        $cache->refreshEraVersions();

        $this->assertSame($past, $cache->eraVersion(1960));
        $this->assertNotSame($current, $cache->eraVersion(2030));
    }

    public function test_a_cached_tile_is_served_without_any_database_query(): void
    {
        $this->get(self::TILE)->assertOk();

        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $this->get(self::TILE)->assertOk();
        $this->assertSame([], $queries);
    }

    public function test_a_new_era_is_found_before_the_versions_are_read_again(): void
    {
        app(MapDataCache::class)->eraVersions();
        Era::factory()->create(['year' => 1930, 'label' => 'Années 1930']);

        $this->get('/api/v1/eras/1930/tiles/8/129/88.mvt')->assertOk();
        $this->assertNotNull(app(MapDataCache::class)->eraVersion(1930));
    }

    public function test_every_line_column_read_by_the_tiles_enters_the_era_version(): void
    {
        $sql = [];
        DB::listen(function (QueryExecuted $query) use (&$sql): void {
            if (str_contains($query->sql, 'ST_AsMVT(')) {
                $sql[] = $query->sql;
            }
        });
        $exporter = app(GeoExporter::class);
        foreach (TileFields::cases() as $fields) {
            $exporter->linesAsMvt(2030, 8, 129, 88, $fields);
        }
        app(EraComparison::class)->tile($this->pastEra->id, $this->currentEra->id, 8, 129, 88);

        // Colonnes de `lines` (alias `l`) lues par les tuiles des tracés et de comparaison.
        preg_match_all('/\bl\.([a-z_]+)/', implode("\n", $sql), $matches);
        $read = array_values(array_unique($matches[1]));
        $this->assertNotEmpty($read);
        $this->assertSame([], array_values(array_diff($read, MapDataCache::LINE_COLUMNS)), 'colonnes lues mais absentes de la version');
    }

    public function test_a_conditional_request_gets_304_without_computing_the_tile(): void
    {
        $etag = (string) $this->get(self::TILE)->assertOk()->headers->get('ETag');
        $this->assertNotSame('', $etag);

        $this->assertSame(0, $this->tileQueries(function () use ($etag): void {
            $this->get(self::TILE, ['If-None-Match' => $etag])->assertStatus(304)->assertContent('');
        }));
    }

    public function test_the_tile_is_sent_compressed_when_the_client_accepts_it(): void
    {
        $plain = $this->get(self::TILE)->assertOk();
        $this->assertNull($plain->headers->get('Content-Encoding'));

        $packed = $this->get(self::TILE, ['Accept-Encoding' => 'gzip, deflate, br'])->assertOk()
            ->assertHeader('Content-Encoding', 'gzip')
            ->assertHeader('Vary', 'Accept-Encoding');
        $this->assertSame($plain->getContent(), gzdecode((string) $packed->getContent()));
        $this->assertLessThan(strlen((string) $plain->getContent()), strlen((string) $packed->getContent()));
        // Deux corps différents, deux ETag différents.
        $this->assertNotSame($plain->headers->get('ETag'), $packed->headers->get('ETag'));
    }

    public function test_a_versioned_address_is_cached_one_day_by_the_browser(): void
    {
        $this->get(self::TILE.'?v=1700000000-42')->assertOk()->assertHeader('Cache-Control', 'max-age=86400, public');
        $this->get(self::TILE)->assertOk()->assertHeader('Cache-Control', 'max-age=60, public');
        $this->get(self::STATIONS.'?v=1700000000-42')->assertOk()->assertHeader('Cache-Control', 'max-age=86400, public');
    }

    public function test_the_address_of_the_current_version_is_immutable(): void
    {
        $cache = app(MapDataCache::class);
        $immutable = 'immutable, max-age=31536000, public';

        $this->get(self::TILE.'?fields=map&v='.$cache->eraVersion(2030))->assertOk()->assertHeader('Cache-Control', $immutable);
        $this->get(self::STATIONS.'?v='.$cache->stationsVersion(2030))->assertOk()->assertHeader('Cache-Control', $immutable);
        $this->get('/api/v1/eras/1960/compare/2030/tiles/8/129/88.mvt?v='.$cache->compareVersion(1960, 2030))
            ->assertOk()->assertHeader('Cache-Control', $immutable);
        // La version d'une autre ressource n'est pas la sienne : un jour seulement.
        $this->get(self::STATIONS.'?v='.$cache->eraVersion(2030))->assertOk()->assertHeader('Cache-Control', 'max-age=86400, public');
    }

    public function test_the_stacked_tile_follows_the_version_of_all_eras(): void
    {
        $cache = app(MapDataCache::class);
        $url = '/api/v1/eras/stacked/tiles/8/129/88.mvt?v=';
        $first = $this->get($url.$cache->stackVersion(), ['Accept-Encoding' => 'gzip'])->assertOk()
            ->assertHeader('Cache-Control', 'immutable, max-age=31536000, public')
            ->assertHeader('Content-Encoding', 'gzip');
        $etag = (string) $first->headers->get('ETag');

        // Une ère passée recalculée : la version de toutes les ères change, la tuile aussi.
        $this->travel(MapDataCache::VERSION_TTL + 1)->seconds();
        LineSegment::where('era_id', $this->pastEra->id)->firstOrFail()->update(['status' => 'dismantled']);
        $cache->refreshEraVersions();
        $this->assertNotSame($etag, $this->get($url.$cache->stackVersion())->assertOk()->headers->get('ETag'));
    }

    public function test_the_map_page_gives_each_era_the_version_of_its_tiles_and_stations(): void
    {
        $cache = app(MapDataCache::class);

        $this->get('/maps')->assertOk()->assertInertia(fn ($page) => $page
            ->where('eras.0.year', 1960)
            ->where('eras.0.tiles_version', $cache->eraVersion(1960))
            ->where('eras.0.stations_version', $cache->stationsVersion(1960))
            ->where('eras.1.tiles_version', $cache->eraVersion(2030))
            ->where('stackVersion', $cache->stackVersion()));
    }

    public function test_an_empty_tile_stays_empty_even_compressed(): void
    {
        $this->get('/api/v1/eras/2030/tiles/14/16383/16383.mvt', ['Accept-Encoding' => 'gzip'])->assertOk()
            ->assertContent('')
            ->assertHeaderMissing('Content-Encoding');
    }

    /** @return list<string> noms des gares d'une FeatureCollection décodée */
    private function stationNames(mixed $features): array
    {
        $this->assertIsArray($features);

        return array_values(array_map(fn (array $f): string => (string) $f['properties']['name'], $features));
    }

    public function test_stations_are_cached_and_keep_their_content(): void
    {
        $first = $this->getJson(self::STATIONS)->assertOk()->assertHeader('Content-Type', 'application/json');
        $names = $this->stationNames($first->json('features'));
        $this->assertNotEmpty($names);
        // Caractères accentués écrits tels quels (fichier plus léger), JSON toujours valide.
        $this->assertStringNotContainsString('\\u00', (string) $first->getContent());

        $queries = 0;
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            if (str_contains($query->sql, 'ST_AsGeoJSON')) {
                $queries++;
            }
        });
        $this->assertSame($names, $this->stationNames($this->getJson(self::STATIONS)->assertOk()->json('features')));
        $this->assertSame(0, $queries);
    }

    public function test_unknown_eras_still_answer_404(): void
    {
        $this->get('/api/v1/eras/1835/tiles/8/129/88.mvt')->assertNotFound();
        $this->get('/api/v1/eras/1835/stations.geojson')->assertNotFound();
    }

    public function test_the_tile_query_runs_without_jit_and_within_a_time_budget(): void
    {
        // Réseau témoin étoffé : 300 tracés de 50 sommets autour de Paris, dans la tuile du zoom 4.
        for ($i = 0; $i < 300; $i++) {
            $points = [];
            for ($k = 0; $k < 50; $k++) {
                $points[] = Point::makeGeodetic(48.0 + $i * 0.004 + sin($k / 5) * 0.001, 1.5 + $k * 0.004);
            }
            LineSegment::factory()->create([
                'line_id' => $this->line->id, 'era_id' => $this->currentEra->id, 'status' => 'in_service',
                'traffic_type' => 'mixed', 'geom' => LineString::make($points),
            ]);
        }

        $jit = [];
        DB::listen(function (QueryExecuted $query) use (&$jit): void {
            if (str_contains($query->sql, 'jit')) {
                $jit[] = $query->sql;
            }
        });
        $started = hrtime(true);
        $tile = (string) $this->get('/api/v1/eras/2030/tiles/4/8/5.mvt')->assertOk()->getContent();
        $elapsedMs = (hrtime(true) - $started) / 1e6;

        $this->assertSame(['SET LOCAL jit = off'], $jit);
        $this->assertGreaterThan(1000, strlen($tile));
        // Sur ces données, la tuile se calcule en quelques dizaines de millisecondes ; la borne large
        // garde le test stable sur une machine chargée et signale une régression d'un ordre de grandeur.
        $this->assertLessThan(1500, $elapsedMs);
    }
}
