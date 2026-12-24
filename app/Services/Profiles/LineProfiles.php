<?php

namespace App\Services\Profiles;

use App\Models\Line;
use App\Models\LineProfile;
use App\Services\Api\Provenance;
use App\Services\TraceExport\LineTraceExport;
use Illuminate\Support\Facades\DB;

/**
 * Lecture des profils en long déjà calculés (tables `line_profiles` et `line_profile_points`) :
 * section « Profil en long »
 * de la fiche ligne, `GET /api/v1/lines/{line}/profile`, champ GraphQL `Line.profile` et outil
 * MCP `line-profile`. Aucune requête vers l'IGN ici : un profil absent reste absent tant que
 * vff:compute-line-profiles ne l'a pas calculé.
 */
final readonly class LineProfiles
{
    /**
     * Points du profil passés à la fiche ligne : environ un par pixel et demi de la courbe à
     * 1 280 px, au lieu de 2 500 au plus (le profil complet reste dans l'API).
     */
    public const SHEET_MAX_POINTS = 600;

    public function __construct(private Provenance $provenance, private LineTraceExport $rights) {}

    public function find(Line $line): ?LineProfile
    {
        return LineProfile::query()->with(['era:id,year', 'line:id,slug'])->where('line_id', $line->id)->first();
    }

    /**
     * Pourquoi la ligne n'a pas de profil (section « Profil en long » de la fiche, erreur 404 de
     * l'API, outil MCP) : null quand elle en a un. Mêmes règles que LineProfileBuilder::compute(),
     * sans appeler l'IGN : `no_trace` (ni tracé de référence ni tronçon hors voies
     * de service), `outside_france` (aucun point du tracé, pris tous les 100 m comme le profil, dans
     * une commune française : ni la BD TOPO ni le RGE ALTI n'y donnent d'altitude), `not_computed`
     * (calcul possible, pas encore fait).
     *
     * Une ligne qui a son profil est reconnue d'abord, par une lecture indexée : la requête des raisons découpait sinon
     * tout son tracé tous les 100 m et cherchait la commune de chaque point, pour rien (200 ms à chaque chargement de
     * la fiche de Paris - Marseille en production le 24/12/2026).
     *
     * @return array{reason: 'no_trace'|'outside_france'|'not_computed'}|null
     */
    public function unavailable(Line $line): ?array
    {
        if (DB::table('line_profiles')->where('line_id', $line->id)->exists()) {
            return null;
        }
        $row = DB::selectOne(
            <<<'SQL'
            WITH parts AS (
                SELECT (ST_Dump(geom)).geom AS g FROM line_reference_parts WHERE line_id = :a
                UNION ALL
                SELECT geom FROM line_segments
                WHERE line_id = :b AND status <> 'service_track'
                  AND NOT EXISTS (SELECT 1 FROM line_reference_parts WHERE line_id = :c)
            )
            SELECT EXISTS (SELECT 1 FROM parts) AS has_trace,
                   EXISTS (
                       SELECT 1 FROM parts p
                       CROSS JOIN LATERAL (
                           SELECT (ST_DumpPoints(ST_LineInterpolatePoints(
                               p.g, LEAST(1.0, 100.0 / GREATEST(ST_Length(p.g::geography), 100.0)), true))).geom AS pt
                       ) s
                       WHERE EXISTS (SELECT 1 FROM commune_contours c WHERE ST_Intersects(c.geom, s.pt))
                   ) AS in_france
            SQL,
            ['a' => $line->id, 'b' => $line->id, 'c' => $line->id],
        );

        return match (true) {
            ! $row->has_trace => ['reason' => 'no_trace'],
            ! $row->in_france => ['reason' => 'outside_france'],
            default => ['reason' => 'not_computed'],
        };
    }

    /**
     * Méthode des dénivelés cumulés, rendue avec chaque profil : hystérésis (une variation de moins
     * de `threshold_m` n'est pas comptée), après une moyenne glissante de `terrain_smoothing_m`
     * appliquée aux seules altitudes du terrain (ProfileStats::TERRAIN_SMOOTHING_M).
     *
     * @return array{method: string, threshold_m: float, terrain_smoothing_m: float}
     */
    public static function climbMethod(): array
    {
        return [
            'method' => 'hysteresis',
            'threshold_m' => ProfileStats::CLIMB_THRESHOLD_M,
            'terrain_smoothing_m' => ProfileStats::TERRAIN_SMOOTHING_M,
        ];
    }

    /**
     * Profil complet, même forme pour la fiche, l'API REST et l'outil MCP.
     *
     * @return array{
     *     basis: string, era_year: int|null, step_m: int, length_m: int, trace_length_m: int, covered_m: int|null, off_path_m: int|null, pk_anchors: int,
     *     summary: array{min_altitude_m: float, max_altitude_m: float, ascent_m: float, descent_m: float,
     *         max_grade_permil: float|null, max_grade_from_m: int|null, max_grade_to_m: int|null, max_grade_direction: string|null,
     *         max_grade_withheld: string|null,
     *         climb_method: array{method: string, threshold_m: float, terrain_smoothing_m: float}},
     *     rack: array{system: string, extent: string|null, max_grade_permil: int, braking_only: bool,
     *         source: array{provider: string, title: string, url: string, license: string}}|null,
     *     sourced_grade: array{max_grade_permil: float, covered_share: float|null, source: array{provider: string, title: string, url: string, license: string, attribution: string}}|null,
     *     sourced_grade_compared: array{max_grade_permil: float, covered_share: float|null, difference_permil: float, source: array{provider: string, title: string, url: string, license: string, attribution: string}}|null,
     *     points: list<array{0: int, 1: float|null, 2: int|null}>,
     *     structures: list<array{from_m: int, to_m: int, kind: string}>,
     *     altitude_sources: array{bdtopo: int, rge_alti: int, rge_track: int, interpolated: int, missing: int},
     *     gaps: list<array{from_m: int, to_m: int}>,
     *     branches: list<array{from_m: int, to_m: int}>,
     *     trace_holes: array{count: int, length_m: int, share: float|null, ranges: list<array{from_m: int, to_m: int}>},
     *     terrain_ranges: list<array{from_m: int, to_m: int}>,
     *     track_estimate_ranges: list<array{from_m: int, to_m: int}>,
     *     track_estimate: array{method: string, calibrated_on: string, reference: string, step_m: int,
     *         accuracy: list<array{trace_offset_m: int, points: int, median_m: float, p90_m: float, p99_m: float,
     *             under_1m_share: float, under_2m_share: float, grade_1km_p90_permil: float, grade_1km_within_1_permil_share: float}>,
     *         bridges: array{points: int, median_m: float, p90_m: float}}|null,
     *     stations: list<array{slug: string, name: string, distance_m: int, altitude_m: float|null, pk_m: int|null, status?: string, offset_m?: int}>,
     *     computed_at: string,
     *     provenance: array{provider: ?string, name: ?string, license: ?string, license_status: ?string}
     * }|null
     */
    public function forLine(Line $line, ?int $maxPoints = null): ?array
    {
        $profile = $this->find($line);

        return $profile === null ? null : $this->present($profile, $maxPoints);
    }

    /**
     * @return array{
     *     basis: string, era_year: int|null, step_m: int, length_m: int, trace_length_m: int, covered_m: int|null, off_path_m: int|null, pk_anchors: int,
     *     summary: array{min_altitude_m: float, max_altitude_m: float, ascent_m: float, descent_m: float,
     *         max_grade_permil: float|null, max_grade_from_m: int|null, max_grade_to_m: int|null, max_grade_direction: string|null,
     *         max_grade_withheld: string|null,
     *         climb_method: array{method: string, threshold_m: float, terrain_smoothing_m: float}},
     *     rack: array{system: string, extent: string|null, max_grade_permil: int, braking_only: bool,
     *         source: array{provider: string, title: string, url: string, license: string}}|null,
     *     sourced_grade: array{max_grade_permil: float, covered_share: float|null, source: array{provider: string, title: string, url: string, license: string, attribution: string}}|null,
     *     sourced_grade_compared: array{max_grade_permil: float, covered_share: float|null, difference_permil: float, source: array{provider: string, title: string, url: string, license: string, attribution: string}}|null,
     *     points: list<array{0: int, 1: float|null, 2: int|null}>,
     *     structures: list<array{from_m: int, to_m: int, kind: string}>,
     *     altitude_sources: array{bdtopo: int, rge_alti: int, rge_track: int, interpolated: int, missing: int},
     *     gaps: list<array{from_m: int, to_m: int}>,
     *     branches: list<array{from_m: int, to_m: int}>,
     *     trace_holes: array{count: int, length_m: int, share: float|null, ranges: list<array{from_m: int, to_m: int}>},
     *     terrain_ranges: list<array{from_m: int, to_m: int}>,
     *     track_estimate_ranges: list<array{from_m: int, to_m: int}>,
     *     track_estimate: array{method: string, calibrated_on: string, reference: string, step_m: int,
     *         accuracy: list<array{trace_offset_m: int, points: int, median_m: float, p90_m: float, p99_m: float,
     *             under_1m_share: float, under_2m_share: float, grade_1km_p90_permil: float, grade_1km_within_1_permil_share: float}>,
     *         bridges: array{points: int, median_m: float, p90_m: float}}|null,
     *     stations: list<array{slug: string, name: string, distance_m: int, altitude_m: float|null, pk_m: int|null, status?: string, offset_m?: int}>,
     *     computed_at: string,
     *     provenance: array{provider: ?string, name: ?string, license: ?string, license_status: ?string}
     * }
     */
    public function present(LineProfile $profile, ?int $maxPoints = null): array
    {
        $points = self::compactPoints($profile);
        // Profils calculés sans l'estimation de la voie : `rge_track` vaut 0, même forme partout.
        // Profil enregistré à la main (essais, imports) : une origine absente compte pour 0.
        /** @var array<string, int> $stored */
        $stored = $profile->altitude_sources;
        $sources = [
            'bdtopo' => $stored['bdtopo'] ?? 0,
            'rge_alti' => $stored['rge_alti'] ?? 0,
            TrackFromTerrain::SOURCE => $stored[TrackFromTerrain::SOURCE] ?? 0,
            'interpolated' => $stored['interpolated'] ?? 0,
            'missing' => $stored['missing'] ?? 0,
        ];

        return [
            'basis' => $profile->era_id === null ? 'reference' : 'era',
            'era_year' => $profile->era === null ? null : (int) $profile->era->year,
            'step_m' => $profile->step_m,
            'length_m' => $profile->length_m,
            'trace_length_m' => $profile->trace_length_m,
            'covered_m' => $profile->covered_m,
            'off_path_m' => $profile->off_path_m,
            'pk_anchors' => $profile->pk_anchors,
            'summary' => [
                'min_altitude_m' => $profile->min_altitude_m,
                'max_altitude_m' => $profile->max_altitude_m,
                'ascent_m' => $profile->ascent_m,
                'descent_m' => $profile->descent_m,
                'max_grade_permil' => $profile->max_grade_permil,
                'max_grade_from_m' => $profile->max_grade_from_m,
                'max_grade_to_m' => $profile->max_grade_to_m,
                'max_grade_direction' => $profile->max_grade_direction,
                'max_grade_withheld' => $profile->max_grade_withheld,
                'climb_method' => self::climbMethod(),
            ],
            'rack' => RackRailways::present($profile->line->slug),
            // Déclivité d'une source écrite, seulement quand la mesure n'est pas publiée (SourcedGrades).
            'sourced_grade' => SourcedGrades::present($profile->line->slug, $profile->max_grade_withheld),
            // Mesure publiée : la source est donnée à côté, avec l'écart, jamais à la place.
            'sourced_grade_compared' => SourcedGrades::compare($profile->line->slug, $profile->max_grade_permil, $profile->max_grade_withheld),
            'points' => $maxPoints === null ? $points : self::downsample($points, $maxPoints, $profile->gaps),
            'structures' => $profile->structures,
            'altitude_sources' => $sources,
            'gaps' => $profile->gaps,
            'branches' => $profile->branches ?? [],
            // Vrais manques du tracé de référence (trous des embranchements exclus) : nombre, longueur, part.
            'trace_holes' => ProfileContinuity::summary($profile->gaps, $profile->branches ?? [], $profile->covered_m),
            'terrain_ranges' => $this->terrainRanges($profile),
            'track_estimate_ranges' => $sources[TrackFromTerrain::SOURCE] > 0 ? $this->terrainRanges($profile, TrackFromTerrain::SOURCE) : [],
            // Méthode et erreur mesurée de l'altitude de la voie estimée, quand le profil en a.
            'track_estimate' => $sources[TrackFromTerrain::SOURCE] > 0 ? TrackFromTerrain::method() : null,
            'stations' => $profile->stations,
            'computed_at' => $profile->computed_at->toIso8601String(),
            'provenance' => $this->provenance->for('line_profiles', $profile->source),
        ];
    }

    /**
     * Profil allégé à `$max` points AU PLUS, ordre du parcours conservé. Points gardés d'abord :
     * les deux bouts, le point le plus bas, le plus haut, les deux bords de chaque lacune du
     * parcours et de chaque série sans altitude (les extrêmes et les trous restent visibles) ; le
     * reste du budget va à des points régulièrement espacés. Si ces points obligés dépassent le
     * budget, ils sont pris dans cet ordre de priorité jusqu'à `$max`.
     *
     * @template P of array{0: int, 1: float|null}
     *
     * @param  list<P>  $points
     * @param  list<array{from_m: int, to_m: int}>  $gaps  lacunes du parcours (`line_profiles.gaps`)
     * @return list<P>
     */
    public static function downsample(array $points, int $max, array $gaps = []): array
    {
        $n = count($points);
        if ($n <= $max) {
            return $points;
        }
        if ($max <= 0) {
            return [];
        }

        $min = null;
        $top = null;
        $holeEdges = [];
        foreach ($points as $i => [, $z]) {
            if ($z !== null) {
                $min = $min === null || $z < $points[$min][1] ? $i : $min;
                $top = $top === null || $z > $points[$top][1] ? $i : $top;
            }
            if ($i > 0 && ($z === null) !== ($points[$i - 1][1] === null)) {
                array_push($holeEdges, $i - 1, $i);
            }
        }
        $gapEdges = [];
        $pieces = ProfileStats::pieces($points, array_map(fn (array $g): array => [(float) $g['from_m'], (float) $g['to_m']], $gaps));
        for ($k = 1, $c = count($pieces); $k < $c; $k++) {
            array_push($gapEdges, $pieces[$k - 1][1], $pieces[$k][0]);
        }

        // Points obligés, par ordre de priorité, dans la limite du budget.
        $keep = [];
        foreach ([0, $n - 1, $min, $top, ...$gapEdges, ...$holeEdges] as $i) {
            if ($i !== null && count($keep) < $max) {
                $keep[$i] = true;
            }
        }
        // Reste du budget : points régulièrement espacés entre les deux bouts (un point qui tombe
        // sur un point déjà gardé n'en ajoute pas : le total reste sous `$max`).
        $free = $max - count($keep);
        for ($k = 1; $k <= $free; $k++) {
            $keep[(int) round($k * ($n - 1) / ($free + 1))] = true;
        }
        ksort($keep);

        return array_map(fn (int $i): array => $points[$i], array_keys($keep));
    }

    /**
     * Points du profil sous leur forme compacte [distance_m, altitude_m|null, pk_m|null].
     *
     * @return list<array{0: int, 1: float|null, 2: int|null}>
     */
    public static function compactPoints(LineProfile $profile): array
    {
        return array_map(fn (object $r): array => [
            (int) $r->distance_m,
            $r->altitude_m === null ? null : (float) $r->altitude_m,
            $r->pk_m === null ? null : (int) $r->pk_m,
        ], DB::select(
            'SELECT distance_m, altitude_m, pk_m FROM line_profile_points WHERE line_profile_id = ? ORDER BY seq',
            [$profile->id],
        ));
    }

    /**
     * Parties du parcours dont l'altitude vient du terrain (RGE ALTI) et non de la voie : suites de
     * points consécutifs `rge_alti` dans le même morceau, en distances. Avec `$source` =
     * `rge_track` : parties à l'altitude de la voie estimée d'après le terrain.
     *
     * @return list<array{from_m: int, to_m: int}>
     */
    public function terrainRanges(LineProfile $profile, string $source = 'rge_alti'): array
    {
        $rows = DB::select(
            'SELECT distance_m, source, piece FROM line_profile_points WHERE line_profile_id = ? ORDER BY seq',
            [$profile->id],
        );
        $ranges = [];
        $open = null;
        $prev = null;
        foreach ($rows as $r) {
            $terrain = $r->source === $source;
            if ($open !== null && (! $terrain || $r->piece !== $prev->piece)) {
                $ranges[] = ['from_m' => $open, 'to_m' => (int) $prev->distance_m];
                $open = null;
            }
            if ($terrain && $open === null) {
                $open = (int) $r->distance_m;
            }
            $prev = $r;
        }
        if ($open !== null && $prev !== null) {
            $ranges[] = ['from_m' => $open, 'to_m' => (int) $prev->distance_m];
        }

        return $ranges;
    }

    /**
     * Points détaillés du référentiel d'altitude (API `GET /api/v1/lines/{line}/profile/points`,
     * GraphQL `LineProfile.samples`) : distance, PK estimé, altitude, provenance, interpolation,
     * ouvrage, morceau, embranchement et position (retenue, `lat` et `lng` nuls, quand le tracé sous
     * le point vient d'une source non redistribuable : règle de LineTraceExport, motif dans
     * `position_withheld`), filtrés sur un intervalle de PK (bornes incluses) puis allégés
     * à `$max` points au plus (même règle que downsample : bouts, extrêmes et bords des trous gardés).
     *
     * @return list<array{seq: int, distance_m: int, pk_m: int|null, altitude_m: float|null, source: string|null,
     *     interpolated: bool, structure: string|null, piece: int, branch: int|null, lat: float|null, lng: float|null,
     *     position_withheld: string|null}>
     */
    public function detailedPoints(LineProfile $profile, ?int $pkFrom = null, ?int $pkTo = null, ?int $max = null): array
    {
        $rows = DB::select(
            'SELECT seq, distance_m, pk_m, altitude_m, source, interpolated, structure, piece, branch, trace_source,
                    ST_Y(geom) AS lat, ST_X(geom) AS lng
             FROM line_profile_points
             WHERE line_profile_id = ? AND (?::int IS NULL OR pk_m >= ?) AND (?::int IS NULL OR pk_m <= ?)
             ORDER BY seq',
            [$profile->id, $pkFrom, $pkFrom, $pkTo, $pkTo],
        );
        $points = array_map(fn (object $r): array => [
            'seq' => (int) $r->seq,
            'distance_m' => (int) $r->distance_m,
            'pk_m' => $r->pk_m === null ? null : (int) $r->pk_m,
            'altitude_m' => $r->altitude_m === null ? null : (float) $r->altitude_m,
            'source' => $r->source,
            'interpolated' => (bool) $r->interpolated,
            'structure' => $r->structure,
            'piece' => (int) $r->piece,
            'branch' => $r->branch === null ? null : (int) $r->branch,
            ...$this->position($r),
        ], $rows);
        if ($max === null || count($points) <= $max) {
            return $points;
        }
        $kept = self::downsample(array_map(fn (array $p): array => [$p['distance_m'], $p['altitude_m'], $p['seq']], $points), $max, $profile->gaps);
        $bySeq = array_column($points, null, 'seq');

        return array_map(fn (array $k): array => $bySeq[$k[2]], $kept);
    }

    /**
     * Altitude du référentiel à un PK : interpolée entre les deux points qui l'encadrent dans le
     * même morceau (position retenue, motif dans `position_withheld`, si le tracé de l'un des deux
     * points n'est pas redistribuable) ; `interpolated` vrai si l'un des deux l'est, `sources` = provenance de leurs mesures. Null hors du profil, dans un trou ou sans PK estimé (ligne sans gare de calage).
     *
     * @return array{pk_m: int, altitude_m: float, distance_m: int, interpolated: bool, sources: list<string>,
     *     structure: string|null, lat: float|null, lng: float|null, position_withheld: string|null}|null
     */
    public function altitudeAtPk(LineProfile $profile, int $pk): ?array
    {
        $below = DB::selectOne(
            'SELECT seq, distance_m, pk_m, altitude_m, source, interpolated, structure, piece, trace_source, ST_Y(geom) AS lat, ST_X(geom) AS lng
             FROM line_profile_points WHERE line_profile_id = ? AND pk_m <= ? ORDER BY pk_m DESC, seq DESC LIMIT 1',
            [$profile->id, $pk],
        );
        $above = DB::selectOne(
            'SELECT seq, distance_m, pk_m, altitude_m, source, interpolated, structure, piece, trace_source, ST_Y(geom) AS lat, ST_X(geom) AS lng
             FROM line_profile_points WHERE line_profile_id = ? AND pk_m >= ? ORDER BY pk_m, seq LIMIT 1',
            [$profile->id, $pk],
        );
        if ($below === null || $above === null || $below->altitude_m === null || $above->altitude_m === null
            || $below->piece !== $above->piece || $below->lat === null || $above->lat === null) {
            return null;
        }
        $span = (int) $above->pk_m - (int) $below->pk_m;
        $t = $span > 0 ? ($pk - (int) $below->pk_m) / $span : 0.0;
        $lerp = fn (float $a, float $b): float => $a + $t * ($b - $a);
        $sources = array_values(array_unique(array_filter([$below->source, $above->source])));
        $withheld = $this->rights->withheldReasonForSources([$below->trace_source, $above->trace_source]);

        return [
            'pk_m' => $pk,
            'altitude_m' => round($lerp((float) $below->altitude_m, (float) $above->altitude_m), 1),
            'distance_m' => (int) round($lerp((float) $below->distance_m, (float) $above->distance_m)),
            'interpolated' => (bool) $below->interpolated || (bool) $above->interpolated,
            'sources' => $sources,
            'structure' => $below->structure ?? $above->structure,
            'lat' => $withheld === null ? round($lerp((float) $below->lat, (float) $above->lat), 6) : null,
            'lng' => $withheld === null ? round($lerp((float) $below->lng, (float) $above->lng), 6) : null,
            'position_withheld' => $withheld,
        ];
    }

    /**
     * Position d'un point pour l'API : nulle, avec le motif (`licence_not_open`, `unknown_source`),
     * quand le tracé sous le point vient d'une source non redistribuable (règle de LineTraceExport,
     * `API_WITHHOLD_UNLICENSED_GEOMETRY`). Distance, PK et altitude restent donnés.
     *
     * @return array{lat: float|null, lng: float|null, position_withheld: string|null}
     */
    private function position(object $row): array
    {
        $withheld = $this->rights->withheldReasonForSources([$row->trace_source]);
        if ($withheld !== null || $row->lat === null) {
            return ['lat' => null, 'lng' => null, 'position_withheld' => $withheld];
        }

        return ['lat' => round((float) $row->lat, 6), 'lng' => round((float) $row->lng, 6), 'position_withheld' => null];
    }
}
