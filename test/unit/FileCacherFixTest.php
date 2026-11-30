<?php

use PHPUnit\Framework\TestCase;
use Taphra\Cache\AddIfAbsentInterface;
use Taphra\Cache\FileCacher;
use Taphra\DataStoreCollection;
use Taphra\DataStoreRow;

/** Any class outside FileCacher's allow list. */
class FileCacherFixOther
{
    public string $name = 'other';
}

/**
 * Review findings F05/F06 and F12 on the file cache.
 *
 * Claims (a TOTP code, a webhook event id) used get() then set(), which two
 * parallel requests both pass: FileCacher now has an atomic add(). And cached
 * DataStore rows and collections came back as __PHP_Incomplete_Class, since
 * every object was refused on unserialize; the classes a row or collection
 * holds are now allowed, and only those.
 */
class FileCacherFixTest extends TestCase
{
    private FileCacher $cache;
    private string $prefix;

    protected function setUp(): void
    {
        $this->cache  = new FileCacher();
        $this->prefix = 'file-cacher-fix-' . bin2hex(random_bytes(4)) . '-';
    }

    protected function tearDown(): void
    {
        foreach (['claim', 'row', 'collection', 'other', 'empty', 'race-0', 'race-1', 'race-2', 'race-expired'] as $name) {
            $this->cache->delete($this->prefix . $name);
        }
    }

    private function file(string $name): string
    {
        return APP_FILECACHE_PATH . SEP . hash('sha256', 'cache_' . $this->prefix . $name);
    }

    public function testAddStoresOnlyWhenTheKeyIsFree(): void
    {
        $this->assertInstanceOf(AddIfAbsentInterface::class, $this->cache);
        $key = $this->prefix . 'claim';
        $this->assertTrue($this->cache->add($key, 'first', 60));
        $this->assertFalse($this->cache->add($key, 'second', 60));
        $this->assertSame('first', $this->cache->get($key));

        $this->cache->delete($key);
        $this->assertTrue($this->cache->add($key, 'third', 60), 'a deleted key is free again');
        $this->assertSame('third', $this->cache->get($key));
    }

    public function testAnExpiredEntryCanBeClaimedAgain(): void
    {
        $key = $this->prefix . 'claim';
        $this->assertTrue($this->cache->add($key, 'old', 5));
        touch($this->file('claim'), time() - 60);   // written a minute ago, for 5 seconds
        $this->assertTrue($this->cache->add($key, 'new', 5));
        $this->assertSame('new', $this->cache->get($key));
    }

    /** Review F13: a claim is released with an atomic compare-and-delete. */
    public function testDeleteIfEqualsDeletesOnlyTheValueGiven(): void
    {
        $this->assertInstanceOf(\Taphra\Cache\CompareAndDeleteInterface::class, $this->cache);
        $key = $this->prefix . 'claim';
        $this->assertFalse($this->cache->deleteIfEquals($key, 'token-a'), 'nothing stored');

        $this->cache->add($key, 'token-b', 60);
        $this->assertFalse($this->cache->deleteIfEquals($key, 'token-a'));
        $this->assertSame('token-b', $this->cache->get($key), 'another value is kept');

        $this->assertTrue($this->cache->deleteIfEquals($key, 'token-b'));
        $this->assertNull($this->cache->get($key));
        $this->assertTrue($this->cache->add($key, 'token-c', 60), 'the key is free again');
    }

    public function testDeleteIfEqualsLeavesAnExpiredEntryAlone(): void
    {
        $key = $this->prefix . 'claim';
        $this->cache->add($key, 'token-a', 5);
        touch($this->file('claim'), time() - 60);
        $this->assertFalse($this->cache->deleteIfEquals($key, 'token-a'), 'an expired claim is no longer held');
        $this->assertTrue($this->cache->add($key, 'token-b', 60));
        $this->assertFalse($this->cache->deleteIfEquals($key, 'token-a'), 'and the newer claim is not deleted');
        $this->assertSame('token-b', $this->cache->get($key));
    }

