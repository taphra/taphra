<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Taphra\Cache\RedisCacher;
use Taphra\TaphraException;

/**
 * Which Redis server the cache uses, from app.caching.servers.
 */
#[Group('unit')]
class RedisCacherConfigTest extends TestCase
{
    public function testDefaultsToDatabaseZeroOnALocalServer(): void
    {
        $this->assertSame(
            ['host' => '127.0.0.1', 'port' => 6379, 'database' => 0, 'password' => ''],
            RedisCacher::serverFromConfig('')
        );
        $this->assertSame(0, RedisCacher::serverFromConfig(['servers' => ['main' => ['host' => 'redis']]])['database']);
    }

    public function testReadsTheOneConfiguredServer(): void
    {
        $server = ['host' => 'cache.internal', 'port' => '6380', 'database' => '3', 'password' => 's3cret'];

        $expected = ['host' => 'cache.internal', 'port' => 6380, 'database' => 3, 'password' => 's3cret'];
        $this->assertSame($expected, RedisCacher::serverFromConfig(['servers' => ['main' => $server]]));
        $this->assertSame($expected, RedisCacher::serverFromConfig(['servers' => [$server]]), 'a list');
        $this->assertSame($expected, RedisCacher::serverFromConfig(['servers' => $server]), 'one server without a name');
    }

    public function testMoreThanOneServerIsRefusedWithAClearMessage(): void
    {
        $this->expectException(TaphraException::class);
        $this->expectExceptionMessage('lists 2 Redis servers; the Redis cache uses one');

        RedisCacher::serverFromConfig(['servers' => ['a' => ['host' => 'r1'], 'b' => ['host' => 'r2']]]);
    }
}
