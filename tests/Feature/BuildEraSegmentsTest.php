<?php

namespace Tests\Feature;

use App\Models\Era;
use App\Models\Line;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * vff:build-era-segments de bout en bout (tracé de référence + événements datés
 * par portion → tronçons de chaque ère), sur les règles métier de la carte :
 *   - ouverte en totalité en 1970, fermée en partie en 1980 : en 1980, seule la
 *     partie non fermée est active ;
 *   - ère courante = état au 31/12 de min(2030, année actuelle) ;
 *   - LGV : voyageurs seuls, rien avant 1981 ;
 *   - services par défaut selon la catégorie de réseau ;
 *   - voie déposée visible dans la seule décennie qui suit la dépose ;
 *   - voie verte À CÔTÉ de rails restés en place : pas de dépose ;
 *   - patrimoine : train touristique en service, vélorail fermé ;
 *   - pas de tronçon de longueur nulle aux raccords en T (nœuds au millimètre).
 *
 * Chaque ligne : tracé est-ouest de 0,2° (≈ 15 km) à sa propre latitude.
 */
class BuildEraSegmentsTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, Era> */
    private array $eras = [];

    private float $lat = 46.0;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([1960, 1970, 1980, 1990, 2000, 2010, 2020, 2030] as $year) {
            $this->eras[$year] = $year === 2030 ? Era::factory()->current()->create(['year' => $year]) : Era::factory()->create(['year' => $year]);
        }
    }

    public function test_line_opened_in_1970_and_partly_closed_in_1980(): void
    {
        $line = $this->line('Ligne de Alpha à Bravo');
        $this->event($line, 'opening', '1970-05-01');
        $this->event($line, 'closure', '1980-09-28', section: [2.10, 2.20]);

        $this->build();

        $this->assertSame([], $this->km($line, 1960));
        $this->assertEqualsWithDelta(15.2, $this->km($line, 1970)['in_service/mixed'], 0.3);
        $this->assertSame(['abandoned/unknown', 'in_service/mixed'], array_keys($this->km($line, 1980)));
        $this->assertEqualsWithDelta(7.6, $this->km($line, 1980)['in_service/mixed'], 0.3, 'partie restée ouverte');
        $this->assertEqualsWithDelta(7.6, $this->km($line, 1980)['abandoned/unknown'], 0.3, 'partie fermée en 1980');
        $this->assertSame(['abandoned/unknown', 'in_service/mixed'], array_keys($this->km($line, 2030)));
    }

    public function test_current_era_shows_the_state_of_today(): void
    {
        $this->travelTo('2026-10-19 12:00:00');
        $closedLaterThisYear = $this->line('Ligne de Charlie à Delta');
        $this->event($closedLaterThisYear, 'opening', '1900-01-01');
        $this->event($closedLaterThisYear, 'closure', '2026-12-01');
        $closedEarlierThisYear = $this->line('Ligne de Echo à Foxtrot');
        $this->event($closedEarlierThisYear, 'opening', '1900-01-01');
        $this->event($closedEarlierThisYear, 'closure', '2026-01-15');
        $closedToday = $this->line('Ligne de Golf à Hotel');
        $this->event($closedToday, 'opening', '1900-01-01');
        $this->event($closedToday, 'closure', '2026-10-19');

        $this->build();

        // « 2030 » = aujourd'hui (19/10/2026) : la fermeture de décembre n'y est pas encore.
        $this->assertSame(['in_service/mixed'], array_keys($this->km($closedLaterThisYear, 2030)));
        $this->assertSame(['abandoned/unknown'], array_keys($this->km($closedEarlierThisYear, 2030)));
        $this->assertSame(['abandoned/unknown'], array_keys($this->km($closedToday, 2030)), 'fermée ce jour : fermée');
        $this->assertSame(['in_service/mixed'], array_keys($this->km($closedEarlierThisYear, 2020)));

        // Le lendemain de la fermeture de décembre, la carte courante la montre.
        $this->travelTo('2026-12-02 12:00:00');
        $this->build();
        $this->assertSame(['abandoned/unknown'], array_keys($this->km($closedLaterThisYear, 2030)));
    }

    public function test_high_speed_line_is_passenger_only_and_absent_before_1981(): void
    {
        $lgv = $this->line('LGV Sud-Est');
        // Date d'une ligne classique voisine (way OHM sous la tolérance) : sans objet pour une LGV.
        $this->event($lgv, 'opening', '1866-01-01', source: 'ohm');
        $this->event($lgv, 'opening', '1981-09-27');

        $this->build();

        foreach ([1960, 1970, 1980] as $year) {
            $this->assertSame([], $this->km($lgv, $year), "ère {$year}");
        }
        foreach ([1990, 2030] as $year) {
            $this->assertSame(['in_service/passenger'], array_keys($this->km($lgv, $year)), "ère {$year}");
        }
    }

    public function test_default_services_follow_the_network_category(): void
    {
        $lines = [];
        foreach (['principal' => 'mixed', 'secondaire' => 'mixed', 'particulier' => 'freight', 'militaire' => 'unknown'] as $network => $traffic) {
            $lines[$network] = [$this->line("Ligne {$network}", ['network' => $network]), $traffic];
            $this->event($lines[$network][0], 'opening', '1955-01-01');
        }

        $this->build();

        foreach ($lines as $network => [$line, $traffic]) {
            $this->assertSame(["in_service/{$traffic}"], array_keys($this->km($line, 1970)), $network);
        }
    }

    public function test_dated_removal_shows_only_in_the_following_decade(): void
    {
        $line = $this->line('Ligne de Golf à Hotel');
        $this->event($line, 'opening', '1900-01-01');
        $this->event($line, 'closure', '1965-01-01');
        $this->event($line, 'dismantling', '1985-01-01');

        $this->build();

        $this->assertSame(['in_service/mixed'], array_keys($this->km($line, 1960)));
        $this->assertSame(['abandoned/unknown'], array_keys($this->km($line, 1970)));
        $this->assertSame(['abandoned/unknown'], array_keys($this->km($line, 1980)));
        $this->assertSame(['dismantled/unknown'], array_keys($this->km($line, 1990)));
        foreach ([2000, 2010, 2020, 2030] as $year) {
            $this->assertSame([], $this->km($line, $year), "ère {$year}");
        }
    }

    public function test_greenway_beside_a_track_left_in_place_does_not_remove_it(): void
    {
        $beside = $this->line('Ligne de India à Juliett');
        $this->event($beside, 'opening', '1900-01-01');
        $this->event($beside, 'closure', '1991-01-01');
        $this->present($beside, 'greenway', 'osm');
        $this->present($beside, 'track_in_place', 'bdtopo', offsetDeg: 0.00005); // rails à ~5 m

        $converted = $this->line('Ligne de Kilo à Lima');
        $this->event($converted, 'opening', '1900-01-01');
        $this->event($converted, 'closure', '1991-01-01');
        $this->present($converted, 'greenway', 'osm');

        $this->build();

        // Rails observés : la voie reste fermée, jamais « déposée ».
        foreach ([2000, 2010, 2020, 2030] as $year) {
            $this->assertSame(['abandoned/unknown'], array_keys($this->km($beside, $year)), "voie verte à côté, ère {$year}");
        }
        // Voie verte sur l'emprise, sans rails : déposée juste après la fermeture, puis absente.
        $this->assertSame(['abandoned/unknown'], array_keys($this->km($converted, 2000)));
        $this->assertSame(['dismantled/unknown'], array_keys($this->km($converted, 2010)));
        $this->assertSame('greenway', DB::table('line_segments')->where('line_id', $converted->id)->where('era_id', $this->eras[2010]->id)->value('reuse'));
        $this->assertSame([], $this->km($converted, 2020));
    }

    public function test_heritage_operations_on_two_portions(): void
    {
        $line = $this->line('Ligne de Mike à November');
        $this->event($line, 'opening', '1900-01-01');
        $this->event($line, 'closure', '1960-01-01');
        $this->event($line, 'heritage_start', '1985-06-01', section: [2.00, 2.10], heritage: 'tourist_train');
        $this->event($line, 'heritage_start', '1995-06-01', section: [2.10, 2.20], heritage: 'velorail');

        $this->build();

        $rows = fn (int $year) => DB::table('line_segments')->where('line_id', $line->id)->where('era_id', $this->eras[$year]->id)
            ->orderBy('status')->get(['status', 'is_heritage', 'heritage_kind'])->map(fn ($r) => [$r->status, (bool) $r->is_heritage, $r->heritage_kind])->unique(fn ($r) => json_encode($r))->values()->all();

        $this->assertSame([['abandoned', false, null]], $rows(1980));
        $this->assertSame([['abandoned', false, null], ['in_service', true, 'tourist_train']], $rows(1990));
        $this->assertSame([['abandoned', true, 'velorail'], ['in_service', true, 'tourist_train']], $rows(2000));
    }

    public function test_manual_whole_line_heritage_date_beats_an_attested_observed_portion(): void
    {
        // Ligne hors RFN (vff:seed-off-network-lines) : exploitation associative datée « toute la
        // ligne » (manual, 1971) ; vff:import-heritage-lines n'observe qu'une portion, « attestée » en 2026.
        $line = $this->line('Ligne de Noyelles à Oscar', ['network' => 'particulier']);
        $this->event($line, 'opening', '1887-07-01', source: 'manual');
        $this->event($line, 'closure', '1969-12-31', source: 'manual');
        $this->event($line, 'heritage_start', '1971-07-04', source: 'manual', heritage: 'tourist_train');
        $this->event($line, 'heritage_start', '2026-01-01', section: [2.00, 2.10], source: 'heritage', heritage: 'tourist_train');

        $this->build();

        $heritageKm = fn (int $year) => round((float) DB::table('line_segments')->where('line_id', $line->id)
            ->where('era_id', $this->eras[$year]->id)->where('is_heritage', true)->sum('length_meters') / 1000, 1);
        $this->assertSame(['abandoned/unknown'], array_keys($this->km($line, 1970)));
        $this->assertEqualsWithDelta(15.5, $heritageKm(1980), 0.2, 'toute la ligne exploitée par l\'association dès 1980');
        $this->assertEqualsWithDelta(15.5, $heritageKm(2020), 0.2);
    }

    public function test_same_year_whole_openings_do_not_cap_an_inferred_later_opening(): void
    {
        // 752000 : « 1981 » (Wikidata, année) et 27/09/1981 (Wikipédia) pour toute la ligne ; une
        // portion non datée voisine d'une section ouverte en 2001 n'est pas ramenée à 1981.
        $line = $this->line('Ligne de Papa à Quebec (LGV)', ['is_lgv' => true]);
        $this->event($line, 'opening', '1981-01-01', source: 'wikidata');
        $this->event($line, 'opening', '1981-09-27');
        $this->event($line, 'opening', '1981-09-27', section: [2.00, 2.05], source: 'ohm');
        $this->event($line, 'opening', '2001-06-10', section: [2.05, 2.10], source: 'ohm');

        $this->build();

        $km1990 = array_sum($this->km($line, 1990));
        $this->assertEqualsWithDelta(3.8, $km1990, 0.4, 'seule la section de 1981 en 1990');
        $this->assertEqualsWithDelta(15.5, array_sum($this->km($line, 2010)), 0.4);
    }

    public function test_events_of_unresolved_portions_are_ignored(): void
    {
        $line = $this->line('Ligne de Oscar à Papa');
        $this->event($line, 'opening', '1900-01-01');
        // Fermeture citée « de Oscar à Quebec » mais non localisée : ne ferme rien.
        DB::table('line_events')->insert(['line_id' => $line->id, 'type' => 'closure_passenger', 'event_date' => '1950-01-01',
            'description' => 'Fermeture aux voyageurs de Oscar à Quebec', 'section_from' => 'Oscar', 'section_to' => 'Quebec',
            'section_resolution' => 'unresolved', 'source' => 'wikipedia', 'created_at' => now(), 'updated_at' => now()]);

        $this->build();

        $this->assertSame(['in_service/mixed'], array_keys($this->km($line, 1960)));
    }

    public function test_rebuild_is_idempotent(): void
    {
        $line = $this->line('Ligne de Romeo à Sierra');
        $this->event($line, 'opening', '1970-05-01');
        $this->event($line, 'closure', '1980-09-28', section: [2.10, 2.20]);

        $this->build();
        $first = DB::table('line_segments')->count();
        $this->build();

        $this->assertSame($first, DB::table('line_segments')->count());
    }

    public function test_single_line_run_reclassifies_the_current_era_with_sncf_data(): void
    {
        $line = $this->line('Ligne de Mike à November', ['code' => '999000']);
        $this->event($line, 'opening', '1970-05-01');
        $this->event($line, 'closure_passenger', '1975-06-01');
        // Une gare voyageurs à chaque bout : toute la ligne est desservie (classement par portion ou par ligne).
        foreach ([['87999000', 'Gare de Mike', 0, 2.00], ['87999001', 'Gare de November', 15200, 2.20]] as [$uic, $name, $pk, $lon]) {
            DB::table('sncf_gares')->insert(['code_uic' => $uic, 'code_ligne' => '999000', 'fret' => false, 'voyageurs' => true,
                'libelle' => $name, 'rg_troncon' => 1, 'pk_m' => $pk, 'lat' => $this->lat, 'lon' => $lon]);
        }

        DB::statement('DROP TABLE IF EXISTS tmp_chunks');
        $this->artisan('vff:build-era-segments', ['--line' => (string) $line->id])->assertSuccessful();

        $this->assertSame(['in_service/freight'], array_keys($this->km($line, 2020)), 'ère passée : trafic du moteur');
        $this->assertSame(['in_service/mixed'], array_keys($this->km($line, 2030)), 'ère courante : gare voyageurs SNCF, donc mixte');
    }

    public function test_single_line_run_replays_the_electrification_and_the_speeds_unless_no_enrich(): void
    {
        $line = $this->line('Ligne de Oscar à Papa', ['code' => '999100']);
        $this->event($line, 'opening', '1970-05-01');
        $enriched = fn () => DB::table('line_segments')->where('line_id', $line->id)->whereNull('electrification_source')->count();

        // --no-enrich : tronçons du moteur seuls, jamais enrichis.
        $this->artisan('vff:build-era-segments', ['--line' => (string) $line->id, '--no-classify' => true, '--no-enrich' => true])
            ->doesntExpectOutputToContain('Pas de cache local des vitesses SNCF')->assertSuccessful();
        $this->assertGreaterThan(0, $enriched(), 'moteur seul : électrification à rejouer');

        // Relance par ligne : électrification (vff:enrich-era-segments) et vitesses (cache seul, sans réseau).
        Http::preventStrayRequests();
        $this->artisan('vff:build-era-segments', ['--line' => (string) $line->id, '--no-classify' => true])
            ->expectsOutputToContain('Pas de cache local des vitesses SNCF')->assertSuccessful();
        $this->assertSame(0, $enriched(), 'chaque tronçon régénéré est enrichi');
        $this->assertGreaterThan(0, DB::table('line_segments')->where('line_id', $line->id)->count());
    }

    public function test_a_connector_end_a_hair_beyond_the_track_leaves_no_zero_length_segment(): void
    {
        $line = $this->line('Ligne de Oscar à Papa');
        $this->event($line, 'opening', '1970-05-01');
        // Raccord en T (vff:build-line-references) : extrémité au point le plus proche de la voie,
        // arrondie 1e-7 m au-delà (allers-retours Lambert-93 / WGS84) ; sans sommet de la voie à cet endroit.
        DB::insert(<<<'SQL'
            INSERT INTO line_reference_parts (line_id, source, source_trace_ids, matched_source, length_m, geom, created_at, updated_at)
            SELECT ?, 'osm', '[]', 'connector', 10, ST_Multi(ST_Transform(ST_MakeLine(p, ST_Translate(ST_ClosestPoint(m, p), 0, -1e-7)), 4326)), NOW(), NOW()
            FROM (SELECT ST_Transform(geom, 2154) AS m FROM line_reference_parts WHERE line_id = ?) r,
                 LATERAL (SELECT ST_Translate(ST_LineInterpolatePoint(ST_GeometryN(r.m, 1), 0.3), 0, 10) AS p) q
            SQL, [$line->id, $line->id]);

        $this->build();

        $lengths = DB::table('line_segments')->where('line_id', $line->id)->where('era_id', $this->eras[1970]->id)
            ->orderByRaw('ST_Length(geom::geography)')->pluck(DB::raw('ST_Length(geom::geography) AS m'))->map(fn ($m) => (float) $m)->all();
        $this->assertGreaterThan(5, $lengths[0], 'aucun tronçon de longueur nulle');
        $this->assertCount(3, $lengths, 'voie coupée au raccord en T, et le raccord');
        $reference = (float) DB::selectOne('SELECT SUM(ST_Length(geom::geography)) AS m FROM line_reference_parts WHERE line_id = ?', [$line->id])->m;
        $this->assertEqualsWithDelta($reference, array_sum($lengths), 1);
    }

    // ─── Trafic des ères passées : fermetures aux voyageurs ──────────────
    //
    // Une fermeture aux voyageurs (toute la ligne ou section) n'est pas masquée par une
    // fermeture totale ou au fret d'une autre source plus tardive : la portion est « fret »
    // entre les deux (EraTimeline::serviceClosuresNotCovered). Cas réels 643000, 413000.

    public function test_643000_whole_line_passenger_closure_under_local_closures_of_other_sources(): void
    {
        $line = $this->line('Ligne de Port-Sainte-Marie à Riscle');
        $this->event($line, 'opening', '1880-01-01', source: 'wikidata');
        $this->event($line, 'opening', '1880-06-06', section: [2.00, 2.20]);
        $this->event($line, 'closure_passenger', '1940-06-27');
        $this->event($line, 'closure_freight', '2007-01-01', section: [2.10, 2.20]);
        $this->event($line, 'closure', '2022-07-13', section: [2.00, 2.10], source: 'lignes-oubliees');

        $this->build();

        foreach ([1960, 1970, 1980, 1990, 2000] as $year) {
            $this->assertSame(['in_service/freight'], array_keys($this->km($line, $year)), "ère {$year} : fermée aux voyageurs en 1940");
        }
        foreach ([2010, 2020] as $year) {
            $km = $this->km($line, $year);
            $this->assertSame(['abandoned/unknown', 'in_service/freight'], array_keys($km), "ère {$year}");
            $this->assertEqualsWithDelta(7.6, $km['abandoned/unknown'], 0.3, 'Eauze - Riscle fermée au fret en 2007');
        }
        $this->assertSame(['abandoned/unknown'], array_keys($this->km($line, 2030)));
    }

    public function test_413000_passenger_closure_known_by_year_with_low_confidence_and_closures_by_section(): void
    {
        $line = $this->line('Ligne de Caen à Vire');
        $this->event($line, 'opening', '1886-08-22', section: [2.00, 2.20]);
        DB::table('line_events')->insert(['line_id' => $line->id, 'type' => 'closure_passenger', 'event_date' => '1938-01-01',
            'description' => 'Fermeture aux voyageurs', 'source' => 'wikipedia', 'confidence' => 'low', 'date_precision' => 'year',
            'section_resolution' => 'whole_line', 'created_at' => now(), 'updated_at' => now()]);
        $this->event($line, 'closure', '1954-11-12', section: [2.10, 2.20], source: 'ohm');
        $this->event($line, 'closure', '1972-04-04', section: [2.00, 2.10]);
        $this->event($line, 'declassification', '1994-07-11', section: [2.00, 2.10], source: 'lignes-oubliees');

        $this->build();

        $km1960 = $this->km($line, 1960);
        $this->assertSame(['abandoned/unknown', 'in_service/freight'], array_keys($km1960), 'fermée aux voyageurs en 1938, une section fermée en 1954');
        $this->assertSame(['abandoned/unknown'], array_keys($this->km($line, 1980)), 'plus aucune section en service après 1972');
    }

    public function test_passenger_closure_of_one_section_leaves_the_other_section_mixed(): void
    {
        $line = $this->line('Ligne de Tango à Uniform');
        $this->event($line, 'opening', '1900-01-01');
        $this->event($line, 'closure_passenger', '1938-10-02', section: [2.00, 2.10]);
        $this->event($line, 'closure', '1975-01-01', section: [2.10, 2.20], source: 'lignes-oubliees');

        $this->build();

        $km = $this->km($line, 1960);
        $this->assertSame(['in_service/freight', 'in_service/mixed'], array_keys($km));
        $this->assertEqualsWithDelta(7.6, $km['in_service/freight'], 0.3, 'section fermée aux voyageurs');
        $this->assertEqualsWithDelta(7.6, $km['in_service/mixed'], 0.3, 'autre section : voyageurs jusqu\'à sa fermeture totale');
        $this->assertSame(['abandoned/unknown', 'in_service/freight'], array_keys($this->km($line, 1980)));
    }

    public function test_passenger_reopening_of_one_section_after_a_whole_line_closure(): void
    {
        $line = $this->line('Ligne de Victor à Whiskey');
        $this->event($line, 'opening', '1900-01-01');
        $this->event($line, 'closure_passenger', '1938-10-02');
        $this->event($line, 'closure', '1995-01-01', section: [2.10, 2.20], source: 'lignes-oubliees');
        $this->event($line, 'reopening_passenger', '1985-06-01', section: [2.00, 2.10]);

        $this->build();

        $this->assertSame(['in_service/freight'], array_keys($this->km($line, 1980)));
        $km = $this->km($line, 1990);
        $this->assertSame(['in_service/freight', 'in_service/mixed'], array_keys($km), 'section rouverte aux voyageurs : mixte');
        $this->assertSame(['abandoned/unknown', 'in_service/mixed'], array_keys($this->km($line, 2000)));
    }

    public function test_conflicting_passenger_closures_follow_the_most_reliable_source(): void
    {
        $line = $this->line('Ligne de Xray à Yankee');
        $this->event($line, 'opening', '1900-01-01', source: 'lignes-oubliees');
        $this->event($line, 'closure_passenger', '1969-01-01');
        $this->event($line, 'closure_passenger', '1972-03-06', source: 'lignes-oubliees');
        $this->event($line, 'closure', '1995-01-01', section: [2.00, 2.20], source: 'ohm');

        $this->build();

        $this->assertSame(['in_service/mixed'], array_keys($this->km($line, 1970)), 'lignes-oubliees (1972) prime sur Wikipédia (1969)');
        $this->assertSame(['in_service/freight'], array_keys($this->km($line, 1980)));
    }

    public function test_reduced_seasonal_passenger_service_stays_mixed(): void
    {
        // Desserte d'été seulement (379000) : « other » (Réduction de la desserte voyageurs).
        $line = $this->line('Ligne de Zulu à Alpha');
        $this->event($line, 'opening', '1900-01-01');
        $this->event($line, 'other', '1970-01-01');
        $this->event($line, 'closure_freight', '1990-01-01', section: [2.00, 2.20], source: 'lignes-oubliees');

        $this->build();

        foreach ([1980, 2000, 2020] as $year) {
            $this->assertSame(['in_service/mixed'], array_keys($this->km($line, $year)), "ère {$year}");
        }
    }

    public function test_high_speed_line_never_turns_freight_whatever_closures_say(): void
    {
        $lgv = $this->line('LGV Atlantique', ['is_lgv' => true]);
        $this->event($lgv, 'opening', '1989-09-24');
        $this->event($lgv, 'closure_freight', '2000-01-01', section: [2.00, 2.20], source: 'lignes-oubliees');

        $this->build();

        foreach ([1990, 2000, 2010, 2020] as $year) {
            $this->assertSame(['in_service/passenger'], array_keys($this->km($lgv, $year)), "ère {$year}");
        }
    }

    public function test_line_exploited_today_keeps_freight_after_its_passenger_closure(): void
    {
        // Exploitée aujourd'hui (SNCF) : la fermeture au fret de 2007 est contredite ; la
        // fermeture aux voyageurs de 1940 (toute la ligne) reste : fret, pas mixte.
        $line = $this->line('Ligne de Bravo à Charlie', ['code' => '998000']);
        $this->event($line, 'opening', '1880-06-06', section: [2.00, 2.20]);
        $this->event($line, 'closure_passenger', '1940-06-27');
        $this->event($line, 'closure_freight', '2007-01-01', section: [2.00, 2.20]);
        DB::table('sncf_line_geometries')->insert(['code_ligne' => '998000', 'libelle' => 'Exploitée', 'pk_debut_m' => 0, 'pk_fin_m' => 15200,
            'geom' => DB::raw(sprintf("ST_GeomFromText('LINESTRING(2.0 %F, 2.2 %F)', 4326)", $line->getAttribute('ref_lat'), $line->getAttribute('ref_lat'))),
            'created_at' => now(), 'updated_at' => now()]);

        $this->build();

        foreach ([1960, 2000, 2010, 2020] as $year) {
            $this->assertSame(['in_service/freight'], array_keys($this->km($line, $year)), "ère {$year}");
        }
    }

    public function test_several_lines_can_be_rebuilt_in_one_run(): void
    {
        $a = $this->line('Ligne de Delta à Echo', ['code' => '997000']);
        $b = $this->line('Ligne de Foxtrot à Golf');
        $other = $this->line('Ligne de Hotel à India');
        foreach ([$a, $b, $other] as $line) {
            $this->event($line, 'opening', '1900-01-01');
            $this->event($line, 'closure_passenger', '1938-01-01');
            $this->event($line, 'closure', '1990-01-01', section: [2.00, 2.20], source: 'lignes-oubliees');
        }

        DB::statement('DROP TABLE IF EXISTS tmp_chunks');
        $this->artisan('vff:build-era-segments', ['--line' => "997000, {$b->id}", '--no-classify' => true, '--no-enrich' => true])->assertSuccessful();

        $this->assertSame(['in_service/freight'], array_keys($this->km($a, 1960)), 'par son code');
        $this->assertSame(['in_service/freight'], array_keys($this->km($b, 1960)), 'par son id');
        $this->assertSame([], $this->km($other, 1960), 'ligne non demandée : intacte');
    }

    public function test_sncf_closure_beats_an_ign_track_in_service_today_unless_the_line_was_sold(): void
    {
        // 085000 et autres (troncons-surs.md) : SNCF Réseau « Neutralisée », BD TOPO « En service ».
        // SNCF Réseau est l'exploitant : hors service en 2030. Une voie vendue (RER A à la RATP) que
        // l'IGN voit en service reste en service ; la chronologie des ères passées ne change pas.
        $neutralised = $this->line('Ligne de Juliett à Kilo', ['code' => '996000']);
        $sold = $this->line('Ligne de Lima à Mike', ['code' => '995000']);
        // Train touristique dont la portion n'est pas localisée (676000, train du pays Cathare) : sa règle reste.
        $tourist = $this->line('Ligne de Mike à Oscar', ['code' => '993000']);
        // Train touristique localisé sur une moitié : sa portion reste patrimoniale, l'autre suit SNCF Réseau.
        $placed = $this->line('Ligne de Papa à Romeo', ['code' => '992000']);
        $this->event($placed, 'heritage_start', '1992-01-01', section: [2.00, 2.10], source: 'heritage', heritage: 'tourist_train');
        foreach ([[$neutralised, 'Neutralisée'], [$sold, 'Déclassée vendue'], [$tourist, 'Neutralisée'], [$placed, 'Neutralisée']] as [$line, $libelle]) {
            $this->event($line, 'opening', '1900-01-01');
            $this->sncf($line, $libelle);
            $this->ignInService($line);
        }
        DB::table('line_events')->insert(['line_id' => $tourist->id, 'type' => 'heritage_start', 'event_date' => '1992-01-01', 'description' => 'train touristique',
            'source' => 'heritage', 'heritage_kind' => 'tourist_train', 'section_resolution' => 'unresolved', 'section_from' => 'Mike', 'section_to' => 'Nulle part',
            'created_at' => now(), 'updated_at' => now()]);

        $this->build();

        $this->assertSame(['abandoned/unknown'], array_keys($this->km($neutralised, 2030)));
        $this->assertSame(['in_service/mixed'], array_keys($this->km($neutralised, 2020)), 'ère passée : la chronologie');
        $this->assertSame(['in_service/mixed'], array_keys($this->km($sold, 2030)));
        $this->assertSame(['in_service/mixed'], array_keys($this->km($tourist, 2030)));
        $this->assertEqualsWithDelta(7.6, $this->km($placed, 2030)['abandoned/unknown'] ?? 0.0, 0.3, 'hors de la portion du train touristique');
        $this->assertEqualsWithDelta(15.2, array_sum($this->km($placed, 2030)), 0.3);
    }

    public function test_high_speed_junction_touching_its_line_opens_with_it(): void
    {
        // 752323 Raccordement Sud de Montereau LGV, 431300 Raccordement de Massy (LGV), 226309 Arras-Nord... : raccordements
        // d'une famille de code de LGV, classés LGV, qui touchent leur LGV. Toujours datés par elle (au plus tôt avec la plus
        // récente des lignes reliées), contrairement à un raccordement de la famille sans extrémité sur la LGV (005390
        // Vendenheim, test suivant). La garde de Vendenheim les avait sortis de toutes les ères passées (21 lignes).
        $classic = $this->line('Ligne de Victor à Whiskey');
        $this->event($classic, 'opening', '1900-01-01');
        $highSpeed = $this->line('Ligne de Paris à Xray (LGV)', ['code' => '988000', 'is_lgv' => true]);
        $this->event($highSpeed, 'opening', '1981-09-27');
        $junction = $this->connector('Raccordement de Yankee (LGV)', $highSpeed, $classic, 2.10, '988323');
        $junction->forceFill(['is_lgv' => true])->save();

        $this->build();

        $this->assertSame([], $this->km($junction, 1980));
        $this->assertSame(['in_service'], array_values(array_unique(array_map(fn (string $k): string => explode('/', $k)[0], array_keys($this->km($junction, 1990))))));
    }

    public function test_undated_junction_between_two_classic_lines_opens_with_the_later_one(): void
    {
        // 830366 Lyon-Guillotière - Lyon-Part-Dieu, 562300 Saint-Pierre-des-Corps vers Nantes... : jamais
        // datés, présents seulement en 2030. Ouverture déduite : au plus tôt avec la plus récente des
        // lignes reliées (1965), jamais une date sourcée (rien n'est écrit dans line_events).
        $older = $this->line('Ligne de November à Oscar');
        $newer = $this->line('Ligne de Papa à Quebec');
        $this->event($older, 'opening', '1900-01-01');
        $this->event($newer, 'opening', '1965-06-01');
        $junction = $this->connector('Raccordement de Romeo', $older, $newer, 2.10);
        // Raccordement que SNCF Réseau dit neutralisé (La Chapelle-Saint-Denis, Les Vallées) : on ignore
        // aussi quand il a fermé, pas d'ouverture déduite (il vivrait sans preuve jusqu'en 2020).
        $neutralised = $this->connector('Raccordement de Sierra', $older, $newer, 2.15, '994300');
        DB::table('sncf_line_geometries')->insert(['code_ligne' => '994300', 'libelle' => 'Neutralisée', 'created_at' => now(), 'updated_at' => now(),
            'geom' => DB::raw(sprintf("ST_GeomFromText('LINESTRING(2.15 %F, 2.15 %F)', 4326)", $older->getAttribute('ref_lat'), $newer->getAttribute('ref_lat')))]);
        $this->ignInService($neutralised, 2.15, $older->getAttribute('ref_lat'), $newer->getAttribute('ref_lat'));
        // Raccordement d'une famille de code de LGV (005390 Vendenheim, LGV Est) entre deux lignes classiques :
        // jamais plus ancien que sa LGV, pas daté sans extrémité sur elle.
        $this->line('Ligne de Paris à Tango (LGV)', ['code' => '989000', 'is_lgv' => true]);
        $highSpeed = $this->connector('Raccordement de Tango', $older, $newer, 2.05, '989390');

        $this->build();

        $this->assertSame([], $this->km($junction, 1960));
        $this->assertSame(['in_service/mixed'], array_keys($this->km($junction, 1970)));
        $this->assertSame(0, DB::table('line_events')->where('line_id', $junction->id)->count());
        $this->assertSame([], $this->km($neutralised, 2020));
        $this->assertSame([], $this->km($highSpeed, 2020));
        $this->assertSame(['in_service/unknown'], array_keys($this->km($highSpeed, 2030)));
        $this->assertSame(['abandoned/unknown'], array_keys($this->km($neutralised, 2030)));
    }

    // ─── Fabrique ────────────────────────────────────────────────────────

    /**
     * Une ligne par appel : la table temporaire du moteur (ON COMMIT DROP) n'est pas
     * supprimée dans la transaction englobante de RefreshDatabase, on la supprime entre deux.
     */
    private function build(): void
    {
        foreach (DB::table('lines')->orderBy('id')->pluck('id') as $id) {
            DB::statement('DROP TABLE IF EXISTS tmp_chunks');
            $this->artisan('vff:build-era-segments', ['--line' => (string) $id, '--no-classify' => true, '--no-enrich' => true])->assertSuccessful();
        }
    }

    /** @return array<string, float> « statut/trafic » → km de la ligne à l'ère, triés par clé */
    private function km(Line $line, int $year): array
    {
        $rows = DB::table('line_segments')->where('line_id', $line->id)->where('era_id', $this->eras[$year]->id)
            ->selectRaw("status || '/' || traffic_type AS k, SUM(ST_Length(geom::geography)) / 1000.0 AS km")->groupBy('k')->orderBy('k')->get();

        return $rows->mapWithKeys(fn ($r) => [$r->k => round((float) $r->km, 2)])->all();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return Line&object{lat: float} ligne portant la latitude de son axe (attribut de test)
     */
    private function line(string $name, array $attributes = []): Line
    {
        $this->lat += 0.05;
        /** @var Line&object{lat: float} $line */
        $line = Line::factory()->create($attributes + ['name' => $name, 'code' => null, 'network' => 'principal', 'is_lgv' => false,
            'gauge_mm_default' => 1435]);
        $line->setAttribute('lat', $this->lat);
        $geom = $this->multi(2.00, 2.20, $this->lat);
        $now = now();
        DB::table('line_reference_geometries')->insert(['line_id' => $line->id, 'length_m' => 15200, 'sources' => '[]',
            'geom' => DB::raw($geom), 'created_at' => $now, 'updated_at' => $now]);
        DB::table('line_reference_parts')->insert(['line_id' => $line->id, 'source' => 'osm', 'source_trace_ids' => '[]', 'length_m' => 15200,
            'geom' => DB::raw($geom), 'created_at' => $now, 'updated_at' => $now]);
        unset($line->lat);
        $line->setAttribute('ref_lat', $this->lat);

        return $line;
    }

    /** @param  array{0: float, 1: float}|null  $section  longitudes de la portion (toute la ligne si null) */
    private function event(Line $line, string $type, string $date, ?array $section = null, string $source = 'wikipedia', ?string $heritage = null): void
    {
        $lat = $line->getAttribute('ref_lat');
        DB::table('line_events')->insert([
            'line_id' => $line->id, 'type' => $type, 'event_date' => $date, 'description' => "{$type} {$date}", 'source' => $source,
            'heritage_kind' => $heritage,
            'section_resolution' => $section ? 'pk' : null,
            'section_pk_start_m' => $section ? (int) (($section[0] - 2.00) * 76000) : null,
            'section_pk_end_m' => $section ? (int) (($section[1] - 2.00) * 76000) : null,
            'section_geom' => $section ? DB::raw($this->multi($section[0], $section[1], $lat)) : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function present(Line $line, string $state, string $source, float $offsetDeg = 0.0): void
    {
        DB::table('present_states')->insert(['source' => $source, 'source_ref' => "{$source}-{$line->id}-{$state}", 'state' => $state,
            'geom' => DB::raw($this->multi(2.00, 2.20, $line->getAttribute('ref_lat') + $offsetDeg)), 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Statut SNCF Réseau du tronçon (formes des lignes) sur tout le tracé de la ligne. */
    private function sncf(Line $line, string $libelle): void
    {
        $lat = $line->getAttribute('ref_lat');
        DB::table('sncf_line_geometries')->insert(['code_ligne' => $line->code, 'libelle' => $libelle, 'pk_debut_m' => 0, 'pk_fin_m' => 15200,
            'geom' => DB::raw(sprintf("ST_GeomFromText('LINESTRING(2.0 %F, 2.2 %F)', 4326)", $lat, $lat)), 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Voie BD TOPO « En service » sur tout le tracé de la ligne (axe est-ouest, ou nord-sud à la longitude $lon). */
    private function ignInService(Line $line, ?float $lon = null, ?float $lat1 = null, ?float $lat2 = null): void
    {
        $lat = $line->getAttribute('ref_lat');
        $wkt = $lon === null ? sprintf('LINESTRING(2.0 %F, 2.2 %F)', $lat, $lat) : sprintf('LINESTRING(%F %F, %F %F)', $lon, $lat1, $lon, $lat2);
        DB::table('source_traces')->insert(['source' => 'bdtopo', 'source_ref' => "bdtopo-{$line->id}", 'layer' => 'Voie ferrée principale',
            'properties' => json_encode(['etat_de_l_objet' => 'En service']), 'seen_at' => now(), 'geom' => DB::raw("ST_GeomFromText('{$wkt}', 4326)")]);
    }

    /** Ligne nord-sud à la longitude $lon, d'une ligne de test à l'autre (extrémités posées sur leur axe). */
    private function connector(string $name, Line $from, Line $to, float $lon, ?string $code = null): Line
    {
        $line = Line::factory()->create(['name' => $name, 'code' => $code, 'network' => 'principal', 'is_lgv' => false, 'gauge_mm_default' => 1435]);
        $geom = sprintf("ST_GeomFromText('MULTILINESTRING((%F %F, %F %F))', 4326)", $lon, $from->getAttribute('ref_lat'), $lon, $to->getAttribute('ref_lat'));
        $length = (int) round(abs($to->getAttribute('ref_lat') - $from->getAttribute('ref_lat')) * 111_200);
        $now = now();
        DB::table('line_reference_geometries')->insert(['line_id' => $line->id, 'length_m' => $length, 'sources' => '[]',
            'geom' => DB::raw($geom), 'created_at' => $now, 'updated_at' => $now]);
        DB::table('line_reference_parts')->insert(['line_id' => $line->id, 'source' => 'osm', 'source_trace_ids' => '[]', 'length_m' => $length,
            'geom' => DB::raw($geom), 'created_at' => $now, 'updated_at' => $now]);

        return $line;
    }

    private function multi(float $lon1, float $lon2, float $lat): string
    {
        return sprintf("ST_GeomFromText('MULTILINESTRING((%F %F, %F %F, %F %F))', 4326)", $lon1, $lat, ($lon1 + $lon2) / 2, $lat, $lon2, $lat);
    }
}
