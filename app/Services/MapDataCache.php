<?php

namespace App\Services;

use App\Enums\TileFields;
use App\Support\Lgv;
use App\Support\MapTiles;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Cache des données de la carte /maps qui ne changent qu'avec un recalcul : tuiles des tracés d'une ère,
 * tuiles de comparaison de deux ères, gares d'une ère (GeoJSON). Avec leurs en-têtes HTTP.
 *
 * Mesuré le 20/11/2026 (serveur de développement, rapport matin/carte-performance.md) : la tuile du zoom 4
 * qui couvre la France pèse 830 Ko et demande 1,4 s à PostgreSQL, les gares de l'ère actuelle 2,4 Mo et
 * 0,7 s. À chaque visite et à chaque changement d'époque, tout était recalculé.
 *
 * - **Serveur** : la réponse est gardée compressée (gzip) dans le cache (Valkey) pendant TTL, sous une clé
 *   qui contient la version des données qu'elle lit. Un recalcul change la version : les entrées
 *   périmées ne sont plus lues et expirent seules. Les tuiles ne sont gardées que jusqu'au zoom
 *   CACHED_MAX_ZOOM : plus fines, elles se calculent en moins de 100 ms et seraient trop nombreuses.
 * - **Une version par ère** (eraVersions(), depuis le 10/12/2026) : les tuiles d'une ère, ses gares et les
 *   tuiles de comparaison ne dépendent que des tracés et des recouvrements de CETTE ère, des colonnes des
 *   lignes que les tuiles lisent et des gares. Le recalcul quotidien de l'ère courante (2030), une fiche de
 *   ligne ou de gare modifiée ne périment plus le cache des 20 autres ères. La version globale (version())
 *   reste celle des réponses qui lisent tout (liste d'une emprise, « Qu'y avait-il ici ? », chiffres).
 * - **Navigateur** : ETag tiré de la version (le serveur répond 304 sans rien recalculer), corps envoyé
 *   compressé quand le client l'accepte. Cache-Control : un an, immuable, quand l'adresse porte la version
 *   actuelle des données de la ressource (`?v=`, donnée par la page /maps) ; un jour pour une autre
 *   version (page ouverte avant un recalcul) ; une minute sans version (clients de l'API).
 */
final class MapDataCache
{
    /** Zoom le plus fin dont les tuiles sont gardées en cache. */
    public const CACHED_MAX_ZOOM = 10;

    /** Durée de vie d'une entrée (s). */
    public const TTL = 6 * 3600;

    /** Durée de vie d'une entrée réchauffée (s) : un jour, pour couvrir la journée qui suit l'application du moteur. */
    public const WARM_TTL = 24 * 3600;

    /** Durée pendant laquelle la version des données est réutilisée sans être relue (s). */
    public const VERSION_TTL = 60;

    /**
     * Versions des ères : au-delà de VERSION_TTL et jusqu'à cette durée (s), la dernière version calculée sert
     * encore une fois et la relecture se fait après la réponse (Cache::flexible) ; aucune requête ne l'attend.
     * Au-delà (site sans visite depuis une heure), elle est relue avant de répondre.
     */
    public const ERA_VERSIONS_STALE_TTL = 3600;

    /** Cache-Control d'une adresse qui porte la version actuelle des données (`?v=`) : elle n'est plus jamais servie autrement. */
    public const CURRENT_MAX_AGE = 31_536_000;

    /** Cache-Control d'une adresse qui porte une autre version (page ouverte avant un recalcul). */
    public const VERSIONED_MAX_AGE = 86_400;

    /** Cache-Control d'une adresse sans version (clients de l'API). */
    public const PLAIN_MAX_AGE = 60;

    private const VERSION_KEY = 'map-data:version';

    private const ERA_VERSIONS_KEY = 'map-data:era-versions';

    /**
     * Colonnes de `lines` que lisent les tuiles des tracés, de comparaison et l'ordre de dessin (GeoExporter,
     * EraComparison, Lgv, TrackPriority) : leur contenu, et lui seul, entre dans la version des ères. Une
     * colonne lue par une tuile doit figurer ici (vérifié par MapDataCacheTest) ; `advocacy` n'y entre que
     * par son type de campagne, seul lu par les tuiles.
     */
    public const LINE_COLUMNS = ['id', 'slug', 'name', 'code', 'is_lgv', 'is_threatened', 'advocacy', 'network', 'max_speed_kmh', 'electrified', 'voltage_v'];

    /**
     * Version des données de la carte : dernières modifications des tracés, des recouvrements de voies
     * partagées, des lignes, des gares et de leur état par ère, et nombre de tracés (une suppression seule
     * ne change aucune date). Relue au plus une fois par VERSION_TTL.
     */
    public function version(): string
    {
        return Cache::remember(self::VERSION_KEY, self::VERSION_TTL, function (): string {
            $row = DB::selectOne(<<<'SQL'
                SELECT concat_ws('|',
                    (SELECT max(updated_at) FROM line_segments),
                    (SELECT count(*) FROM line_segments),
                    (SELECT max(updated_at) FROM line_segment_covers),
                    (SELECT max(updated_at) FROM lines),
                    (SELECT max(updated_at) FROM stations),
                    (SELECT max(updated_at) FROM station_eras)) AS v
            SQL);

            return substr(md5((string) ($row->v ?? '')), 0, 16);
        });
    }

    /**
     * Versions des données de chaque ère, par année : `tiles` pour les tuiles des tracés (et la comparaison),
     * `stations` pour le fichier des gares. Relues au plus une fois par VERSION_TTL, sans faire attendre la
     * requête (voir ERA_VERSIONS_STALE_TTL) ; une ère créée entre-temps est relue aussitôt (eraVersion()).
     *
     * @return array<int, array{tiles: string, stations: string}>
     */
    public function eraVersions(): array
    {
        /** @var array<int, array{tiles: string, stations: string}> $versions */
        $versions = Cache::flexible(self::ERA_VERSIONS_KEY, [self::VERSION_TTL, self::ERA_VERSIONS_STALE_TTL], fn (): array => $this->computeEraVersions());

        return $versions;
    }

    /**
     * Version de toutes les données que résument les versions des ères (tracés et recouvrements de chaque ère, colonnes
     * des lignes lues par la carte, lignes classées LGV, gares et leur état à chaque ère), en une empreinte courte :
     * clé des chiffres qui lisent tout le réseau sans recompter ses 406 000 tronçons à chaque visite (accueil,
     * compteurs de l'annuaire des lignes). Relue comme eraVersions(), sans faire attendre une page.
     */
    public function dataVersion(): string
    {
        $versions = $this->eraVersions();
        ksort($versions);

        return substr(md5(json_encode($versions, JSON_THROW_ON_ERROR)), 0, 16);
    }

    /** Relit tout de suite les versions des ères (réchauffage, fin de recalcul) et les renvoie. */
    public function refreshEraVersions(): array
    {
        Cache::forget(self::ERA_VERSIONS_KEY);

        return $this->eraVersions();
    }

    /** Version des tuiles des tracés de l'ère `$year`, null si l'ère n'existe pas. */
    public function eraVersion(int $year): ?string
    {
        return $this->versionOf($year)['tiles'] ?? null;
    }

    /** Version du fichier des gares de l'ère `$year`, null si l'ère n'existe pas. */
    public function stationsVersion(int $year): ?string
    {
        return $this->versionOf($year)['stations'] ?? null;
    }

    /**
     * Version des tuiles de comparaison de deux ères (dans l'ordre chronologique) : celles des deux ères,
     * jointes par un point, comme les écrit la carte (`?v=`).
     */
    public function compareVersion(int $from, int $to): ?string
    {
        $a = $this->eraVersion($from);
        $b = $this->eraVersion($to);

        return $a === null || $b === null ? null : "{$a}.{$b}";
    }

    /** Version des tuiles de toutes les ères empilées (vue « Toutes les époques ») : celle de toutes les ères. */
    public function stackVersion(): string
    {
        $versions = $this->eraVersions();
        ksort($versions);

        return substr(md5(implode('|', array_map(fn (int $year, array $v): string => "{$year}:{$v['tiles']}", array_keys($versions), $versions))), 0, 16);
    }

    /**
     * Versions d'une ère, relues si l'ère manque (créée depuis le dernier calcul) ; null si elle n'existe pas.
     *
     * @return array{tiles: string, stations: string}|null
     */
    private function versionOf(int $year): ?array
    {
        $versions = $this->eraVersions();
        if (! isset($versions[$year]) && DB::table('eras')->where('year', $year)->exists()) {
            $versions = $this->refreshEraVersions();
        }

        return $versions[$year] ?? null;
    }

    /**
     * Calcul des versions de toutes les ères en une requête : dernière modification et nombre des tracés et
     * des recouvrements de voies partagées de l'ère (index (era_id, updated_at) : lecture dans l'index seul),
     * de l'état des gares à l'ère, plus le contenu des colonnes des lignes lues par les tuiles (LINE_COLUMNS),
     * les lignes classées LGV par SNCF Réseau et les gares. Les formats des tuiles en font partie : une
     * géométrie ou une propriété changée dans le code change aussi l'adresse des tuiles.
     *
     * Environ 40 ms pour les 21 ères sur la base complète (400 000 tracés), mesuré le 10/12/2026.
     *
     * @return array<int, array{tiles: string, stations: string}>
     */
    private function computeEraVersions(): array
    {
        $rows = DB::select(<<<'SQL'
            SELECT e.year,
                concat_ws('|',
                    (SELECT max(s.updated_at) FROM line_segments s WHERE s.era_id = e.id),
                    (SELECT count(*) FROM line_segments s WHERE s.era_id = e.id),
                    (SELECT max(c.updated_at) FROM line_segment_covers c WHERE c.era_id = e.id),
                    (SELECT count(*) FROM line_segment_covers c WHERE c.era_id = e.id)) AS tracks,
                concat_ws('|',
                    (SELECT max(se.updated_at) FROM station_eras se WHERE se.era_id = e.id),
                    (SELECT count(*) FROM station_eras se WHERE se.era_id = e.id)) AS station_eras
            FROM eras e
        SQL);
        $shared = DB::selectOne(<<<'SQL'
            SELECT
                (SELECT md5(string_agg(concat_ws('|', l.id, l.slug, l.name, l.code, l.is_lgv, l.is_threatened,
                        l.advocacy->>'kind', l.network, l.max_speed_kmh, l.electrified, l.voltage_v), ',' ORDER BY l.id))
                 FROM lines l) AS lines,
                (SELECT md5(string_agg(DISTINCT c.code_ligne, ',')) FROM sncf_line_catlig c WHERE c.catlig ILIKE ?) AS lgv,
                (SELECT concat_ws('|', max(updated_at), count(*)) FROM stations) AS stations
        SQL, [Lgv::CATLIG_PATTERN]);

        $formats = MapTiles::FORMAT.'|'.TileFields::MAP_FORMAT;
        $versions = [];
        foreach ($rows as $row) {
            $tiles = substr(md5("{$formats}|{$row->tracks}|{$shared?->lines}|{$shared?->lgv}"), 0, 16);
            $versions[(int) $row->year] = [
                'tiles' => $tiles,
                'stations' => substr(md5("{$tiles}|{$row->station_eras}|{$shared?->stations}"), 0, 16),
            ];
        }

        return $versions;
    }

    /**
     * Réponse d'une tuile MVT. `$key` désigne la tuile (couche, ères, z/x/y) ; `$compute` la calcule.
     *
     * `$version` : version des données que lit la tuile (eraVersion(), compareVersion()) ; à défaut, la
     * version globale.
     *
     * @param  Closure(): string  $compute
     */
    public function tile(Request $request, string $key, int $z, Closure $compute, ?string $version = null): Response
    {
        return $this->respond($request, "tile:{$key}", $z <= self::CACHED_MAX_ZOOM, $compute, [
            'Content-Type' => 'application/x-protobuf',
            'Access-Control-Allow-Origin' => '*',
        ], $version ?? $this->version());
    }

    /**
     * Remplit le cache d'une tuile sans requête HTTP (réchauffage, vff:warm-tiles), sous la même clé que
     * tile(). Renvoie null si l'entrée existe déjà (sauf `$refresh`), sinon sa taille en octets (gzip).
     *
     * `$version` : celle que la route donnerait à cette tuile (eraVersion()).
     *
     * @param  Closure(): string  $compute
     */
    public function warmTile(string $key, Closure $compute, bool $refresh = false, ?string $version = null): ?int
    {
        $cacheKey = 'map-data:'.($version ?? $this->version()).":tile:{$key}";
        if (! $refresh && Cache::has($cacheKey)) {
            return null;
        }
        $packed = self::pack($compute());
        Cache::put($cacheKey, $packed, self::WARM_TTL);

        return strlen($packed);
    }

    /** Une tuile de cette clé est-elle déjà gardée (pour le dry-run du réchauffage) ? */
    public function hasTile(string $key, ?string $version = null): bool
    {
        return Cache::has('map-data:'.($version ?? $this->version()).":tile:{$key}");
    }

    /**
     * Réponse JSON (GeoJSON des gares d'une ère). `$compute` renvoie le tableau à encoder ; `$version` est la
     * version des données lues (stationsVersion()), la version globale à défaut.
     *
     * @param  Closure(): array<string, mixed>  $compute
     */
    public function json(Request $request, string $key, Closure $compute, ?string $version = null): Response
    {
        return $this->respond(
            $request,
            "json:{$key}",
            true,
            fn (): string => json_encode($compute(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            ['Content-Type' => 'application/json'],
            $version ?? $this->version(),
        );
    }

    /**
     * @param  Closure(): string  $compute
     * @param  array<string, string>  $headers
     */
    private function respond(Request $request, string $key, bool $store, Closure $compute, array $headers, string $version): Response
    {
        $gzip = str_contains(strtolower((string) $request->header('Accept-Encoding', '')), 'gzip');

        $response = new Response('', 200, $headers + [
            'Cache-Control' => self::cacheControl($request->query('v'), $version),
            'Vary' => 'Accept-Encoding',
        ]);
        // Le corps compressé et le corps brut ne sont pas les mêmes octets : deux ETag.
        $response->setEtag(substr(md5("{$key}|{$version}"), 0, 20).($gzip ? '-gz' : ''));
        if ($response->isNotModified($request)) {
            return $response;
        }

        $packed = $store
            ? Cache::remember("map-data:{$version}:{$key}", self::TTL, fn (): string => self::pack($compute()))
            : self::pack($compute());

        if ($packed === '') {
            return $response->setContent('');
        }
        if ($gzip) {
            $response->headers->set('Content-Encoding', 'gzip');

            return $response->setContent($packed);
        }

        return $response->setContent((string) gzdecode($packed));
    }

    /**
     * Cache-Control d'une réponse dont les données ont la version `$version`, demandée avec `?v=$asked` : un an et
     * immuable si l'adresse porte cette version (elle ne servira jamais d'autres données, une nouvelle version
     * change l'adresse), un jour pour une autre version, une minute sans version.
     */
    public static function cacheControl(mixed $asked, string $version): string
    {
        if ($asked === $version) {
            return 'public, max-age='.self::CURRENT_MAX_AGE.', immutable';
        }

        return 'public, max-age='.($asked === null ? self::PLAIN_MAX_AGE : self::VERSIONED_MAX_AGE);
    }

    /** Corps compressé (gzip), ou chaîne vide pour une réponse vide (tuile sans tracé). */
    private static function pack(string $body): string
    {
        return $body === '' ? '' : (string) gzencode($body, 6);
    }
}
