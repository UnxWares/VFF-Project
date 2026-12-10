<?php

namespace Tests\Unit\Static;

use PHPUnit\Framework\TestCase;

/**
 * Deux instances Valkey en production : la file, les sessions et les verrous (noeviction) d'un côté, le cache
 * (allkeys-lru, port 6380, mot de passe à lui) de l'autre. La connexion `cache` lit REDIS_CACHE_* et retombe sur
 * REDIS_* quand elles manquent : le poste de dev garde une seule instance (docs/MISE-EN-PRODUCTION.md, étape 5).
 */
class ValkeyInstancesTest extends TestCase
{
    /**
     * Charge config/database.php dans un processus à part avec les variables données.
     *
     * @param  array<string, string>  $env
     * @return array<string, mixed>
     */
    private static function redisConfig(array $env): array
    {
        $root = dirname(__DIR__, 3);
        // Les assistants de chemin du framework exigent l'application : des versions minimales suffisent ici.
        $code = 'function database_path($p = "") { return "/tmp/".$p; } function storage_path($p = "") { return "/tmp/".$p; }'
            .'require '.var_export($root.'/vendor/autoload.php', true).';'
            .'foreach (json_decode($argv[1], true) as $k => $v) { $_SERVER[$k] = $_ENV[$k] = $v; }'
            .'$c = require '.var_export($root.'/config/database.php', true).';'
            .'echo json_encode($c["redis"]);';
        $out = shell_exec(escapeshellarg(PHP_BINARY).' -r '.escapeshellarg($code).' '.escapeshellarg((string) json_encode($env, JSON_FORCE_OBJECT)).' 2>&1');
        $decoded = json_decode((string) $out, true);
        self::assertIsArray($decoded, (string) $out);

        return $decoded;
    }

    public function test_cache_connection_falls_back_on_the_default_instance(): void
    {
        $redis = self::redisConfig(['REDIS_HOST' => '10.0.0.5', 'REDIS_PORT' => '6379', 'REDIS_PASSWORD' => 'secret-file']);
        $this->assertSame('10.0.0.5', $redis['cache']['host']);
        $this->assertSame('6379', $redis['cache']['port']);
        $this->assertSame('secret-file', $redis['cache']['password']);
        $this->assertSame('1', $redis['cache']['database']);
    }

    public function test_cache_connection_reads_its_own_instance(): void
    {
        $redis = self::redisConfig([
            'REDIS_HOST' => '127.0.0.1', 'REDIS_PORT' => '6379', 'REDIS_PASSWORD' => 'secret-file',
            'REDIS_CACHE_HOST' => '127.0.0.1', 'REDIS_CACHE_PORT' => '6380', 'REDIS_CACHE_PASSWORD' => 'secret-cache',
        ]);
        $this->assertSame('6380', $redis['cache']['port']);
        $this->assertSame('secret-cache', $redis['cache']['password']);
        $this->assertSame('6379', $redis['default']['port']);
        $this->assertSame('secret-file', $redis['default']['password']);
    }

    public function test_locks_stay_on_the_queue_instance(): void
    {
        $cache = (string) file_get_contents(dirname(__DIR__, 3).'/config/cache.php');
        $this->assertMatchesRegularExpression("/'connection' => 'cache',\s*'lock_connection' => 'default'/", $cache);
    }

    public function test_production_script_and_doc_describe_both_instances(): void
    {
        $root = dirname(__DIR__, 3);
        $script = (string) file_get_contents($root.'/deploy/bin/mise-en-production.sh');
        $doc = (string) file_get_contents($root.'/docs/MISE-EN-PRODUCTION.md');
        $env = (string) file_get_contents($root.'/.env.example');

        foreach (['valkey-server@cache.service', '/etc/valkey/valkey-cache.conf', 'allkeys-lru', 'noeviction', 'REDIS_CACHE_PASSWORD'] as $needle) {
            $this->assertStringContainsString($needle, $script, $needle);
            $this->assertStringContainsString($needle, $doc, $needle);
        }
        foreach (['REDIS_CACHE_HOST', 'REDIS_CACHE_PORT', 'REDIS_CACHE_PASSWORD'] as $var) {
            $this->assertStringContainsString($var, $env, $var);
        }
    }
}
