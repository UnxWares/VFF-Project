<?php

namespace App\Mcp\Support;

use App\Support\SourceRights;

/**
 * Sources dont l'usage est réservé à VFF, sans usage commercial (archeoferroviaire : mentions légales du site,
 * accord oral pour le site seulement) : leurs données ne sortent jamais du serveur MCP, dont les réponses
 * peuvent être reprises par une IA ou une application commerciale. Les faits que VFF en a tirés par calcul
 * (statut d'un tronçon à une ère, longueur, distance arrondie) restent servis, sans géométrie, sans texte ni
 * lien de la source.
 *
 * Une donnée est écartée quand le fournisseur de sa provenance (registre database/data/source_rights.php,
 * SourceRights::providerFor, y compris par le lien cité d'une source composite) est l'un de PROVIDERS.
 */
final class NonCommercialSources
{
    /** Fournisseurs à usage non commercial, jamais servis par le MCP. */
    public const PROVIDERS = ['archeoferroviaire'];

    public function __construct(private readonly SourceRights $rights) {}

    /**
     * Vrai si la donnée (table du registre, valeur de provenance, lien cité) vient d'une source non commerciale.
     * `$quote` : citation de la source d'un événement de ligne (`line_events.source_quote`) ; les étiquettes
     * d'OpenHistoricalMap y portent `source:url=<lien>` quand le contributeur y a repris cette source.
     */
    public function excludes(string $table, ?string $source, ?string $url = null, ?string $quote = null): bool
    {
        return in_array($this->rights->providerFor($table, $source, $url), self::PROVIDERS, true)
            || in_array($this->rights->providerForUrl($url), self::PROVIDERS, true)
            || ($quote !== null && ($re = $this->quoteRegex()) !== null && preg_match('~'.$re.'~i', $quote) === 1);
    }

    /** @return list<string> domaines des fournisseurs non commerciaux, en minuscules, échappés pour une expression régulière */
    private function domains(): array
    {
        $domains = [];
        foreach (self::PROVIDERS as $key) {
            foreach ($this->rights->provider($key)['domaines'] ?? [] as $domain) {
                $domains[] = preg_quote(strtolower((string) $domain), null);
            }
        }

        return $domains;
    }

    /**
     * Expression régulière (commune à PHP et à PostgreSQL, insensible à la casse) d'un `source:url=` d'une citation qui
     * pointe vers un domaine non commercial ; vide s'il n'y en a pas.
     */
    private function quoteRegex(): ?string
    {
        $domains = $this->domains();

        return $domains === [] ? null : 'source:url\s*=\s*https?://([^/[:space:]]*\.)?('.implode('|', $domains).')(:[0-9]+)?([/[:space:],;]|$)';
    }

    /**
     * Condition SQL (PostgreSQL) « la ligne ne vient pas d'une source non commerciale » : ni une valeur de
     * provenance de ces fournisseurs, ni un lien vers l'un de leurs domaines, ni (`$quoteColumn`, événements de ligne)
     * une citation dont un `source:url=` y pointe. Valeurs échappées.
     */
    public function sqlKept(string $table, string $column = 'source', ?string $urlColumn = 'source_url', ?string $quoteColumn = null): string
    {
        $quote = fn (string $v): string => "'".str_replace("'", "''", $v)."'";
        $values = [];
        foreach ($this->rights->sources()[$table] ?? [] as $value => $provider) {
            if (in_array($provider, self::PROVIDERS, true)) {
                $values[] = (string) $value;
            }
        }
        $domains = $this->domains();
        $parts = [];
        if ($values !== []) {
            $parts[] = "COALESCE({$column}, '') NOT IN (".implode(', ', array_map($quote, $values)).')';
        }
        if ($urlColumn !== null && $domains !== []) {
            $parts[] = "COALESCE({$urlColumn}, '') !~* ".$quote('^https?://([^/]*\.)?('.implode('|', $domains).')(:[0-9]+)?(/|$)');
        }

        if ($quoteColumn !== null && ($re = $this->quoteRegex()) !== null) {
            $parts[] = "COALESCE({$quoteColumn}, '') !~* ".$quote($re);
        }

        return $parts === [] ? 'TRUE' : '('.implode(' AND ', $parts).')';
    }

    /**
     * Condition SQL « l'événement de gare n'est pas tiré d'une source non commerciale » : ni par sa provenance
     * (sqlKept), ni, pour une date déduite d'un événement de ligne (`inferred:line_event`, `source_ref`
     * « line_event:<id> », vff:build-station-eras), par l'événement de ligne dont elle recopie la date.
     */
    public function sqlKeptStationEvent(string $table = 'station_events'): string
    {
        return '('.$this->sqlKept('station_events', "{$table}.source", "{$table}.source_url")
            ." AND NOT ({$table}.source = 'inferred:line_event' AND EXISTS (SELECT 1 FROM line_events nc_le"
            ." WHERE nc_le.id = (substring({$table}.source_ref from '^line_event:([0-9]+)\$'))::bigint"
            .' AND NOT '.$this->sqlKept('line_events', 'nc_le.source', 'nc_le.source_url', 'nc_le.source_quote').')))';
    }
}
