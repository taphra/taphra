<?php

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Taphra\Config;
use Taphra\Console\Commands\QueueWorkCommand;
use Taphra\Queue\DatabaseQueue;
use Taphra\Queue\JobInterface;
use Taphra\Queue\Queue;
use Taphra\Queue\QueueJobOrMessage;

/** Records its calls; the stop job ends the queue:work loop under test. */
final class QueueDbTestJob implements JobInterface
{
    public static array $calls = [];
    public static ?QueueWorkCommand $worker = null;

    public static function record(mixed ...$args): bool
    {
        self::$calls[] = $args;
        return true;
    }

    public static function stop(): bool
    {
        if (self::$worker) {
            (new ReflectionProperty(QueueWorkCommand::class, 'shouldStop'))->setValue(self::$worker, true);
        }
        return true;
    }
}

/**
 * The database queue driver on SQLite gives every payload back as it was
 * pushed: a string unchanged, an array as the same array. queue:work runs a
 * job that was pushed as an array.
 */
#[\PHPUnit\Framework\Attributes\Group('integration')]
#[\PHPUnit\Framework\Attributes\RequiresPhpExtension('pdo_sqlite')]
class QueueDatabaseDriverTest extends TestCase
{
    public const CONN  = 'queue_payload_sqlite';
    public const QUEUE = 'queue_payload_test';

    private static string $dbFile;

    public static function setUpBeforeClass(): void
    {
        self::$dbFile = tempnam(sys_get_temp_dir(), 'taphra_queue_');
        foreach ([
            'type' => 'sqlite', 'name' => self::$dbFile, 'host' => '', 'port' => '',
            'user' => '', 'password' => '', 'extra' => [], 'persistent' => false, 'charset' => 'utf8',
        ] as $k => $v) {
            Config::set('databases.' . self::CONN . '.' . $k, $v);
        }
        Config::set('queue.' . self::QUEUE . '.type', 'database');
        Config::set('queue.' . self::QUEUE . '.connection', self::CONN);
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$dbFile) && file_exists(self::$dbFile)) {
            @unlink(self::$dbFile);
        }
    }

    protected function setUp(): void
    {
        \Taphra\DataStore::flushConnections();
        Queue::connection(self::QUEUE)->clear('jobs');
        QueueDbTestJob::$calls  = [];
        QueueDbTestJob::$worker = null;
    }

    public function testAnArrayComesBackAsTheSameArray(): void
    {
        $q    = Queue::connection(self::QUEUE);
        $data = ['to' => 'a@example.com', 'n' => 3, 'tags' => ['x', 'y'], 'ok' => true, 'none' => null];

        $id = $q->push('jobs', $data);

        $this->assertSame($data, $q->getJobById((string) $id)->getData());
        $job = $q->pull('jobs', 0);
        $this->assertSame($data, $job->getData());
        $q->done($job->getId());
    }

    public function testStringPayloadsAreStoredAndReturnedUnchanged(): void
    {
        $q = Queue::connection(self::QUEUE);
        foreach (['{"looks":"like json"}', serialize(['a' => 1]), 'plain text'] as $payload) {
            $id = $q->push('jobs', $payload);
            $this->assertSame($payload, $this->storedPayload((int) $id));
            $this->assertSame($payload, $q->pull('jobs', 0)->getData());
        }
    }

    public function testTheDriverAloneAlsoEncodes(): void
    {
        $driver = new DatabaseQueue(['connection' => self::CONN]);
        $id     = $driver->push('jobs', new QueueJobOrMessage($driver, [1, 2, 3]));

        $this->assertNotSame('Array', $this->storedPayload((int) $id));
        $this->assertSame([1, 2, 3], $driver->pull('jobs', 0)->getData());
    }

    public function testQueueWorkRunsAJobPushedAsAnArray(): void
    {
        $q = Queue::connection(self::QUEUE);
        $q->push('jobs', ['type' => 'job', 'class' => QueueDbTestJob::class, 'method' => 'record', 'params' => ['a', ['b' => 2]]]);
        // A job pushed as a JSON string, as before; it also stops the worker.
        $q->push('jobs', json_encode(['type' => 'job', 'class' => QueueDbTestJob::class, 'method' => 'stop']));

        $cmd = new QueueWorkCommand();
        QueueDbTestJob::$worker = $cmd;
        $tester = new CommandTester($cmd);
        $tester->execute(['queue' => 'jobs', '--connection' => self::QUEUE, '--sleep' => '1', '--tries' => '1']);

        $this->assertSame([['a', ['b' => 2]]], QueueDbTestJob::$calls, $tester->getDisplay());
        $this->assertNull($q->pull('jobs', 0));
    }

    private function storedPayload(int $id): string
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $st  = $pdo->prepare('SELECT payload FROM _queue_jobs_ WHERE id = ?');
        $st->execute([$id]);
        return (string) $st->fetchColumn();
    }
}
