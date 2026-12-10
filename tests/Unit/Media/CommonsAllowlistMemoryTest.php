<?php

namespace Tests\Unit\Media;

use App\Services\Media\CommonsAllowlist;
use Illuminate\Cache\RedisStore;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

/**
 * memoryBytes() doit marcher avec phpredis (REDIS_CLIENT de la production, qui n'a pas executeRaw()) comme avec
 * Predis (poste de développement) : la répétition générale du déploiement a vu vff:commons-allowlist --refresh
 * s'arrêter sur « Call to undefined method Redis::executeRaw() ».
 */
class CommonsAllowlistMemoryTest extends TestCase
{
    private function withClient(object $client): CommonsAllowlist
    {
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('client')->andReturn($client);
        $store = Mockery::mock(RedisStore::class);
        $store->shouldReceive('getPrefix')->andReturn('p:');
        $store->shouldReceive('connection')->andReturn($connection);
        Cache::shouldReceive('getStore')->andReturn($store);

        return new CommonsAllowlist;
    }

    public function test_phpredis_client_without_execute_raw_uses_raw_command(): void
    {
        $client = new class
        {
            /** @var list<string> */
            public array $args = [];

            public function rawCommand(string ...$args): int
            {
                $this->args = $args;

                return 1234;
            }
        };

        $this->assertSame(1234, $this->withClient($client)->memoryBytes());
        $this->assertSame(['MEMORY', 'USAGE'], array_slice($client->args, 0, 2));
    }

    public function test_predis_client_uses_execute_raw(): void
    {
        $client = new class
        {
            /** @param  list<string>  $args */
            public function executeRaw(array $args): int
            {
                return 99;
            }
        };

        $this->assertSame(99, $this->withClient($client)->memoryBytes());
    }
}
