<?php

namespace Tests\Feature\Commands;

use App\Models\Line;
use App\Services\EraTimeline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CommandSandbox;
use Tests\TestCase;

/**
 * Cas témoin de database/data/line_event_corrections_sourcees.php relevé par la relecture du matériel (25/11/2026) :
 * la déviation de la ligne de Grenoble à Montmélian (909903, Grenoble - Échirolles - Gières) n'avait aucune date et
 * manquait à toutes les ères historiques, pendant que l'ancien tracé urbain de 909000 y restait en service. Le graphe
 * des ères 2010 et 2020 n'avait donc aucun chemin de Grenoble à Gières, et Annecy - Grenoble passait par
 * Saint-André-le-Gaz. Les corrections du vrai fichier ouvrent la déviation le 28/10/1967, l'électrifient avec
 * Grenoble - Gières en septembre 1991 et ferment l'ancien tracé (voyageurs le 28/10/1967, tout trafic en 1983).
 */
class GrenobleDeviationCorrectionTest extends TestCase
{
    use CommandSandbox;
    use RefreshDatabase;

    private const FILE = 'line_event_corrections_sourcees.php';

    private const URL = 'https://fr.wikipedia.org/w/index.php?title=Ligne_de_Grenoble_%C3%A0_Montm%C3%A9lian&oldid=239895345';

    protected function setUp(): void
    {
        parent::setUp();
        $this->sandboxStorage();
        $this->era(2030, current: true);
    }

    /** @return list<array<string, mixed>> */
    private function corrections(): array
    {
        return array_values(array_filter(require database_path('data/'.self::FILE), fn (array $c): bool => in_array($c['line'], ['909903', '909000'], true)));
    }

    public function test_the_deviation_opens_in_1967_and_the_old_urban_route_closes(): void
    {
        $corrections = $this->corrections();
        $this->assertCount(4, $corrections);
        foreach ($corrections as $c) {
            if ($c['type'] !== 'electrification') {
                $this->assertSame(self::URL, $c['source_url'], 'permalien de l\'article déjà lu par l\'import');
            }
        }
        $deviation = $this->rfnLine('909903', 'Déviation de la ligne de Grenoble à Montmélian');
        $line = $this->rfnLine('909000', 'Ligne de Grenoble à Montmélian');
        DB::table('line_events')->insert([
            'line_id' => $line->id, 'type' => 'opening', 'event_date' => '1864-09-15', 'date_precision' => 'day',
            'description' => 'Import', 'source' => 'wikipedia', 'source_url' => self::URL, 'confidence' => 'high',
            'section_resolution' => 'whole_line', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->useDataFile(self::FILE, $corrections);

        foreach (['909903', '909000'] as $code) {
            $this->artisan('vff:apply-event-corrections', ['--line' => $code])->assertSuccessful();
        }

        $added = fn (Line $l): array => DB::table('line_events')->where('line_id', $l->id)->where('source', 'manual')
            ->orderBy('event_date')->get(['type', 'event_date', 'section_from', 'section_to'])
            ->map(fn (object $e): array => [$e->type, $e->event_date, $e->section_from, $e->section_to])->all();
        $this->assertSame([['opening', '1967-10-28', null, null], ['electrification', '1991-09-01', null, null]], $added($deviation), 'déviation entière : ouverte, puis électrifiée');
        $this->assertSame([
            ['closure_passenger', '1967-10-28', 'Grenoble', 'Grenoble Universités-Gières'],
            ['closure', '1983-01-01', 'Grenoble', 'Grenoble Universités-Gières'],
        ], $added($line));

        // Ère 2010 : la déviation roule, l'ancien tracé n'a plus de trafic.
        $events = DB::table('line_events')->where('line_id', $deviation->id)->get(['type', 'event_date'])
            ->map(fn (object $e): array => ['type' => $e->type, 'date' => $e->event_date, 'source' => 'manual'])->all();
        $this->assertSame('in_service', (new EraTimeline($events, 'PF'))->stateAt(2010)['status'] ?? null);
        $this->assertNull((new EraTimeline($events, 'PF'))->stateAt(1960), 'pas avant son ouverture');

        // Rejouable : un second passage n'ajoute rien.
        $this->artisan('vff:apply-event-corrections', ['--line' => '909903'])->assertSuccessful();
        $this->assertSame(2, DB::table('line_events')->where('line_id', $deviation->id)->count());
    }
}
