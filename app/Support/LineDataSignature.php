<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Signature des données d'une ligne, pour garder en cache des calculs géographiques coûteux (fiche de ligne)
 * sans jamais servir un résultat périmé.
 *
 * Pour chaque table lue, elle résume l'ensemble des versions de rangées visibles : leur adresse physique
 * (`ctid`) et la transaction qui les a écrites (`xmin`), deux colonnes système de PostgreSQL. Toute écriture
 * change cet ensemble, même faite en SQL brut sans toucher à `updated_at` (le moteur en fait beaucoup) et
 * même à l'intérieur d'une seule transaction : une mise à jour écrit une nouvelle version de la rangée à une
 * autre adresse, une suppression la retire, une insertion en ajoute une. Un VACUUM (gel, déplacement) peut
 * aussi la changer : il provoque seulement un recalcul de plus, jamais un résultat périmé.
 *
 * Coût : une lecture par index des rangées de la ligne, environ 15 à 25 ms pour les tronçons de Paris -
 * Marseille ou de la LGV Sud-Est (moins de 1 ms pour une ligne ordinaire), contre 50 à 330 ms pour les calculs
 * qu'elle protège.
 *
 * **Une lecture par page** (24/12/2026) : pendant une requête web de lecture (GET, HEAD), chaque partie n'est
 * lue qu'une fois, puis reprise par les calculs suivants de la même page (phases, gares, longueurs, chronique,
 * départements : la signature des tronçons de Paris - Marseille était relue trois à quatre fois, 60 à 80 ms).
 * Une page ne modifie pas les données qu'elle lit. La mémoire commence quand la route est trouvée et s'efface
 * quand la réponse est prête (AppServiceProvider) : rien ne passe d'une requête à l'autre, et un appel hors
 * requête web (commandes, file, tests appelant les services directement) relit toujours la base.
 */
final class LineDataSignature
{
    /**
     * Version du format des résultats gardés : à augmenter quand un calcul protégé change, pour que les
     * entrées écrites par l'ancien code ne soient plus lues.
     */
    public const FORMAT = 1;

    /** Résumé SQL des versions de rangées d'une table (nombre et empreinte de l'ensemble ordonné). */
    private const ROWS = "concat_ws(':', COUNT(*), md5(string_agg(ctid::text || xmin::text, ',' ORDER BY ctid)))";

    /**
     * Rangées résumées par chaque partie : la clause FROM ... WHERE, `?` désignant la ligne.
     *
     * @var array<string, string>
     */
    private const PARTS = [
        // Tronçons de la ligne (toutes ères).
        'segments' => 'line_segments WHERE line_id = ?',
        // Événements datés de la ligne.
        'events' => 'line_events WHERE line_id = ?',
        // La ligne elle-même.
        'line' => 'lines WHERE id = ?',
        // Catégories SNCF de la ligne (lues par Lgv::sql).
        'catlig' => 'sncf_line_catlig WHERE code_ligne = (SELECT code FROM lines WHERE id = ?)',
        // Liste des ères (la même pour toutes les lignes ; le `?` est ignoré).
        'eras' => 'eras WHERE ?::bigint IS NOT NULL',
        // Rattachements des gares à la ligne (PK, années de desserte, dates).
        'station_lines' => 'station_lines WHERE line_id = ?',
        // Gares rattachées à la ligne (nom, position, dates, provenance).
        'stations' => 'stations WHERE id IN (SELECT station_id FROM station_lines WHERE line_id = ?)',
        // État à chaque ère des gares rattachées à la ligne.
        'station_eras' => 'station_eras WHERE station_id IN (SELECT station_id FROM station_lines WHERE line_id = ?)',
        // Arrêts de la ligne à chaque ère.
        'line_stops' => 'line_stops WHERE line_id = ?',
    ];

    /**
     * Parties déjà lues pendant la requête web en cours (clé « partie:ligne »), null hors d'une requête web de
     * lecture.
     *
     * @var array<string, string>|null
     */
    private static ?array $memo = null;

    /** Tronçons de la ligne (toutes ères). */
    public static function segments(int $lineId): string
    {
        return self::FORMAT.':'.self::parts($lineId, ['segments'])['segments'];
    }

    /**
     * Tronçons et événements de la ligne, la ligne elle-même, ses catégories SNCF (`sncf_line_catlig`,
     * lues par Lgv::sql) et la liste des ères.
     */
    public static function segmentsEventsAndEras(int $lineId): string
    {
        return self::FORMAT.':'.md5(implode('|', self::parts($lineId, ['segments', 'events', 'line', 'catlig', 'eras'])));
    }

    /**
     * Signature de parties choisies (PARTS) des données d'une ligne, dans l'ordre donné.
     *
     * @param  non-empty-list<string>  $parts
     */
    public static function of(int $lineId, array $parts): string
    {
        return self::FORMAT.':'.md5(implode('|', $parts).'#'.implode('|', self::parts($lineId, $parts)));
    }

    /** Début d'une requête web de lecture : les parties lues seront reprises jusqu'à forget(). */
    public static function remember(): void
    {
        self::$memo = [];
    }

    /** Fin de la requête web (ou requête qui écrit) : plus rien n'est repris. */
    public static function forget(): void
    {
        self::$memo = null;
    }

    /**
     * Résumés des parties demandées, celles déjà lues pendant la requête reprises, les autres lues en une seule
     * requête SQL.
     *
     * @param  list<string>  $parts
     * @return array<string, string>
     */
    private static function parts(int $lineId, array $parts): array
    {
        $memo = self::$memo ?? [];
        $missing = array_values(array_filter($parts, fn (string $part): bool => ! isset($memo["{$part}:{$lineId}"])));
        if ($missing !== []) {
            $selects = array_map(function (string $part): string {
                $from = self::PARTS[$part] ?? throw new InvalidArgumentException("Partie de signature inconnue : {$part}");

                return '(SELECT '.self::ROWS." FROM {$from}) AS \"{$part}\"";
            }, $missing);
            $row = (array) DB::selectOne('SELECT '.implode(', ', $selects), array_fill(0, count($missing), $lineId));
            foreach ($missing as $part) {
                $memo["{$part}:{$lineId}"] = (string) ($row[$part] ?? '');
            }
            if (self::$memo !== null) {
                self::$memo = $memo;
            }
        }

        $out = [];
        foreach ($parts as $part) {
            $out[$part] = $memo["{$part}:{$lineId}"];
        }

        return $out;
    }
}
