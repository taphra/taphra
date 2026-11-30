<?php

use PHPUnit\Framework\TestCase;
use Taphra\Auth\AuthException;
use Taphra\Auth\TaphraCacheAdapter;
use Taphra\Cache\Cache;
use Taphra\Config;

/**
 * The PSR-16 adapter over the framework cache: a TTL of zero or less must
 * expire the item (it stored it forever), and a cache that cannot be built
 * must give a clear exception (it was a TypeError).
 */
class TaphraCacheAdapterFixTest extends TestCase
{
    private TaphraCacheAdapter $cache;
    private string $key;

    protected function setUp(): void
    {
        $this->cache = new TaphraCacheAdapter();
        $this->key   = 'adapter-fix-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        $this->cache->delete($this->key);
    }

    public function testANullTtlKeepsTheItem(): void
    {
        $this->assertTrue($this->cache->set($this->key, 'kept', null));
        $this->assertSame('kept', $this->cache->get($this->key));
    }

    public function testAZeroOrNegativeTtlDeletesTheItem(): void
    {
        foreach ([0, -5] as $ttl) {
            $this->cache->set($this->key, 'old');
            $this->assertTrue($this->cache->set($this->key, 'new', $ttl));
            $this->assertFalse($this->cache->has($this->key), "ttl $ttl");
            $this->assertSame('missing', $this->cache->get($this->key, 'missing'));
        }
    }

    public function testAnExpiredDateIntervalDeletesTheItemAndAFutureOneStoresIt(): void
    {
        $past         = new DateInterval('PT1H');
        $past->invert = 1;
        $this->cache->set($this->key, 'old');
        $this->assertTrue($this->cache->set($this->key, 'new', $past));
        $this->assertFalse($this->cache->has($this->key));

        $this->assertTrue($this->cache->set($this->key, 'fresh', new DateInterval('PT1H')));
        $this->assertSame('fresh', $this->cache->get($this->key));
    }

    public function testSetMultipleWithAZeroTtlDeletesTheItems(): void
    {
        $this->cache->set($this->key, 'old');
        $this->assertTrue($this->cache->setMultiple([$this->key => 'new'], 0));
        $this->assertFalse($this->cache->has($this->key));
    }

    /** Review F05/F06: claims need an atomic add, which the adapter passes to the framework cache. */
    public function testAddStoresOnlyWhenTheKeyIsFreeAndZeroMeansNoExpiry(): void
    {
        $this->assertInstanceOf(\Taphra\Cache\AddIfAbsentInterface::class, $this->cache);
        $this->assertTrue($this->cache->add($this->key, 'first', 60));
        $this->assertFalse($this->cache->add($this->key, 'second', 60));
        $this->assertSame('first', $this->cache->get($this->key));

        $this->cache->delete($this->key);
        $this->assertTrue($this->cache->add($this->key, 'kept', 0));
        $this->assertSame('kept', $this->cache->get($this->key), 'unlike set(), add() with 0 keeps the value');
    }

    /** Review F13: the adapter passes compare-and-delete through to the framework cache. */
    public function testDeleteIfEqualsDeletesOnlyTheValueGiven(): void
    {
        $this->assertInstanceOf(\Taphra\Cache\CompareAndDeleteInterface::class, $this->cache);
        $this->cache->add($this->key, 'token-b', 60);
        $this->assertFalse($this->cache->deleteIfEquals($this->key, 'token-a'));
        $this->assertTrue($this->cache->deleteIfEquals($this->key, 'token-b'));
        $this->assertFalse($this->cache->has($this->key));
    }

    public function testAnUnavailableCacheGivesAClearException(): void
    {
        if (function_exists('apcu_add')) {
            $this->markTestSkipped('APCu is installed, so app.caching.method apc is available.');
        }
        $instance = new ReflectionProperty(Cache::class, 'instance');
        $saved    = $instance->getValue();
        $caching  = Config::get('app.caching');
        try {
            $instance->setValue(null, null);
            Config::set('app.caching.method', 'apc');   // APCu missing: Cache::getInstance() is null
            $this->expectException(AuthException::class);
            $this->expectExceptionMessage('app.caching.method');
            $this->cache->get($this->key);
        } finally {
            Config::set('app.caching', $caching);
            $instance->setValue(null, $saved);
        }
    }
}
