<?php

namespace Tests\Feature\Performance;

use App\Models\Era;
use App\Models\LineSegment;
use App\Models\Material;
use App\Models\Station;
use App\Services\MapDataCache;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\BuildsRailNetwork;
use Tests\TestCase;

/**
 * Chiffres de l'accueil (SiteStats) versionnés par les versions des données de chaque ère (MapDataCache::eraVersions)
 * et par les séries de matériel : une visite ne compte plus les 406 000 tronçons de la base (150 ms en production le
 * 24/12/2026, à chaque visite), et les chiffres suivent quand même un recalcul du moteur ou une contribution appliquée.
 */
class HomeStatsVersionTest extends TestCase
{
    use BuildsRailNetwork;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRailNetwork();
        Cache::flush();
    }

    /**
     * Requêtes SQL d'une visite de l'accueil.
     *
     * @return list<string>
     */
    private function homeQueries(): array
    {
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $this->get('/')->assertOk();

        return $queries;
    }

    public function test_a_visit_does_not_read_the_segments_once_the_figures_are_cached(): void
    {
        $this->get('/')->assertOk();

        $queries = $this->homeQueries();

        $this->assertSame([], array_values(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'line_segments'))),
            implode("\n", $queries));
    }

    public function test_the_figures_follow_the_era_versions_refreshed_by_the_engine(): void
    {
        $this->get('/')->assertInertia(fn (Assert $page) => $page->where('stats.stations_count', 2)->where('stats.eras_count', 2));

        // Écritures du moteur (une ère de plus cartographiée, une gare de plus), puis sa fin : versions relues.
        $era = Era::factory()->create(['year' => 1970]);
        LineSegment::factory()->inService()->create(['line_id' => $this->line->id, 'era_id' => $era->id, 'length_meters' => 17_000]);
        Station::factory()->create(['slug' => 'gare-de-plus', 'department_code' => '78']);
        app(MapDataCache::class)->refreshEraVersions();

        $this->get('/')->assertInertia(fn (Assert $page) => $page->where('stats.stations_count', 3)->where('stats.eras_count', 3)
            ->where('profile', fn (Collection $profile): bool => $profile->firstWhere('year', 1970)['km'] === 17));
    }

    public function test_a_new_material_series_is_counted_at_once(): void
    {
        $this->get('/')->assertInertia(fn (Assert $page) => $page->where('stats.materials_count', 1));

        Material::factory()->create(['slug' => 'bb-9200-test', 'name' => 'BB 9200']);

        $this->get('/')->assertInertia(fn (Assert $page) => $page->where('stats.materials_count', 2));
    }
}
