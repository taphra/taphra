<?php

use PHPUnit\Framework\TestCase;
use Taphra\Queue\BeanstalkdQueue;
use Taphra\Queue\QueueJobOrMessage;
use Taphra\Queue\QueuePayload;
use Taphra\Queue\RedisQueue;

/** Stands in for a Predis client: keeps the hash and the lists in memory. */
final class QueuePayloadFakeRedis
{
    public array $hash  = [];
    public array $lists = [];

    public function hset(string $key, string $field, string $value): int { $this->hash[$field] = $value; return 1; }
    public function hget(string $key, string $field): ?string { return $this->hash[$field] ?? null; }
    public function hdel(string $key, array $fields): int { foreach ($fields as $f) { unset($this->hash[$f]); } return 1; }
    public function lpush(string $key, array $values): int { foreach ($values as $v) { array_unshift($this->lists[$key], $v); } return 1; }
    public function rpush(string $key, array $values): int { foreach ($values as $v) { $this->lists[$key][] = $v; } return 1; }
    /** pull() with a timeout of 0 pops without waiting (BRPOP 0 would block for ever). */
    public function rpop(string $key): ?string { return empty($this->lists[$key]) ? null : array_pop($this->lists[$key]); }
    public function brpop(array $keys, int $timeout): ?array
    {
        $key = $keys[0];
        if (empty($this->lists[$key])) {
            return null;
        }
        return [$key, array_pop($this->lists[$key])];
    }
}

/**
 * A payload pushed to a queue comes back from pull() as it was pushed: a
 * string exactly as it is, an array as the same array (it used to be stored
 * as the string "Array" or as JSON text, depending on the driver).
 */
class QueuePayloadEncodingTest extends TestCase
{
    /** @return array<string, array{0: string}> */
    public static function strings(): array
    {
        return [
            'empty'             => [''],
            'plain'             => ['hello'],
            'json job'          => ['{"type":"job","class":"X","method":"handle","params":[1]}'],
            'json list'         => ['[1,2,3]'],
            'json scalar'       => ['42'],
            'serialized object' => [serialize(new ArrayObject(['a' => 1]))],
            'serialized array'  => [serialize(['a' => 1])],
            'unicode'           => ["caf\u{e9} \u{2713}"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('strings')]
    public function testStringPayloadsAreStoredExactlyAsTheyAre(string $payload): void
    {
        $this->assertSame($payload, QueuePayload::encode($payload));
        $this->assertSame($payload, QueuePayload::decode(QueuePayload::encode($payload)));
    }

    /** @return array<string, array{0: mixed}> */
    public static function values(): array
    {
        return [
            'list'        => [[1, 2, 3]],
            'assoc'       => [['to' => 'a@example.com', 'vars' => ['name' => 'Ann', 'n' => 2, 'ok' => true, 'none' => null]]],
            'empty array' => [[]],
            'int'         => [7],
            'float'       => [1.0],
            'bool'        => [false],
            'null'        => [null],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('values')]
    public function testOtherPayloadsComeBackDecoded(mixed $payload): void
    {
        $stored = QueuePayload::encode($payload);
        $this->assertIsString($stored);
        $this->assertNotSame('Array', $stored);
        $this->assertStringStartsWith(QueuePayload::MARKER, $stored);
        $this->assertSame($payload, QueuePayload::decode($stored));
    }

    public function testObjectsComeBackAsArrays(): void
    {
        $obj = new stdClass();
        $obj->id = 3;
        $this->assertSame(['id' => 3], QueuePayload::decode(QueuePayload::encode($obj)));
    }

    public function testAStringThatStartsWithTheMarkerComesBackUnchanged(): void
    {
        $tricky = QueuePayload::MARKER . '[1,2]';
        $this->assertSame($tricky, QueuePayload::decode(QueuePayload::encode($tricky)));
    }

    public function testValuesThatAreNotStringsAreReturnedAsTheyAreByDecode(): void
    {
        // Rows a driver stored before this change (Redis kept arrays as JSON).
        $this->assertSame(['a' => 1], QueuePayload::decode(['a' => 1]));
        $this->assertNull(QueuePayload::decode(null));
    }

    public function testACorruptedMarkedPayloadIsReturnedAsStored(): void
    {
        $broken = QueuePayload::MARKER . '{not json';
        $this->assertSame($broken, QueuePayload::decode($broken));
    }

    public function testAPayloadThatIsNotJsonFriendlyIsRefusedOnPush(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        QueuePayload::encode(['bad' => "\xB1\x31"]);
    }

    public function testBeanstalkdQueueGivesAnArrayBack(): void
    {
        $client = new class extends \Pheanstalk\Pheanstalk {
            public array $put = [];
            public function __construct() {}
            public function useTube(string $tube): \Pheanstalk\Contract\PheanstalkInterface { return $this; }
            public function watchOnly(string $tube): \Pheanstalk\Contract\PheanstalkInterface { return $this; }
            public function put(string $data, int $priority = 1024, int $delay = 0, int $ttr = 60): \Pheanstalk\Job
            {
                $this->put[] = $data;
                return new \Pheanstalk\Job(count($this->put), $data);
            }
            public function reserveWithTimeout(int $timeout): ?\Pheanstalk\Job
            {
                return $this->put ? new \Pheanstalk\Job(1, array_shift($this->put)) : null;
            }
            public function peek(\Pheanstalk\Contract\JobIdInterface $job): \Pheanstalk\Job
            {
                return new \Pheanstalk\Job($job->getId(), $this->put[0]);
            }
        };
        $q = new BeanstalkdQueue([], $client);

        $job = ['type' => 'job', 'class' => 'X', 'method' => 'handle', 'params' => [1, 'two']];
        $q->push('jobs', new QueueJobOrMessage($q, $job));
        $this->assertNotSame('Array', $client->put[0]);
        $this->assertSame($job, $q->getJobById('1')->getData());
        $this->assertSame($job, $q->pull('jobs', 0)->getData());

        $q->push('jobs', new QueueJobOrMessage($q, '{"a":1}'));
        $this->assertSame('{"a":1}', $client->put[0]);
        $this->assertSame('{"a":1}', $q->pull('jobs', 0)->getData());
    }

    public function testRedisQueueGivesTheSamePayloadBack(): void
    {
        $q    = new RedisQueue(['host' => '127.0.0.1', 'port' => 1]);
        $fake = new QueuePayloadFakeRedis();
        $fake->lists['wa:queue:jobs'] = [];
        (new ReflectionProperty(RedisQueue::class, 'client'))->setValue($q, $fake);

        $obj     = new stdClass();
        $obj->id = 9;
        foreach ([['a' => [1, 2]], '{"a":1}', 'plain', null, $obj] as $payload) {
            $id  = $q->push('jobs', new QueueJobOrMessage($q, $payload));
            $out = $payload instanceof stdClass ? ['id' => 9] : $payload;
            $this->assertSame($out, $q->getJobById($id)->getData());
            $this->assertSame($out, $q->pull('jobs', 0)->getData());
        }
    }
}
