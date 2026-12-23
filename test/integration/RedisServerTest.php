<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Taphra\Queue\QueueJobOrMessage;
use Taphra\Queue\RedisQueue;
use Taphra\RedisConnection;

/**
 * RedisConnection and RedisQueue on a real Redis server. Runs when
 * TAPHRA_REDIS_HOST is set (CI sets it) and uses databases 14 and 15 of that
 * server, which it empties.
 */
#[Group('integration')]
class RedisServerTest extends TestCase
{
    private string $host;
    private RedisConnection $redis;

    protected function setUp(): void
    {
        $this->host = (string) getenv('TAPHRA_REDIS_HOST');
        if ($this->host === '') {
            $this->markTestSkipped('Set TAPHRA_REDIS_HOST to run the Redis server tests.');
        }
        $this->redis = new RedisConnection($this->host, 6379, 15);
        $this->redis->flushdb();
    }

    public function testRecordsAreFoundUpdatedAndDeleted(): void
    {
        for ($i = 1; $i <= 250; $i++) { // more than one SCAN page
            $this->redis->insert(['name' => "p$i", 'team' => $i <= 3 ? 'red' : 'blue'], 'people');
        }

        $this->assertSame(250, $this->redis->findCount([], 'people'));
        $this->assertCount(3, $this->redis->find(['team' => 'red'], 'people'));
        $this->assertSame(3, $this->redis->update(['team' => 'green'], ['team' => 'red'], 'people'));
        $this->assertSame(3, $this->redis->delete(['team' => 'green'], 'people'));
        $this->assertSame(247, $this->redis->findCount([], 'people'));
    }

    public function testARecordIsReadByItsKey(): void
    {
        $this->redis->updateByKey('people:7', ['name' => 'Ann', 'tags' => ['a', 'b']], 50);

        $this->assertSame(['name' => 'Ann', 'tags' => ['a', 'b']], $this->redis->findByKey('people:7'));
        $this->assertGreaterThan(0, $this->redis->ttl('people:7'));
    }

    public function testStringsAndLocks(): void
    {
        $this->redis->updateByKey('k', 'v');
        $this->assertSame('v', $this->redis->findByKey('k'));

        $this->assertTrue($this->redis->getLock('report'));
        $this->assertFalse($this->redis->getLock('report'));
        $this->redis->releaseLock('report');
        $this->assertTrue($this->redis->getLock('report'));
    }

    public function testQueuePushPullAndTimeout(): void
    {
        (new RedisConnection($this->host, 6379, 14))->flushdb();
        $queue = new RedisQueue(['host' => $this->host, 'database' => 14]);
        $id    = $queue->push('mail', new QueueJobOrMessage($queue, 'hello'));

        $this->assertSame('hello', $queue->pull('mail', 1)?->getData());
        $queue->done($id);
        $this->assertNull($queue->getJobById($id));
        $this->assertNull($queue->pull('mail', 0));
        $this->assertNull($queue->pull('mail', 1));
    }
}
