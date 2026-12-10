<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Index (era_id, updated_at) sur `line_segments`, `line_segment_covers` et `station_eras`, pour la version des
 * données de chaque ère (App\Services\MapDataCache::eraVersions) : dernière modification et nombre de lignes de
 * l'ère lus dans l'index seul. Mesuré le 10/12/2026 sur une copie de la base (400 000 tracés, 21 ères) : 40 ms
 * pour les 21 ères avec ces index, contre 0,7 à 3 s sans eux (relecture des pages de la table, base chargée).
 *
 * CONCURRENTLY : la création ne bloque ni les lectures ni une reconstruction en cours. PostgreSQL l'interdit
 * dans une transaction, d'où `$withinTransaction = false`. Quelques secondes sur la base complète.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const INDEXES = [
        'line_segments' => 'line_segments_era_id_updated_at_index',
        'line_segment_covers' => 'line_segment_covers_era_id_updated_at_index',
        'station_eras' => 'station_eras_era_id_updated_at_index',
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $index) {
            DB::statement("CREATE INDEX CONCURRENTLY IF NOT EXISTS {$index} ON {$table} (era_id, updated_at)");
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $index) {
            DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$index}");
        }
    }
};
