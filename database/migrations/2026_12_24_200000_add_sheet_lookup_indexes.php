<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Deux index pour des lectures faites à chaque affichage d'une fiche (mesures en production du 24/12/2026, storage/app/
 * reports/agents/jour-2412/perf-pages.md) :
 *
 *   - `lines (lower(name))` : autres noms d'une ligne portés par une autre fiche (LineSheet::historicalNames,
 *     `lower(name) IN (...)`), 6 à 8 ms de lecture de toute la table à chaque fiche de ligne ;
 *   - `media (mediable_type, mediable_id, depicted_year, id)` : premières images d'une fiche dans l'ordre de la galerie
 *     (PageMetadata::lineImages, MediaQuery::galleryOrder) ; le planificateur parcourait l'index des années de toute la
 *     table et écartait 3 700 médias (13 ms) au lieu de lire les quelques médias de la fiche, déjà dans l'ordre.
 *
 * Ajout seulement. CONCURRENTLY : la création ne bloque ni les lectures ni les écritures ; PostgreSQL l'interdit dans une
 * transaction, d'où `$withinTransaction = false`. Moins d'une seconde sur la base complète.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const INDEXES = [
        'lines_lower_name_index' => 'lines (lower(name))',
        'media_mediable_gallery_order_index' => 'media (mediable_type, mediable_id, depicted_year, id)',
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $index => $on) {
            DB::statement("CREATE INDEX CONCURRENTLY IF NOT EXISTS {$index} ON {$on}");
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEXES) as $index) {
            DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$index}");
        }
    }
};
