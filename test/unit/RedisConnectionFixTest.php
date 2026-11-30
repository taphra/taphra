<?php

use PHPUnit\Framework\TestCase;
use Taphra\RedisConnection;

/**
 * Regression tests for RedisConnection::getLock(): the lock key is created
 * with its expiry in one atomic command (SET NX EX), so a holder that
 * crashed does not block the name for ever. No Redis server is needed: the
 * Predis client is replaced by a recorder.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
class RedisConnectionFixTest extends TestCase
{
    public function testGetLockSetsTheKeyAndItsExpiryAtomically(): void
    {
        $redis = $this->redisWith($client = $this->client([true]));

        $this->assertTrue($redis->getLock('report'));

        $this->assertCount(1, $client->calls);
        [$method, $args] = $client->calls[0];
        $this->assertSame('set', $method);
        $this->assertSame('report', $args[0]);
        $this->assertSame(['EX', RedisConnection::LOCK_TTL, 'NX'], array_slice($args, 2));
        $this->assertSame(8640000, RedisConnection::LOCK_TTL, '100 days, as documented');
    }

    public function testHeldLockIsNotTakenAgain(): void
    {
        $redis = $this->redisWith($client = $this->client([false]));

        $this->assertFalse($redis->getLock('report'));
        $this->assertCount(1, $client->calls, 'no wait: one try');
    }

    public function testWaitRetriesUntilTheLockIsFree(): void
    {
        $redis = $this->redisWith($client = $this->client([false, false, true]));

        $this->assertTrue($redis->getLock('report', 2));
        $this->assertCount(3, $client->calls);
    }

    private function redisWith(object $client): RedisConnection
    {
        $redis = new class extends RedisConnection {
            public function __construct($host = false, $port = false, $database = '', $charset = 'utf8', $username = '', $password = '', $persistent = true, $extraParams = []) {} // no server
        };
        $redis->conn = $client;
        return $redis;
    }

    /**
     * A stand-in for the Predis client: set() answers like Predis (the OK
     * status, or null when NX finds the key) from $answers in order.
     *
     * @param list<bool> $answers
     */
    private function client(array $answers): object
    {
        return new class($answers) {
            /** @var list<array{0: string, 1: array}> */
            public array $calls = [];
            public function __construct(private array $answers) {}
            public function set(...$args)
            {
                $this->calls[] = ['set', $args];
                $ok = array_shift($this->answers) ?? false;
                return $ok ? new \Predis\Response\Status('OK') : null;
            }
            public function __call($name, $args)
            {
                $this->calls[] = [$name, $args];
                throw new \BadMethodCallException("$name is not expected");
            }
        };
    }
}
