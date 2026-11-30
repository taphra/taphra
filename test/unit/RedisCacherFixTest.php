<?php

use PHPUnit\Framework\TestCase;
use Taphra\Cache\RedisCacher;

/** Stands in for the RedisConnection a RedisCacher talks to: SET with NX / EX, GET, EXISTS. */
class RedisCacherFixConnection
{
    /** @var array<string, string> */
    public array $data = [];
    /** @var list<array<int, mixed>> */
    public array $setCalls = [];

    public function set(string $key, string $value, string ...$options): ?string
    {
        $this->setCalls[] = [$key, $value, ...$options];
        if (in_array('NX', $options, true) && array_key_exists($key, $this->data)) {
            return null;   // Predis answers null when NX finds the key
        }
        $this->data[$key] = $value;
        return 'OK';
    }
    public function exists(string $key): int { return array_key_exists($key, $this->data) ? 1 : 0; }
    /** @var list<array<int, mixed>> */
    public array $evalCalls = [];
    /** Runs DELETE_IF_EQUALS as Redis would: one step, delete only on an equal value. */
    public function eval(string $script, int $numKeys, string ...$keysAndArgs): int
    {
        $this->evalCalls[] = [$script, $numKeys, ...$keysAndArgs];
        [$key, $value] = $keysAndArgs;
        if (($this->data[$key] ?? null) === $value) {
            unset($this->data[$key]);
            return 1;
        }
        return 0;
    }
    public function findByKey(string $key): ?string { return $this->data[$key] ?? null; }
}

/**
 * Review F05/F06: claims need an atomic add, SET NX EX on Redis. Review F12:
 * cached DataStore rows came back as __PHP_Incomplete_Class.
 */
class RedisCacherFixTest extends TestCase
{
    private RedisCacherFixConnection $redis;
    private RedisCacher $cacher;

    protected function setUp(): void
    {
        $this->redis  = new RedisCacherFixConnection();
        $this->cacher = (new ReflectionClass(RedisCacher::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(RedisCacher::class, 'redis'))->setValue($this->cacher, $this->redis);
    }

    public function testAddIsOneSetNxExCommand(): void
    {
        $this->assertTrue($this->cacher->add('claim', 'first', 90));
        $this->assertFalse($this->cacher->add('claim', 'second', 90));
        $this->assertSame([APP_HANDLE . '.claim', serialize('first'), 'EX', '90', 'NX'], $this->redis->setCalls[0]);

        $this->assertTrue($this->cacher->add('forever', 'v'));
        $this->assertSame([APP_HANDLE . '.forever', serialize('v'), 'NX'], $this->redis->setCalls[2], 'no EX without a TTL');
    }

    /** Review F13: release a claim with one Lua script, never a GET then a DEL. */
    public function testDeleteIfEqualsIsOneScript(): void
    {
        $this->cacher->add('claim', 'token-b', 60);
        $this->assertFalse($this->cacher->deleteIfEquals('claim', 'token-a'));
        $this->assertArrayHasKey(APP_HANDLE . '.claim', $this->redis->data);
        $this->assertTrue($this->cacher->deleteIfEquals('claim', 'token-b'));
        $this->assertArrayNotHasKey(APP_HANDLE . '.claim', $this->redis->data);

        [$script, $numKeys, $key, $value] = $this->redis->evalCalls[0];
        $this->assertStringContainsString("redis.call('GET', KEYS[1]) == ARGV[1]", $script);
        $this->assertStringContainsString("redis.call('DEL', KEYS[1])", $script);
        $this->assertSame([1, APP_HANDLE . '.claim', serialize('token-a')], [$numKeys, $key, $value]);
    }

    public function testDataStoreRowsRoundTripAndOtherObjectsDoNot(): void
    {
        $this->redis->data[APP_HANDLE . '.row']   = serialize(new \Taphra\DataStoreRow(['id' => 1, 'name' => 'Alice']));
        $this->redis->data[APP_HANDLE . '.other'] = serialize(new ArrayObject([1]));
        $found = false;
        $row = $this->cacher->read('row', $found);
        $this->assertTrue($found);
        $this->assertInstanceOf(\Taphra\DataStoreRow::class, $row);
        $this->assertSame('Alice', $row['name']);
        $this->assertInstanceOf(__PHP_Incomplete_Class::class, $this->cacher->read('other', $found));
    }
}
