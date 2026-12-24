<?php

namespace Tests\Unit\Static;

use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Connexions PostgreSQL persistantes en production (DB_PERSISTENT, config/database.php) : une connexion neuve et son
 * catalogue à relire coûtaient 230 à 280 ms à la fiche de Paris - Marseille à chaque page (mesures en production du
 * 24/12/2026, storage/app/reports/agents/jour-2412/perf-pages.md). Désactivées par défaut (poste de dev, tests).
 */
class PersistentDatabaseConnectionTest extends TestCase
{
    /**
     * Options PDO de la connexion pgsql, config/database.php chargé dans un processus à part avec ces variables.
     *
     * @param  array<string, string>  $env
     * @return array<int|string, mixed>
     */
    private static function pgsqlOptions(array $env): array
    {
        $root = dirname(__DIR__, 3);
        // Les assistants de chemin du framework exigent l'application : des versions minimales suffisent ici.
        $code = 'function database_path($p = "") { return "/tmp/".$p; } function storage_path($p = "") { return "/tmp/".$p; }'
            .'require '.var_export($root.'/vendor/autoload.php', true).';'
            .'foreach (json_decode($argv[1], true) as $k => $v) { $_SERVER[$k] = $_ENV[$k] = $v; }'
            .'$c = require '.var_export($root.'/config/database.php', true).';'
            .'echo json_encode($c["connections"]["pgsql"]["options"] ?? null, JSON_FORCE_OBJECT);';
        $out = shell_exec(escapeshellarg(PHP_BINARY).' -r '.escapeshellarg($code).' '.escapeshellarg((string) json_encode($env, JSON_FORCE_OBJECT)).' 2>&1');
        $decoded = json_decode((string) $out, true);
        self::assertIsArray($decoded, (string) $out);

        return $decoded;
    }

    public function test_connections_are_persistent_only_when_asked(): void
    {
        $this->assertSame([], self::pgsqlOptions([]));
        $this->assertSame([], self::pgsqlOptions(['DB_PERSISTENT' => 'false']));
        $this->assertSame([(string) PDO::ATTR_PERSISTENT => true], self::pgsqlOptions(['DB_PERSISTENT' => 'true']));
    }

    public function test_production_asks_for_persistent_connections(): void
    {
        $model = (string) file_get_contents(dirname(__DIR__, 3).'/deploy/podman/app/app.env.modele');

        $this->assertMatchesRegularExpression('/^DB_PERSISTENT=true$/m', $model);
    }
}