    public function testAnEmptyFileReadsAsAMiss(): void
    {
        // add() and write() create the file empty, then fill it under the lock.
        touch($this->file('empty'));
        $found = true;
        $this->assertFalse($this->cache->read($this->prefix . 'empty', $found));
        $this->assertFalse($found);
        $this->assertTrue($this->cache->add($this->prefix . 'empty', 'v', 60));
    }

    /** @return list<string> what each contender printed: 1 when its add() stored the value */
    private function race(string $key, int $contenders = 8): array
    {
        $script = __DIR__ . '/fixtures/file-cacher-add-race.php';
        $start  = sprintf('%.6F', microtime(true) + 0.4);
        $procs  = [];
        for ($i = 0; $i < $contenders; $i++) {
            $proc = proc_open([PHP_BINARY, $script, APP_FILECACHE_PATH, $key, $start], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $this->assertIsResource($proc);
            $procs[] = [$proc, $pipes];
        }
        $out = [];
        foreach ($procs as [$proc, $pipes]) {
            $out[] = trim((string) stream_get_contents($pipes[1])) . trim((string) stream_get_contents($pipes[2]));
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
        }
        return $out;
    }

    public function testOfParallelAddsExactlyOneWins(): void
    {
        foreach (['race-0', 'race-1', 'race-2'] as $name) {
            $out = $this->race($this->prefix . $name);
            $this->assertSame(1, count(array_filter($out, fn($o) => $o === '1')), $name . ': ' . json_encode($out));
            $this->assertSame(7, count(array_filter($out, fn($o) => $o === '0')), $name . ': ' . json_encode($out));
        }
    }

    public function testOfParallelAddsOnAnExpiredEntryExactlyOneWins(): void
    {
        $key = $this->prefix . 'race-expired';
        $this->assertTrue($this->cache->add($key, 'old', 5));
        touch($this->file('race-expired'), time() - 60);
        $out = $this->race($key);
        $this->assertSame(1, count(array_filter($out, fn($o) => $o === '1')), json_encode($out));
    }

    public function testDataStoreRowsAndCollectionsRoundTrip(): void
    {
        $born = new DateTime('2001-02-03 04:05:06');
        $row  = new DataStoreRow(['id' => 1, 'name' => 'Alice', 'born' => $born], ['born' => 'datetime'], '', []);
        $row->setRelation('posts', new DataStoreCollection([new DataStoreRow(['id' => 7, 'title' => 'Hi'])]));

        $this->cache->set($this->prefix . 'row', $row, 60);
        $read = $this->cache->get($this->prefix . 'row');
        $this->assertInstanceOf(DataStoreRow::class, $read);
        $this->assertSame('Alice', $read['name']);
        $this->assertInstanceOf(DateTime::class, $read['born']);
        $this->assertSame($born->format('c'), $read['born']->format('c'));
        $this->assertInstanceOf(DataStoreCollection::class, $read->getRelation('posts'));
        $this->assertSame('Hi', $read->getRelation('posts')->first()['title']);

        $collection = new DataStoreCollection([$row, new DataStoreRow(['id' => 2, 'name' => 'Bob'])]);
        $this->cache->set($this->prefix . 'collection', $collection, 60);
        $back = $this->cache->get($this->prefix . 'collection');
        $this->assertInstanceOf(DataStoreCollection::class, $back);
        $this->assertCount(2, $back);
        $this->assertInstanceOf(DataStoreRow::class, $back->first());
        $this->assertSame(['Alice', 'Bob'], array_map(fn($r) => $r['name'], $back->toArray()));
    }

    public function testOtherClassesAreStillNotRestored(): void
    {
        $this->cache->set($this->prefix . 'other', ['obj' => new FileCacherFixOther()], 60);
        $this->assertInstanceOf(__PHP_Incomplete_Class::class, $this->cache->get($this->prefix . 'other')['obj']);
    }
}
