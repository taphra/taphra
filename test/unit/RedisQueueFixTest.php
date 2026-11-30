<?php

use PHPUnit\Framework\TestCase;
use Taphra\Queue\QueuePayload;
use Taphra\Queue\RedisQueue;

/**
 * RedisQueue::pull($queue, 0) is documented as non-blocking, but it passed 0
 * to BRPOP, which in Redis means "block for ever". A timeout of 0 now does a
 * plain RPOP and returns at once. No Redis server is needed: the Predis
 * client is replaced by a recorder.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
class RedisQueueFixTest extends TestCase
{
    public function testATimeoutOfZeroDoesNotBlockOnAnEmptyQueue(): void
    {
        $queue = $this->queueWith($client = $this->client([]));

        $this->assertNull($queue->pull('emails', 0));
        $this->assertSame([['rpop', ['wa:queue:emails']]], $client->calls);
    }

    public function testATimeoutOfZeroStillReturnsAWaitingJob(): void
    {
        $payload = json_encode(['id' => 'job-1', 'queue' => 'emails', 'data' => QueuePayload::encode(['type' => 'job', 'method' => 'send'])]);
        $queue   = $this->queueWith($client = $this->client(['job-1'], ['job-1' => $payload]));

        $job = $queue->pull('emails', 0);

        $this->assertNotNull($job);
        $this->assertSame('job-1', $job->getId());
        $this->assertSame(['type' => 'job', 'method' => 'send'], $job->getData());
        $this->assertSame('rpop', $client->calls[0][0]);
    }

    public function testAPositiveTimeoutAndNoTimeoutStillUseBrpop(): void
    {
        $queue = $this->queueWith($client = $this->client([]));

        $this->assertNull($queue->pull('emails', 5));
        $this->assertNull($queue->pull('emails'));
        $this->assertSame([
            ['brpop', [['wa:queue:emails'], 5]],
            ['brpop', [['wa:queue:emails'], 0]],
        ], $client->calls);
    }

    private function queueWith(object $client): RedisQueue
    {
        $queue = new RedisQueue([]); // Predis connects on the first command only
        (new ReflectionProperty(RedisQueue::class, 'client'))->setValue($queue, $client);
        return $queue;
    }

    /**
     * A stand-in for the Predis client: rpop() hands out $ids in order (null
     * when none is left), brpop() always times out (null) instead of
     * blocking, and hget() reads $payloads.
     *
     * @param list<string>          $ids
     * @param array<string, string> $payloads
     */
    private function client(array $ids, array $payloads = []): object
    {
        return new class($ids, $payloads) {
            /** @var list<array{0: string, 1: array}> */
            public array $calls = [];
            public function __construct(private array $ids, private array $payloads) {}
            public function rpop(...$args)
            {
                $this->calls[] = ['rpop', $args];
                return array_shift($this->ids);
            }
            public function brpop(...$args)
            {
                $this->calls[] = ['brpop', $args];
                return null;
            }
            public function hget(string $key, string $field)
            {
                return $this->payloads[$field] ?? null;
            }
            public function __call($name, $args)
            {
                $this->calls[] = [$name, $args];
                throw new \BadMethodCallException("$name is not expected");
            }
        };
    }
}
