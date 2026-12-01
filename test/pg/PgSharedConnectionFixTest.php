<?php

require_once __DIR__ . '/PgTestCase.php';

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Taphra\DatabaseConnection;
use Taphra\DataStore;
use Taphra\Queue\DatabaseQueue;

/**
 * Regression tests for #3 on a real PostgreSQL server (`persistent: false`):
 * DatabaseConnection::load() returns the connection the DataStores share, so
 * raw SQL run on it inside DataStore::transaction() is rolled back with the
 * transaction (it used to commit on a connection of its own). loadNew() and
 * the database queue keep connections of their own.
 */
#[Group('pg')]
#[RequiresPhpExtension('pdo_pgsql')]
class PgSharedConnectionFixTest extends PgTestCase
{
    private const CONN = 'pg_shared_fix';

    /** Register the connection and create an empty pg_shared_probe table. */
    protected function setUp(): void
    {
        self::registerConnection(self::CONN);
        DataStore::flushConnections();
        self::$pdo->exec('DROP TABLE IF EXISTS pg_shared_probe');
        self::$pdo->exec('CREATE TABLE pg_shared_probe (id SERIAL PRIMARY KEY, s TEXT)');
    }

    /** Forget the shared connections, so their sessions end. */
    protected function tearDown(): void
    {
        DataStore::flushConnections();
    }

    /** Drop the tables the tests made. */
    public static function tearDownAfterClass(): void
    {
        if (isset(self::$pdo)) {
            self::$pdo->exec('DROP TABLE IF EXISTS pg_shared_probe');
            self::$pdo->exec('DROP TABLE IF EXISTS _queue_jobs_');
        }
    }

    public function testLoadReturnsTheConnectionTheDataStoresShare(): void
    {
        $this->assertSame($this->store()->getconnectionManager()->getConnection(), DatabaseConnection::load(self::CONN));
    }

    public function testRawSqlOnLoadIsRolledBackWithTheTransaction(): void
    {
        $store = $this->store();
        try {
            $store::transaction(function () use ($store) {
                $store->insert(['s' => 'via datastore']);
                DatabaseConnection::load(self::CONN)->execute('INSERT INTO pg_shared_probe (s) VALUES (?)', ['via load()']);
                throw new \RuntimeException('boom');
            });
            $this->fail('the transaction must rethrow');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }
        $this->assertSame(0, $this->countRows(), 'both inserts are rolled back');

        $store::transaction(function () use ($store) {
            $store->insert(['s' => 'via datastore']);
            DatabaseConnection::load(self::CONN)->execute('INSERT INTO pg_shared_probe (s) VALUES (?)', ['via load()']);
        });
        $this->assertSame(2, $this->countRows(), 'both inserts are committed');
    }

    public function testLoadNewDoesNotSeeTheSharedTransaction(): void
    {
        $shared   = DatabaseConnection::load(self::CONN);
        $separate = DatabaseConnection::loadNew(self::CONN);
        $this->assertNotSame($shared, $separate);

        $shared->beginTransaction();
        try {
            $shared->execute('INSERT INTO pg_shared_probe (s) VALUES (?)', ['pending']);
            $row = $separate->query('SELECT COUNT(*) AS n FROM pg_shared_probe', false, false);
            $this->assertSame(0, (int) $row['n']);
        } finally {
            $shared->rollback();
            $separate->close();
        }
    }

    public function testTheDatabaseQueueReservesJobsInsideAnApplicationTransaction(): void
    {
        $queue = new DatabaseQueue(['connection' => self::CONN]);
        $queue->clear('pg-shared-fix');
        $store = $this->store();

        // The queue's own connection runs its reserve transaction, which
        // could not begin on the shared connection while this one is open.
        $job = $store::transaction(function () use ($store, $queue) {
            $store->insert(['s' => 'order']);
            $queue->push('pg-shared-fix', new \Taphra\Queue\QueueJobOrMessage($queue, ['n' => 1]));
            return $queue->pull('pg-shared-fix', 0);
        });

        $this->assertNotNull($job);
        $this->assertSame(['n' => 1], $job->getData());
        $queue->done($job->getId());
        $this->assertSame(1, $this->countRows());
    }

    /** A DataStore for pg_shared_probe on the test connection. */
    private function store(): DataStore
    {
        return new class extends DataStore {
            public $connection = 'pg_shared_fix';
            public $objectName = 'pg_shared_probe';
            public $primaryKey = 'id';
        };
    }

    /** The number of rows in pg_shared_probe, read on the suite's own connection. */
    private function countRows(): int
    {
        return (int) self::$pdo->query('SELECT COUNT(*) FROM pg_shared_probe')->fetchColumn();
    }
}
