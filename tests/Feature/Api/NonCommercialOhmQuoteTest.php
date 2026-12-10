<?php

namespace Tests\Feature\Api;

use App\Mcp\Support\NonCommercialSources;
use App\Support\RedistributableDates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsRailNetwork;
use Tests\TestCase;

/**
 * Un fait d'OpenHistoricalMap dont les étiquettes (citation) reprennent la source non commerciale par
 * `source:url=` n'est pas servi hors du site : ni dans les listes, ni par identifiant, ni dans les histoires.
 * Un autre fait d'OpenHistoricalMap (autre `source:url=`) reste servi.
 */
class NonCommercialOhmQuoteTest extends TestCase
{
    use BuildsRailNetwork;
    use RefreshDatabase;

    private const TAINTED = 'way 1 : railway=rail, start_date=1880, source:url=http://archeoferroviaire.free.fr/v31/spip.php?article7, wikidata=Q1';

    private const CLEAN = 'way 2 : railway=rail, start_date=1881, source:url=https://fr.wikipedia.org/wiki/Ligne, wikidata=Q2';

    private int $tainted;

    private int $clean;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRailNetwork();
        $this->tainted = $this->ohm('1880-01-01', self::TAINTED);
        $this->clean = $this->ohm('1881-01-01', self::CLEAN);
    }

    private function ohm(string $date, string $quote): int
    {
        return (int) DB::table('line_events')->insertGetId(['line_id' => $this->line->id, 'type' => 'opening', 'event_date' => $date,
            'date_precision' => 'year', 'description' => 'Ouverture', 'source' => 'ohm', 'source_quote' => $quote,
            'source_url' => 'https://www.openhistoricalmap.org/way/1', 'confidence' => 'medium', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_the_matcher_reads_source_url_of_the_quote(): void
    {
        $nc = app(NonCommercialSources::class);
        $this->assertTrue($nc->excludes('line_events', 'ohm', 'https://www.openhistoricalmap.org/way/1', self::TAINTED));
        $this->assertTrue($nc->excludes('line_events', 'ohm', null, 'x, source:url = HTTP://WWW.Archeoferroviaire.free.fr/ , y'));
        $this->assertFalse($nc->excludes('line_events', 'ohm', 'https://www.openhistoricalmap.org/way/2', self::CLEAN));
        $this->assertFalse($nc->excludes('line_events', 'ohm', null, 'source=archeoferroviaire.free.fr'), 'seul un source:url= compte');
        $this->assertFalse($nc->excludes('line_events', 'ohm', null, null));
        $this->assertFalse(app(RedistributableDates::class)->servesLineEvent('ohm', null, self::TAINTED));
        $this->assertTrue(app(RedistributableDates::class)->servesLineEvent('ohm', null, self::CLEAN));
    }

    public function test_the_sql_condition_matches_the_php_matcher(): void
    {
        $ids = DB::table('line_events')->whereRaw(app(NonCommercialSources::class)->sqlKept('line_events', 'source', 'source_url', 'source_quote'))
            ->pluck('id')->map(fn ($i): int => (int) $i)->all();
        $this->assertContains($this->clean, $ids);
        $this->assertNotContains($this->tainted, $ids);
        // Sans la colonne de citation, la condition ne la lit pas (appelants sans source_quote).
        $this->assertContains($this->tainted, DB::table('line_events')->whereRaw(app(NonCommercialSources::class)->sqlKept('line_events'))->pluck('id')->map(fn ($i): int => (int) $i)->all());
    }

    public function test_rest_lists_and_shows_only_the_clean_event(): void
    {
        $ids = array_column($this->getJson('/api/v1/events?per_page=100')->assertOk()->json('data'), 'id');
        $this->assertContains($this->clean, $ids);
        $this->assertNotContains($this->tainted, $ids);

        $this->getJson('/api/v1/events/'.$this->clean)->assertOk()->assertJsonPath('data.source_quote', self::CLEAN);
        $this->getJson('/api/v1/events/'.$this->tainted)->assertNotFound();
    }

    public function test_the_story_of_such_an_event_is_not_found(): void
    {
        $this->getJson("/api/v1/lines/{$this->line->slug}/stories/{$this->tainted}")->assertNotFound()
            ->assertJsonPath('message', 'No event '.$this->tainted.' on line '.$this->line->slug.'.');
        // Témoin : l'autre événement est trouvé (sans histoire faute d'images, donc un autre message).
        $this->getJson("/api/v1/lines/{$this->line->slug}/stories/{$this->clean}")->assertNotFound()
            ->assertJsonPath('message', fn (string $m): bool => str_contains($m, 'has no story'));
    }

    public function test_graphql_and_the_line_history_leave_it_out(): void
    {
        $dates = array_column($this->getJson('/api/v1/lines/'.$this->line->slug.'/history')->assertOk()->json('events'), 'date');
        $this->assertNotContains('1880-01-01', $dates);
        $this->assertContains('1881-01-01', $dates);

        $res = $this->postJson('/graphql', ['query' => '{ lineEvents(first: 50) { data { id source_quote } } }']);
        $quotes = array_column((array) $res->json('data.lineEvents.data'), 'source_quote');
        $this->assertNotContains(self::TAINTED, $quotes);
    }
}
