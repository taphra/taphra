<?php

use PHPUnit\Framework\TestCase;
use Taphra\Logger;
use Taphra\Logger\AbstractLogger;
use Taphra\Logger\NullLogger;
use Taphra\Queue\BeanstalkdQueue;
use Taphra\Queue\QueueJobOrMessage;

class CapturingTestLogger extends AbstractLogger
{
    public array $lines = [];
    public function write(string $message): bool { $this->lines[] = $message; return true; }
}

class NeedsArgsTestLogger extends AbstractLogger
{
    public function __construct(string $required) {}
}

/**
 * Regressions for the cache, queue and logger bugs found in the code audit.
 */
class CacheQueueLoggerFixesTest extends TestCase
{
    public function testDefaultGetInstanceBuildsOneLoggerPerNameAndClass(): void
    {
        $a = CapturingTestLogger::getInstance();
        $b = CapturingTestLogger::getInstance();
        $c = CapturingTestLogger::getInstance('audit');
        $this->assertInstanceOf(CapturingTestLogger::class, $a);
        $this->assertSame($a, $b);
        $this->assertNotSame($a, $c);
        $this->assertInstanceOf(NullLogger::class, NullLogger::getInstance());
    }

    public function testDefaultGetInstanceExplainsWhenItCannotBuild(): void
    {
        $this->expectException(LogicException::class);
        NeedsArgsTestLogger::getInstance();
    }

    public function testEntryKeepsLevelAndCategory(): void
    {
        $prop = new ReflectionProperty(Logger::class, 'instance');
        $saved = $prop->getValue();
        $capture = new CapturingTestLogger();
        $prop->setValue(null, ['unit-entry' => $capture]);
        try {
            Logger::entry('cache down', Logger::TYPE_WARNING, 'Cache', 'unit-entry');
        } finally {
            $prop->setValue(null, $saved);
        }
        $line = json_decode($capture->lines[0], true);
        $this->assertSame('WARNING', $line['type']);
        $this->assertSame('Cache', $line['cat']);
        $this->assertStringContainsString('cache down', json_encode($line));
    }

    public function testMemcacheCacherUsesTheGlobalMemcacheClass(): void
    {
        if (class_exists('Memcache')) {
            $this->markTestSkipped('ext-memcache installed; the global class is used directly.');
        }
        try {
            new \Taphra\Cache\MemcacheCacher(['servers' => [['host' => '127.0.0.1', 'port' => 1]]]);
            $this->fail('Expected an Error without ext-memcache');
        } catch (\Error $e) {
            $this->assertStringContainsString('"Memcache"', $e->getMessage());
            $this->assertStringNotContainsString('Taphra\\Cache\\Memcache', $e->getMessage());
        }
    }

    public function testBeanstalkdQueueBuildsAPheanstalkV4Client(): void
    {
        // Pheanstalk v4 connects lazily: building the queue must not throw.
        $q = new BeanstalkdQueue(['host' => '127.0.0.1', 'port' => 1]);
        $this->assertInstanceOf(BeanstalkdQueue::class, $q);
    }

    public function testBeanstalkdQueueUsesTheV4Api(): void
    {
        $calls  = [];
        $client = new class($calls) extends \Pheanstalk\Pheanstalk {
            public function __construct(public array &$calls) {}
            public function useTube(string $tube): \Pheanstalk\Contract\PheanstalkInterface { $this->calls[] = "use:$tube"; return $this; }
            public function put(string $data, int $priority = 1024, int $delay = 0, int $ttr = 60): \Pheanstalk\Job { $this->calls[] = "put:$data"; return new \Pheanstalk\Job(5, $data); }
            public function watchOnly(string $tube): \Pheanstalk\Contract\PheanstalkInterface { $this->calls[] = "watchOnly:$tube"; return $this; }
            public function reserveWithTimeout(int $timeout): ?\Pheanstalk\Job { $this->calls[] = "reserve:$timeout"; return new \Pheanstalk\Job(5, 'payload'); }
            public function delete(\Pheanstalk\Contract\JobIdInterface $job): void { $this->calls[] = 'delete:' . $job->getId(); }
            public function bury(\Pheanstalk\Contract\JobIdInterface $job, int $priority = 1024): void { $this->calls[] = 'bury:' . $job->getId(); }
            public function release(\Pheanstalk\Contract\JobIdInterface $job, int $priority = 1024, int $delay = 0): void { $this->calls[] = 'release:' . $job->getId(); }
        };
        $q = new BeanstalkdQueue([], $client);
        $q->push('mail', new QueueJobOrMessage($q, 'payload'));
        $job = $q->pull('mail', 3);
        $this->assertSame('payload', $job->getData());
        $this->assertSame('5', (string) $job->getId());
        $q->done('5');
        $q->delete('5');
        $q->requeue('5');
        $this->assertSame(['use:mail', 'put:payload', 'watchOnly:mail', 'reserve:3', 'delete:5', 'bury:5', 'release:5'], $client->calls);
    }
}
