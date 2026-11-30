<?php

use PHPUnit\Framework\TestCase;
use Taphra\Cache\MemcacheCacher;

/** Stands in for \Memcache: delete() is false for a missing key, as the extension's is. */
class MemcacheFixClient
{
    public array $data = [];
    public bool $stuck = false;
    public function delete(string $key): bool
    {
        if ($this->stuck || !array_key_exists($key, $this->data)) {
            return false;
        }
        unset($this->data[$key]);
        return true;
    }
    public function get(string $key): mixed
    {
        return $this->data[$key] ?? false;
    }
    public function add(string $key, mixed $value, int $flag = 0, int $ttl = 0): bool
    {
        if (array_key_exists($key, $this->data)) {
            return false;
        }
        $this->data[$key] = $value;
        return true;
    }
}

/**
 * Deleting a key that was not cached threw an \Exception, so PSR-16 delete(),
 * deleteMultiple() and forgetCounter() threw for a missing key.
 */
class MemcacheCacherFixTest extends TestCase
{
    private MemcacheFixClient $client;
    private MemcacheCacher $cacher;

    protected function setUp(): void
    {
        // Built without its constructor: the test image has no ext-memcache.
        $this->client = new MemcacheFixClient();
        $this->cacher = (new ReflectionClass(MemcacheCacher::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(MemcacheCacher::class, 'memcache'))->setValue($this->cacher, $this->client);
    }

    public function testDeletingAMissingKeySucceeds(): void
    {
        $this->assertTrue($this->cacher->delete('never-cached'));
        $this->assertTrue($this->cacher->deleteMultiple(['never-cached', 'nor-this']));
        $this->cacher->forgetCounter('never-counted');
    }

    public function testDeletingACachedKeyRemovesIt(): void
    {
        $this->client->data[$this->cacher->genKey('present')] = serialize('v');
        $this->assertTrue($this->cacher->delete('present'));
        $this->assertSame([], $this->client->data);
    }

    public function testAKeyThatSurvivesTheDeleteReportsFailure(): void
    {
        $this->client->data[$this->cacher->genKey('present')] = serialize('v');
        $this->client->stuck = true;
        $this->assertFalse($this->cacher->delete('present'));
    }

    /** Review F05/F06: claims need an atomic add, Memcache::add() here. */
    public function testAddUsesMemcacheAddAndStoresOnlyOnce(): void
    {
        $this->assertTrue($this->cacher->add('claim', 'first', 60));
        $this->assertFalse($this->cacher->add('claim', 'second', 60));
        $found = false;
        $this->assertSame('first', $this->cacher->read('claim', $found));
        $this->assertTrue($found);
    }

    /** Review F13: release a claim with a compare-and-delete that add() cannot interleave with. */
    public function testDeleteIfEqualsDeletesOnlyTheValueGivenAndFreesItsLock(): void
    {
        $this->cacher->add('claim', 'token-b', 60);
        $this->assertFalse($this->cacher->deleteIfEquals('claim', 'token-a'));
        $this->assertTrue($this->cacher->deleteIfEquals('claim', 'token-b'));
        $this->assertSame([], $this->client->data, 'the claim and every lock key are gone');
    }

    public function testAHeldKeyLockFailsClosed(): void
    {
        $this->client->data[$this->cacher->genKey('__lock__claim')] = 'another-request';
        $this->expectException(\Taphra\TaphraException::class);
        $this->expectExceptionMessage('Could not lock');
        $this->cacher->add('claim', 'token', 60);
    }

    /** Review F12: cached DataStore rows and collections came back as __PHP_Incomplete_Class. */
    public function testDataStoreRowsRoundTripAndOtherObjectsDoNot(): void
    {
        $row = new \Taphra\DataStoreRow(['id' => 1, 'name' => 'Alice']);
        $this->client->data[$this->cacher->genKey('row')] = serialize(new \Taphra\DataStoreCollection([$row]));
        $this->client->data[$this->cacher->genKey('other')] = serialize(new ArrayObject([1]));
        $found = false;
        $collection = $this->cacher->read('row', $found);
        $this->assertInstanceOf(\Taphra\DataStoreCollection::class, $collection);
        $this->assertSame('Alice', $collection->first()['name']);
        $this->assertInstanceOf(__PHP_Incomplete_Class::class, $this->cacher->read('other', $found));
    }
}
