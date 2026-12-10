<?php

namespace App\Support;

/**
 * Valeurs de fiche (dates de service, nombre construit, constructeur, systèmes d'alimentation) lues à la main dans une source
 * citée, pour les séries que ni Wikidata ni l'infobox de leur article ne renseignent (database/data/material_date_supplements.php),
 * par élément Wikidata. Appliquées par WikidataMaterialMapper seulement quand Wikidata ne donne pas la valeur. Lues une fois par
 * processus.
 *
 * @phpstan-type Supplement array{material: string, field: string, value: int|string|list<array{label: string, wikidata_id: string}>, basis: string, source: string, revid: int|null, quote: string, lang?: string}
 */
final class MaterialDateSupplements
{
    /** @var array<string, array<string, Supplement>>|null */
    private static ?array $rows = null;

    /**
     * @return Supplement|null
     */
    public static function for(string $qid, string $field): ?array
    {
        if (self::$rows === null) {
            self::$rows = [];
            /** @var list<Supplement> $data */
            $data = require database_path('data/material_date_supplements.php');
            foreach ($data as $row) {
                self::$rows[$row['material']][$row['field']] = $row;
            }
        }

        return self::$rows[$qid][$field] ?? null;
    }
}
