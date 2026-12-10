<?php

namespace Tests\Unit\Materials;

use App\Services\Materials\LineMaterialLinker;
use App\Services\Materials\WikidataMaterialMapper;
use App\Services\Materials\WikidataMaterialRules;
use App\Services\Materials\WikidataMaterialSource;
use Tests\TestCase;

/**
 * Traduction d'un élément Wikidata en fiche VFF : aucun champ estimé, provenance par champ,
 * prudence sur les dates, les nombres et les unités.
 */
class WikidataMaterialMapperTest extends TestCase
{
    private WikidataMaterialMapper $mapper;

    /** Libellés des éléments cités. */
    private const LABELS = [
        'Q309084' => ['fr' => 'Alstom', 'en' => 'Alstom'],
        'Q3300038' => ['fr' => 'Matériel de Traction Électrique', 'en' => null],
        'Q13646' => ['fr' => 'SNCF', 'en' => 'SNCF'],
        'Q106530439' => ['fr' => 'électrification ferroviaire 25 kV 50 Hz', 'en' => null],
        'Q1999572' => ['fr' => 'écartement standard', 'en' => 'standard gauge'],
        'Q24686956' => ['fr' => "B'B'", 'en' => "Bo'Bo'"],
    ];

    private const COMMONS = [
        'BB 15025.JPG' => [
            'file_title' => 'File:BB 15025.JPG', 'thumb_url' => 'https://upload.wikimedia.org/thumb/BB_15025.JPG/500px-BB_15025.JPG',
            'display_url' => 'https://upload.wikimedia.org/BB_15025.JPG', 'source_url' => 'https://commons.wikimedia.org/wiki/File:BB_15025.JPG',
            'width' => 4928, 'height' => 3264, 'author' => 'Florian Fèvre', 'license' => 'CC BY-SA 4.0',
            'license_url' => 'https://creativecommons.org/licenses/by-sa/4.0', 'rights_status' => 'open_license',
            'commercial_ok' => true, 'share_alike' => true, 'attribution_required' => true,
            'attribution' => 'Florian Fèvre, CC BY-SA 4.0, via Wikimedia Commons',
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->mapper = new WikidataMaterialMapper(WikidataMaterialRules::default());
    }

    /** Élément BB 15000, tel que réduit par WikidataMaterialSource::trimEntity. */
    private function bb15000(array $claims = []): array
    {
        $v = fn (mixed $value, array $q = [], string $rank = 'normal'): array => ['v' => $value, 'q' => $q, 'rank' => $rank];

        return [
            'labels' => ['fr' => 'SNCF BB 15000', 'en' => 'SNCF Class BB 15000'],
            'descriptions' => ['fr' => 'série de 65 locomotives électriques de la SNCF'],
            'aliases' => ['fr' => ['BB 15000', 'Nez cassé']],
            'sitelinks' => ['frwiki' => 'BB 15000', 'enwiki' => 'SNCF Class BB 15000'],
            'claims' => $claims + [
                'P176' => [$v('Q309084'), $v('Q3300038')],
                'P137' => [$v('Q13646', ['P580' => [['time' => '+1971-05-01T00:00:00Z', 'precision' => 11]]])],
                'P729' => [$v(['time' => '+1971-00-00T00:00:00Z', 'precision' => 9])],
                'P1092' => [$v(['amount' => 65.0, 'unit' => null])],
                'P2052' => [$v(['amount' => 160.0, 'unit' => 'Q180154'])],
                'P930' => [$v('Q106530439')],
                'P1064' => [$v('Q1999572')],
                'P2978' => [$v('Q24686956')],
                'P2802' => [$v("15001 \u{2013} 15065")],
                'P18' => [$v('Autre.jpg'), $v('BB 15025.JPG', [], 'preferred')],
                'P373' => [$v('SNCF Class BB 15000')],
            ],
        ];
    }

    private function map(array $entity, array $ancestors = ['Q625151'], array $categories = []): array|string
    {
        return $this->mapper->map('Q746572', $entity, $ancestors, self::LABELS, ['Q1999572' => 1435], self::COMMONS, $categories);
    }

    public function test_an_entity_becomes_a_complete_sheet_with_provenance_per_field(): void
    {
        $sheet = $this->map($this->bb15000());

        $this->assertIsArray($sheet);
        $this->assertSame('BB 15000', $sheet['name'], 'titre Wikipédia, sans « SNCF »');
        $this->assertSame('locomotive_electrique', $sheet['type']);
        $this->assertSame(['SNCF BB 15000', 'SNCF Class BB 15000', 'Nez cassé'], $sheet['designations'], 'sans le nom ni doublon');
        $this->assertSame('Alstom, Matériel de Traction Électrique', $sheet['builder']);
        $this->assertSame([['name' => 'SNCF', 'wikidata_id' => 'Q13646', 'from_year' => 1971, 'to_year' => null, 'units' => null]], $sheet['operators']);
        $this->assertSame([1971, null, 65, 160], [$sheet['in_service_from'], $sheet['in_service_to'], $sheet['units_built'], $sheet['max_speed_kmh']]);
        $this->assertNull($sheet['power_kw'], 'non renseignée : jamais estimée');
        $this->assertSame(1435, $sheet['gauge_mm']);
        $this->assertSame("B'B'", $sheet['wheel_arrangement']);
        $this->assertSame('15001 - 15065', $sheet['fleet_numbers'], 'tiret moyen remplacé');
        $this->assertSame('File:BB 15025.JPG', $sheet['image']['file'], 'image de rang préféré');
        $this->assertSame('Florian Fèvre, CC BY-SA 4.0, via Wikimedia Commons', $sheet['image']['attribution']);

        $this->assertSame(['source' => 'wikidata', 'ref' => 'Q746572#P729'], $sheet['provenance']['in_service_from']);
        $this->assertSame(['source' => 'wikidata', 'ref' => 'Q746572#P279:Q625151'], $sheet['provenance']['type']);
        $this->assertSame('commons', $sheet['provenance']['image']['source']);
        $this->assertArrayNotHasKey('power_kw', $sheet['provenance'], 'pas de provenance pour un champ vide');
    }

    /** Revue des PR #19 et #20 : un constructeur sans libellé (Q529531) reste dans la liste, pas dans le texte joint. */
    public function test_a_builder_without_a_label_stays_in_the_list_but_not_in_the_joined_text(): void
    {
        $sheet = $this->map($this->bb15000(['P176' => [['v' => 'Q309084', 'q' => [], 'rank' => 'normal'], ['v' => 'Q529531', 'q' => [], 'rank' => 'normal']]]));

        $this->assertIsArray($sheet);
        $this->assertSame('Alstom', $sheet['builder']);
        $this->assertSame(['Alstom', 'Q529531'], array_column($sheet['builders'], 'name'), 'identifiant gardé, avec son wikidata_id');
    }

    public function test_a_decade_is_not_a_year_and_an_impossible_retirement_is_dropped(): void
    {
        $decade = ['v' => ['time' => '+1970-00-00T00:00:00Z', 'precision' => 8], 'q' => [], 'rank' => 'normal'];
        $sheet = $this->map($this->bb15000(['P729' => [$decade]]));
        $this->assertNull($sheet['in_service_from']);

        $before = ['v' => ['time' => '+1960-00-00T00:00:00Z', 'precision' => 9], 'q' => [], 'rank' => 'normal'];
        $sheet = $this->map($this->bb15000(['P730' => [$before]]));
        $this->assertSame(1971, $sheet['in_service_from']);
        $this->assertNull($sheet['in_service_to']);
    }

    public function test_an_ambiguous_number_built_is_left_empty(): void
    {
        $count = fn (float $n, array $q = []): array => ['v' => ['amount' => $n, 'unit' => null], 'q' => $q, 'rank' => 'normal'];

        $sheet = $this->map($this->bb15000(['P1092' => [$count(10, ['P580' => [[]]]), $count(20, ['P580' => [[]]])]]));
        $this->assertNull($sheet['units_built']);

        $sheet = $this->map($this->bb15000(['P1092' => [$count(10, ['P580' => [[]]]), $count(30)]]));
        $this->assertSame(30, $sheet['units_built'], 'la seule valeur sans qualificatif');
    }

    public function test_a_converted_power_keeps_its_original_value(): void
    {
        $sheet = $this->map($this->bb15000(['P2109' => [
            ['v' => ['amount' => 2000.0, 'unit' => 'Q160857'], 'q' => [], 'rank' => 'normal'],
            ['v' => ['amount' => 1000.0, 'unit' => 'Q3320608'], 'q' => [], 'rank' => 'normal'],
        ]]));

        $this->assertSame(1471, $sheet['power_kw'], 'la plus grande');
        $this->assertSame(['amount' => 2000.0, 'unit' => 'Q160857'], $sheet['provenance']['power_kw']['original']);
    }

    public function test_series_outside_the_scope_are_skipped_with_a_reason(): void
    {
        $this->assertSame(WikidataMaterialMapper::SKIP_NO_ENTITY, $this->mapper->map('Q1', null, [], [], [], []));
        $this->assertSame(WikidataMaterialMapper::SKIP_METRO, $this->map($this->bb15000(), ['Q625151', 'Q1144784']));
        $this->assertSame(WikidataMaterialMapper::SKIP_NO_TYPE, $this->map($this->bb15000(), []));
        $foreign = $this->bb15000(['P137' => [['v' => 'Q3359730', 'q' => [], 'rank' => 'normal']]]);
        $this->assertSame(WikidataMaterialMapper::SKIP_FOREIGN, $this->map($foreign));

        $nameless = ['labels' => [], 'sitelinks' => []] + $this->bb15000();
        $this->assertSame(WikidataMaterialMapper::SKIP_NO_NAME, $this->map($nameless));
    }

    public function test_wikipedia_categories_rank_a_series_that_wikidata_does_not_classify(): void
    {
        $sheet = $this->map($this->bb15000(), [], ['Locomotive électrique de la SNCF']);
        $this->assertSame('locomotive_electrique', $sheet['type']);
        $this->assertSame(['source' => 'wikipedia', 'ref' => 'Catégorie:Locomotive électrique de la SNCF'], $sheet['provenance']['type']);

        $this->assertSame(WikidataMaterialMapper::SKIP_METRO, $this->map($this->bb15000(), [], ['Matériel roulant du métro de Lyon']));
    }

    public function test_the_label_is_used_when_there_is_no_french_article(): void
    {
        $entity = ['sitelinks' => []] + $this->bb15000();
        $sheet = $this->map($entity);

        $this->assertSame('SNCF BB 15000', $sheet['name']);
        $this->assertSame('Q746572#label:fr', $sheet['provenance']['name']['ref']);
    }

    /** Infobox lue dans l'article Wikipédia de la série. */
    private function infobox(array $parameters, bool $shared = false): array
    {
        return ['title' => 'BB 15000', 'revid' => 237800094, 'parameters' => $parameters, 'read_on' => '2026-11-19'] + ($shared ? ['shared' => true] : []);
    }

    public function test_a_railcar_becomes_bimode_only_when_wikidata_or_its_article_says_so(): void
    {
        // Wikidata : classe « engin ferroviaire bi-modes ».
        $sheet = $this->map($this->bb15000(), ['Q1567915', 'Q483373', 'Q28455463']);
        $this->assertSame('bimode', $sheet['type']);
        $this->assertSame('Q746572#P279:Q28455463', $sheet['provenance']['type']['ref']);

        // Un autorail sans classe bimode reste autorail ; son article l'annonce bimode : sa catégorie change, avec la révision citée.
        $this->assertSame('autorail', $this->map($this->bb15000(), ['Q1567915'])['type']);
        $sheet = $this->mapper->map('Q746572', $this->bb15000(), ['Q1567915'], self::LABELS, [], [], [], $this->infobox(['type' => 'automotrice bimode']));
        $this->assertSame('bimode', $sheet['type']);
        $this->assertSame(['source' => 'wikipedia', 'ref' => 'BB 15000#infobox:Type', 'revid' => 237800094], $sheet['provenance']['type']);

        // Une locomotive n'est pas reclassée par l'infobox (la famille Traxx écrit « bimode » dans sa motorisation).
        $sheet = $this->mapper->map('Q746572', $this->bb15000(), ['Q625151'], self::LABELS, [], [], [], $this->infobox(['type' => 'automotrice bimode']));
        $this->assertSame('locomotive_electrique', $sheet['type']);
    }

    public function test_the_service_state_comes_only_from_a_source_with_its_reading_date(): void
    {
        $withoutSource = $this->map($this->bb15000());
        $this->assertNull($withoutSource['service_status'], 'une date de retrait absente ne prouve pas que la série circule');
        $this->assertNull($withoutSource['service_status_checked_at']);
        $this->assertArrayNotHasKey('service_status', $withoutSource['provenance']);

        // Effectif de l'infobox, daté d'une année récente.
        $sheet = $this->mapper->map('Q746572', $this->bb15000(), ['Q625151'], self::LABELS, [], [], [], $this->infobox(['effectif' => '1 au 13 07 2026']));
        $this->assertSame(['in_service', '2026-11-19'], [$sheet['service_status'], $sheet['service_status_checked_at']]);
        $this->assertSame(['source' => 'wikipedia', 'ref' => 'BB 15000#infobox:Effectif', 'revid' => 237800094, 'as_of' => '2026-07-13', 'units' => 1], $sheet['provenance']['service_status']);

        // Effectif nul : retirée. Effectif d'une année trop ancienne, ou sans date : rien.
        $this->assertSame('withdrawn', $this->mapper->map('Q746572', $this->bb15000(), ['Q625151'], self::LABELS, [], [], [], $this->infobox(['effectif' => '0 en 2025']))['service_status']);
        $this->assertNull($this->mapper->map('Q746572', $this->bb15000(), ['Q625151'], self::LABELS, [], [], [], $this->infobox(['effectif' => '12 rames (en 2012)']))['service_status']);
        $this->assertNull($this->mapper->map('Q746572', $this->bb15000(), ['Q625151'], self::LABELS, [], [], [], $this->infobox(['effectif' => '12 rames']))['service_status']);
    }

    public function test_the_fleet_of_an_article_shared_by_several_series_is_not_given_to_one_of_them(): void
    {
        $sheet = $this->mapper->map('Q746572', $this->bb15000(), ['Q625151'], self::LABELS, [], [], [], $this->infobox(['effectif' => '513 au 18 05 2026'], shared: true));

        $this->assertSame('in_service', $sheet['service_status']);
        $this->assertArrayNotHasKey('units', $sheet['provenance']['service_status']);
    }

    public function test_wikidata_state_of_use_comes_first_and_keeps_its_value_and_date(): void
    {
        $entity = ['read_on' => '2026-11-18'] + $this->bb15000(['P5817' => [['v' => 'Q55654238', 'q' => ['P585' => [['time' => '+2025-03-00T00:00:00Z', 'precision' => 10]]], 'rank' => 'normal']]]);
        $sheet = $this->mapper->map('Q746572', $entity, ['Q625151'], self::LABELS, [], [], [], $this->infobox(['effectif' => '0 en 2025']));

        $this->assertSame(['in_service', '2026-11-18'], [$sheet['service_status'], $sheet['service_status_checked_at']]);
        $this->assertSame(['source' => 'wikidata', 'ref' => 'Q746572#P5817', 'value' => 'Q55654238', 'as_of' => '2025-03'], $sheet['provenance']['service_status']);

        // Valeur inconnue (« abandonné », par exemple) : aucun état.
        $unknown = ['read_on' => '2026-11-18'] + $this->bb15000(['P5817' => [['v' => 'Q1', 'q' => [], 'rank' => 'normal']]]);
        $this->assertNull($this->map($unknown)['service_status']);
    }

    public function test_the_discontinued_date_is_used_when_there_is_no_retirement_date(): void
    {
        $end = ['v' => ['time' => '+1999-00-00T00:00:00Z', 'precision' => 9], 'q' => [], 'rank' => 'normal'];
        $sheet = $this->map($this->bb15000(['P2669' => [$end]]));

        $this->assertSame(1999, $sheet['in_service_to']);
        $this->assertSame('Q746572#P2669', $sheet['provenance']['in_service_to']['ref']);
    }

    public function test_a_series_attested_on_a_french_line_keeps_its_attestation_and_skips_the_operator_rule(): void
    {
        $foreign = $this->bb15000(['P137' => [['v' => 'Q3359730', 'q' => [], 'rank' => 'normal']]]);
        $attestation = ['source' => 'wikipedia', 'ref' => 'LGV Est européenne'];

        $sheet = $this->mapper->map('Q746572', $foreign, ['Q625151'], self::LABELS, [], [], [], null, $attestation);

        $this->assertIsArray($sheet);
        $this->assertSame('attested', $sheet['scope']);
        $this->assertSame($attestation, $sheet['provenance']['scope']);
        // Une série rattachée à la France par Wikidata est du périmètre « france » avec sa propre provenance.
        $french = $this->map($this->bb15000());
        $this->assertSame(['france', ['source' => 'wikidata', 'ref' => 'Q746572#P17|P137']], [$french['scope'], $french['provenance']['scope']]);
        // Le métro reste écarté même attesté.
        $this->assertSame(WikidataMaterialMapper::SKIP_METRO, $this->mapper->map('Q746572', $foreign, ['Q1144784'], self::LABELS, [], [], [], null, $attestation));
    }

    public function test_entities_are_trimmed_to_useful_claims_without_deprecated_ones(): void
    {
        $snak = fn (string $id): array => ['snaktype' => 'value', 'datavalue' => ['type' => 'wikibase-entityid', 'value' => ['id' => $id]]];
        $trimmed = WikidataMaterialSource::trimEntity([
            'labels' => ['fr' => ['value' => 'X 73500'], 'de' => ['value' => 'ignoré']],
            'claims' => [
                'P176' => [
                    ['mainsnak' => $snak('Q309084'), 'rank' => 'normal', 'qualifiers' => ['P1092' => [[
                        'snaktype' => 'value', 'datavalue' => ['type' => 'quantity', 'value' => ['amount' => '+331', 'unit' => '1']],
                    ]]]],
                    ['mainsnak' => $snak('Q1'), 'rank' => 'deprecated'],
                ],
                'P9999' => [['mainsnak' => $snak('Q2'), 'rank' => 'normal']],
                'P730' => [['mainsnak' => ['snaktype' => 'novalue'], 'rank' => 'normal']],
            ],
        ]);

        $this->assertSame(['fr' => 'X 73500'], $trimmed['labels']);
        $this->assertSame([['v' => 'Q309084', 'q' => ['P1092' => [['amount' => 331.0, 'unit' => null]]], 'rank' => 'normal']], $trimmed['claims']['P176']);
        $this->assertArrayNotHasKey('P9999', $trimmed['claims']);
        $this->assertArrayNotHasKey('P730', $trimmed['claims'], 'pas de valeur');
    }

    public function test_a_series_without_p18_takes_its_infobox_image_then_a_named_category_file_with_a_free_licence(): void
    {
        $entity = $this->bb15000(['P18' => []]);
        $meta = fn (string $file, string $status = 'open_license', ?string $author = 'Cramos', string $mime = 'image/jpeg'): array => [
            'file_title' => 'File:'.$file, 'thumb_url' => 'https://upload.wikimedia.org/500px-x.jpg', 'display_url' => null,
            'source_url' => 'https://commons.wikimedia.org/wiki/File:'.$file, 'width' => 1000, 'height' => 750, 'author' => $author,
            'license' => 'CC BY-SA 4.0', 'license_url' => null, 'rights_status' => $status, 'mime' => $mime,
            'commercial_ok' => true, 'share_alike' => true, 'attribution_required' => true, 'attribution' => null,
        ];
        $categories = ['SNCF Class BB 15000' => ['Gare de Lyon vue générale.jpg', 'BB 15000 accident 1980.jpg', 'BB 15000 n° 15012 à Reims.jpg']];
        $images = [
            'BB 15000 infobox.jpg' => $meta('BB 15000 infobox.jpg'),
            'BB 15000 n° 15012 à Reims.jpg' => $meta('BB 15000 n° 15012 à Reims.jpg'),
            'Gare de Lyon vue générale.jpg' => $meta('Gare de Lyon vue générale.jpg'),
        ];

        // Infobox d'abord, avec sa provenance.
        $sheet = $this->mapper->map('Q746572', $entity, ['Q625151'], self::LABELS, [], $images, [], $this->infobox(['image' => 'Fichier:BB 15000 infobox.jpg']), null, $categories);
        $this->assertSame('File:BB 15000 infobox.jpg', $sheet['image']['file']);
        $this->assertSame('frwiki:BB 15000#infobox', $sheet['provenance']['image']['via']);

        // Infobox d'un article partagé, ou image par défaut : la catégorie, en sautant la vue de gare et l'accident.
        foreach ([$this->infobox(['image' => 'BB 15000 infobox.jpg'], shared: true), $this->infobox(['image' => 'Defaut.svg'])] as $infobox) {
            $sheet = $this->mapper->map('Q746572', $entity, ['Q625151'], self::LABELS, [], $images, [], $infobox, null, $categories);
            $this->assertSame('File:BB 15000 n° 15012 à Reims.jpg', $sheet['image']['file']);
            $this->assertSame('commons:Category:SNCF Class BB 15000', $sheet['provenance']['image']['via']);
        }

        // Licence libre sans auteur, droits inconnus, dessin vectoriel : pas d'image.
        foreach ([$meta('BB 15000 n° 15012 à Reims.jpg', author: null), $meta('BB 15000 n° 15012 à Reims.jpg', 'unknown'), $meta('BB 15000 n° 15012 à Reims.jpg', mime: 'image/svg+xml')] as $bad) {
            $sheet = $this->mapper->map('Q746572', $entity, ['Q625151'], self::LABELS, [], ['BB 15000 n° 15012 à Reims.jpg' => $bad], [], null, null, $categories);
            $this->assertNull($sheet['image']);
        }
        $this->assertTrue(WikidataMaterialMapper::isFreeImage($meta('x.jpg', 'public_domain', null)), 'domaine public : auteur facultatif');

        // Une image Wikidata (P18) passe avant tout repli.
        $this->assertSame([], WikidataMaterialMapper::imageCandidates($this->bb15000(), $this->infobox(['image' => 'BB 15000 infobox.jpg']), $categories));
    }

    /**
     * CC 80000 : Wikidata donne le retrait des prototypes 060 GA (1964) ; l'article de la série dit que la
     * CC 80001 reconstruite roule jusqu'en 1985 (database/data/material_date_corrections.php). La correction
     * ne vaut que tant que Wikidata donne la valeur qu'elle remplace.
     */
    public function test_a_service_date_contradicted_by_a_read_source_is_corrected_with_its_provenance(): void
    {
        $year = fn (string $y): array => ['v' => ['time' => "+{$y}-02-25T00:00:00Z", 'precision' => 11], 'q' => [], 'rank' => 'normal'];
        $entity = $this->bb15000(['P729' => [$year('1959')], 'P730' => [$year('1964')]]);

        $sheet = $this->mapper->map('Q2931172', $entity, ['Q625151'], self::LABELS, [], self::COMMONS);
        $this->assertSame([1959, 1985], [$sheet['in_service_from'], $sheet['in_service_to']]);
        $this->assertSame(1964, $sheet['provenance']['in_service_to']['replaces']);
        $this->assertStringContainsString('oldid=225162460', $sheet['provenance']['in_service_to']['ref']);
        $this->assertSame('Q2931172#P729', $sheet['provenance']['in_service_from']['ref'], 'la mise en service reste celle de Wikidata');

        $changed = $this->mapper->map('Q2931172', $this->bb15000(['P729' => [$year('1959')], 'P730' => [$year('1966')]]), ['Q625151'], self::LABELS, [], self::COMMONS);
        $this->assertSame(1966, $changed['in_service_to'], 'Wikidata a changé : la correction ne s\'applique plus');

        $other = $this->mapper->map('Q746572', $entity, ['Q625151'], self::LABELS, [], self::COMMONS);
        $this->assertSame(1964, $other['in_service_to'], 'une autre série n\'est pas touchée');
    }

    /**
     * Dates, nombre construit et constructeur que Wikidata ne donne pas : lus dans l'infobox de l'article (jamais celle d'un
     * article de famille), avec leur provenance ; une valeur de Wikidata n'est jamais remplacée.
     */
    public function test_values_missing_from_wikidata_are_read_from_the_article_infobox_with_their_provenance(): void
    {
        $entity = $this->bb15000(['P729' => [], 'P1092' => [], 'P176' => []]);
        $infobox = $this->infobox(['mise en service' => 'de 1963-1968', 'retrait' => '1993', 'nombre' => '80 locomotives', 'constructeur' => 'Brissonneau et Lotz']);

        $sheet = $this->mapper->map('Q746572', $entity, ['Q625151'], self::LABELS, [], [], [], $infobox);
        $this->assertSame([1963, 1993, 80, 'Brissonneau et Lotz'], [$sheet['in_service_from'], $sheet['in_service_to'], $sheet['units_built'], $sheet['builder']]);
        $this->assertSame(['source' => 'wikipedia', 'ref' => 'BB 15000#infobox:mise en service', 'revid' => 237800094, 'quote' => 'de 1963-1968', 'basis' => 'mise en service'], $sheet['provenance']['in_service_from']);
        $this->assertSame('BB 15000#infobox:retrait', $sheet['provenance']['in_service_to']['ref']);
        $this->assertSame('BB 15000#infobox:nombre', $sheet['provenance']['units_built']['ref']);
        $this->assertSame('BB 15000#infobox:constructeur', $sheet['provenance']['builder']['ref']);

        $shared = $this->mapper->map('Q746572', $entity, ['Q625151'], self::LABELS, [], [], [], $this->infobox(['mise en service' => '2014', 'nombre' => '558'], shared: true));
        $this->assertSame([null, null], [$shared['in_service_from'], $shared['units_built']], 'article de famille : ni dates ni effectif');

        $withWikidata = $this->mapper->map('Q746572', $this->bb15000(), ['Q625151'], self::LABELS, [], [], [], $infobox);
        $this->assertSame([1971, 65], [$withWikidata['in_service_from'], $withWikidata['units_built']], 'Wikidata passe avant l\'article');
        $this->assertSame('Q746572#P729', $withWikidata['provenance']['in_service_from']['ref']);
    }

    /** Relevé à la main d'une source citée (database/data/material_date_supplements.php) : avant l'infobox, après Wikidata. */
    public function test_a_hand_read_value_fills_a_missing_date_with_its_quote_and_revision(): void
    {
        $entity = $this->bb15000(['P729' => []]);

        // Q2876781 (BB 10001) : mise en service de la BB 10001 en 1953, alors que l'infobox donne 1951 pour la BB 8051.
        $sheet = $this->mapper->map('Q2876781', $entity, ['Q625151'], self::LABELS, [], [], [], $this->infobox(['période de service' => '1951 - 1964']));
        $this->assertSame(1953, $sheet['in_service_from']);
        $this->assertSame('BB 10001', $sheet['provenance']['in_service_from']['ref']);
        $this->assertSame(197296109, $sheet['provenance']['in_service_from']['revid']);
        $this->assertSame('BB 8051 : juin 1951 ; BB 10001 : 1953', $sheet['provenance']['in_service_from']['quote']);

        $other = $this->mapper->map('Q746572', $entity, ['Q625151'], self::LABELS, [], []);
        $this->assertNull($other['in_service_from'], 'une autre série n\'est pas touchée');
    }

    /**
     * Systèmes d'alimentation absents de Wikidata (Z 27500, Q822918, sans P930) : relevés à la main dans l'infobox de
     * l'article, avec leur citation. La série devient électrique pour le tracé des relations ; Wikidata passe avant.
     */
    public function test_hand_read_power_systems_fill_a_missing_electrification(): void
    {
        $sheet = $this->mapper->map('Q822918', $this->bb15000(['P930' => []]), ['Q625151'], self::LABELS, [], []);
        $this->assertSame(['Q21253457', 'Q106530439'], array_column($sheet['electrification'] ?? [], 'wikidata_id'));
        $this->assertSame('Z 27500', $sheet['provenance']['electrification']['ref']);
        $this->assertSame(241011837, $sheet['provenance']['electrification']['revid']);
        $this->assertTrue(LineMaterialLinker::isElectricOnly('automotrice', $sheet['electrification']));

        $withWikidata = $this->mapper->map('Q822918', $this->bb15000(), ['Q625151'], self::LABELS, [], []);
        $this->assertSame(['Q106530439'], array_column($withWikidata['electrification'] ?? [], 'wikidata_id'), 'Wikidata passe avant le relevé');
        $this->assertSame('Q822918#P930', $withWikidata['provenance']['electrification']['ref']);

        $other = $this->mapper->map('Q746572', $this->bb15000(['P930' => []]), ['Q625151'], self::LABELS, [], []);
        $this->assertNull($other['electrification'], 'une autre série n\'est pas touchée');
    }

    /** Les cinq autres séries bicourant que Wikidata laisse sans P930 (Z 20500, Z 20900, Z 21500, Z 22500, Z 24500) : même relevé. */
    public function test_hand_read_power_systems_fill_the_other_dual_voltage_series(): void
    {
        foreach (['Q2366763', 'Q2913447', 'Q849558', 'Q2628289', 'Q839113'] as $qid) {
            $sheet = $this->mapper->map($qid, $this->bb15000(['P930' => []]), ['Q625151'], self::LABELS, [], []);
            $this->assertSame(['Q21253457', 'Q106530439'], array_column($sheet['electrification'] ?? [], 'wikidata_id'), $qid);
            $this->assertSame('wikipedia', $sheet['provenance']['electrification']['source'], $qid);
            $this->assertTrue(LineMaterialLinker::isElectricOnly('automotrice', $sheet['electrification']), "{$qid} : série électrique");
        }
    }

    /** Valeur relevée dans l'article d'une autre édition de Wikipédia : la provenance garde la langue, pour le permalien. */
    public function test_a_value_read_in_another_language_edition_keeps_its_language_in_the_provenance(): void
    {
        $entity = $this->bb15000(['P729' => []]);

        // Q132346 (Série 18 SNCB) : six locomotives en service de 1973 à 1974, article anglais.
        $sheet = $this->mapper->map('Q132346', $entity, ['Q625151'], self::LABELS, [], []);
        $this->assertSame(1973, $sheet['in_service_from']);
        $this->assertSame('en', $sheet['provenance']['in_service_from']['lang']);
        $this->assertSame('Belgian Railways Class 18 (Alsthom)', $sheet['provenance']['in_service_from']['ref']);
        $this->assertSame('Six locomotives of this type entered service between 1973 and 1974.', $sheet['provenance']['in_service_from']['quote']);

        // Une valeur de l'édition française ne porte pas de langue (français par défaut).
        $fr = $this->mapper->map('Q2876781', $entity, ['Q625151'], self::LABELS, [], []);
        $this->assertArrayNotHasKey('lang', $fr['provenance']['in_service_from']);
    }

    /** Photo choisie après relecture (database/data/material_photo_choices.php) : avant l'infobox, licence revérifiée. */
    public function test_a_reviewed_photo_choice_comes_first_and_keeps_its_provenance(): void
    {
        $entity = $this->bb15000(['P18' => [], 'P373' => []]);
        $file = 'BB 75056 à Amiens - 17 avril 2010.jpg';
        $meta = ['file_title' => 'File:'.$file, 'thumb_url' => 'https://upload.wikimedia.org/500px-x.jpg', 'display_url' => null,
            'source_url' => 'https://commons.wikimedia.org/wiki/File:'.$file, 'width' => 1900, 'height' => 1066, 'author' => 'BB 22385',
            'license' => 'CC BY-SA 4.0', 'license_url' => null, 'rights_status' => 'open_license', 'mime' => 'image/jpeg',
            'commercial_ok' => true, 'share_alike' => true, 'attribution_required' => true, 'attribution' => null];
        $infobox = $this->infobox(['image' => 'Autre.jpg']);

        $this->assertSame([$file, 'commons:Category:SNCF Class BB 75000'], WikidataMaterialMapper::imageCandidates($entity, $infobox, [], null, 'Q432779')[0]);
        $sheet = $this->mapper->map('Q432779', $entity, ['Q625151'], self::LABELS, [], [$file => $meta, 'Autre.jpg' => $meta], [], $infobox);
        $this->assertSame('File:'.$file, $sheet['image']['file']);
        $this->assertSame('commons:Category:SNCF Class BB 75000', $sheet['provenance']['image']['via']);

        $sheet = $this->mapper->map('Q432779', $entity, ['Q625151'], self::LABELS, [], [$file => ['rights_status' => 'unknown'] + $meta], [], null);
        $this->assertNull($sheet['image'], 'licence non libre : pas d\'image');
    }

    /** Série que ni Wikidata ni l'article ne rangent : catégorie posée à la main (database/data/material_type_overrides.php), en dernier recours. */
    public function test_a_hand_set_type_applies_only_when_nothing_else_ranges_the_series(): void
    {
        $entity = $this->bb15000([]);

        $sheet = $this->mapper->map('Q2876837', $entity, [], self::LABELS, [], self::COMMONS);
        $this->assertIsArray($sheet);
        $this->assertSame('locomotive_diesel', $sheet['type']);
        $this->assertStringContainsString('oldid=1274723261', $sheet['provenance']['type']['ref']);

        $ranged = $this->mapper->map('Q2876837', $entity, ['Q625151'], self::LABELS, [], self::COMMONS);
        $this->assertSame('locomotive_electrique', $ranged['type'], 'Wikidata range la série : la ligne ne sert plus');

        $unnamed = $this->bb15000([]);
        $unnamed['labels'] = [];
        $unnamed['sitelinks'] = [];
        $named = $this->mapper->map('Q139678896', $unnamed, [], self::LABELS, [], self::COMMONS);
        $this->assertSame(['2D2 5546 à 5550', 'locomotive_electrique'], [$named['name'], $named['type']], 'sans libellé : le nom posé à la main');
        $this->assertSame(WikidataMaterialMapper::SKIP_NO_NAME, $this->mapper->map('Q2876837', $unnamed, [], self::LABELS, [], self::COMMONS));

        $this->assertSame(WikidataMaterialMapper::SKIP_NO_TYPE, $this->mapper->map('Q1', $entity, [], self::LABELS, [], self::COMMONS));
    }
}
