<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Taphra\Config;
use Taphra\DatabaseConnection;
use Taphra\DataStore;
use Taphra\Lock\DatabaseLock;

/**
 * Regression tests for #3: DatabaseConnection::load() returns the connection
 * the DataStores of that name share (it used to open a new one on every
 * call), so raw SQL run on it inside DataStore::transaction() is part of the
 * transaction. loadNew() still opens a separate connection, which the lock,
 * queue and session drivers keep using.
 *
 * The connections use `persistent: false`: with PDO's persistent pool the
 * handle happened to be shared already, which hid the problem.
 */
#[Group('unit')]
#[RequiresPhpExtension('pdo_sqlite')]
class DatabaseConnectionFixTest extends TestCase
{
    private const CONN = 'dcfix_main';

    private string $file;

    /** @var callable|null DataStore's config resolver before the test */
    private $savedResolver;

    /** @var array<string, mixed> app.lock.* before the test */
    private array $savedLock = [];

    /** A new SQLite file under the connection name, read by load() and the DataStores alike. */
    protected function setUp(): void
    {
        if (class_exists(\Taphra\PackageWiring::class)) {
            \Taphra\PackageWiring::applyTo(DataStore::class);
        }
        $this->savedResolver = DataStore::getConfigResolver();
        DataStore::setConfigResolver(static fn(string $name): array => Config::get("databases.{$name}"));

        $this->file = tempnam(sys_get_temp_dir(), 'taphra_dcfix_');
        $this->configure($this->file);
        foreach (['config', 'timeout', 'ttl'] as $k) {
            $this->savedLock[$k] = Config::get("app.lock.$k");
        }
        DataStore::flushConnections();
        DatabaseConnection::load(self::CONN)->execute('CREATE TABLE dcfix_items (id INTEGER PRIMARY KEY, s TEXT)');
    }

    /** Put the resolver and app.lock back, and remove the file. */
    protected function tearDown(): void
    {
        DataStore::flushConnections();
        if ($this->savedResolver !== null) {
            DataStore::setConfigResolver($this->savedResolver);
        }
        foreach ($this->savedLock as $k => $v) {
            Config::set("app.lock.$k", $v);
        }
        @unlink($this->file);
    }

    public function testLoadReturnsTheConnectionTheDataStoresShare(): void
    {
        $shared = $this->store()->getconnectionManager()->getConnection();

        $this->assertSame($shared, DatabaseConnection::load(self::CONN));
        $this->assertSame($shared, DatabaseConnection::load(self::CONN), 'one connection per name per process');
    }

    public function testRawSqlOnLoadIsPartOfADataStoreTransaction(): void
    {
        $store = $this->store();
        try {
            $store::transaction(function () use ($store) {
                $store->insert(['s' => 'via datastore']);
                DatabaseConnection::load(self::CONN)->execute('INSERT INTO dcfix_items (s) VALUES (?)', ['via load()']);
                throw new \RuntimeException('boom');
            });
            $this->fail('the transaction must rethrow');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertSame(0, $this->countRows(), 'both inserts are rolled back');

        $store::transaction(function () use ($store) {
            $store->insert(['s' => 'via datastore']);
            DatabaseConnection::load(self::CONN)->execute('INSERT INTO dcfix_items (s) VALUES (?)', ['via load()']);
        });
        $this->assertSame(2, $this->countRows(), 'both inserts are committed');
    }

    public function testAnInMemoryDatabaseIsTheSameForLoadAndTheDataStores(): void
    {
        $this->configure(':memory:');
        DatabaseConnection::load(self::CONN)->execute('CREATE TABLE dcfix_items (id INTEGER PRIMARY KEY, s TEXT)');

        $this->store()->insert(['s' => 'x']);

        $row = DatabaseConnection::load(self::CONN)->query('SELECT s FROM dcfix_items', false, false);
        $this->assertSame('x', $row['s']);
    }

    public function testFlushConnectionsCloseAndNewSettingsGiveANewSharedConnection(): void
    {
        $first = DatabaseConnection::load(self::CONN);

        DataStore::flushConnections();
        $second = DatabaseConnection::load(self::CONN);
        $this->assertNotSame($first, $second);
        $this->assertSame($second, $this->store()->getconnectionManager()->getConnection());

        $second->close();
        $third = DatabaseConnection::load(self::CONN);
        $this->assertNotSame($second, $third, 'a closed connection is not handed out again');
        $this->assertNotNull($third->getRawConnection());
        $this->assertSame(0, $this->countRows());

        $other = tempnam(sys_get_temp_dir(), 'taphra_dcfix_');
        try {
            $this->configure($other);
            $this->assertNotSame($third, DatabaseConnection::load(self::CONN), 'new settings under the name');
        } finally {
            DataStore::flushConnections();
            @unlink($other);
        }
    }

    public function testLoadNewOpensASeparateConnection(): void
    {
        $shared   = DatabaseConnection::load(self::CONN);
        $separate = DatabaseConnection::loadNew(self::CONN);

        $this->assertNotSame($shared, $separate);
        $this->assertNotSame($separate, DatabaseConnection::loadNew(self::CONN));
        $this->assertNotSame($separate->getRawConnection(), $shared->getRawConnection());

        $shared->beginTransaction();
        try {
            $shared->execute('INSERT INTO dcfix_items (s) VALUES (?)', ['pending']);
            $row = $separate->query('SELECT COUNT(*) AS n FROM dcfix_items', false, false);
            $this->assertSame(0, (int) $row['n'], 'the separate connection does not see the open transaction');
        } finally {
            $shared->rollback();
        }

        $separate->close();
        $this->assertSame($shared, DatabaseConnection::load(self::CONN), 'closing a separate connection leaves the shared one');
        $this->assertNotNull($shared->getRawConnection());
    }

    public function testDatabaseLocksKeepTheirOwnConnections(): void
    {
        Config::set('app.lock.config', self::CONN);
        Config::set('app.lock.timeout', 0);
        Config::set('app.lock.ttl', '');

        $first  = new DatabaseLock('dcfix-lock');
        $second = new DatabaseLock('dcfix-lock');

        $this->assertTrue($first->getLock());
        $this->assertFalse($second->getLock(), 'two lock objects are two holders, as before');
        $this->assertTrue($first->releaseLock());
        $this->assertTrue($second->getLock());
        $this->assertTrue($second->releaseLock());
    }

    /** Point the connection name at the SQLite database $name. */
    private function configure(string $name): void
    {
        foreach (['type' => 'sqlite', 'host' => '', 'port' => '', 'name' => $name, 'user' => '', 'password' => '',
                  'persistent' => false, 'charset' => 'utf8', 'extra' => ['option.ATTR_TIMEOUT' => 1]] as $k => $v) {
            Config::set('databases.' . self::CONN . ".$k", $v);
        }
    }

    /** A DataStore for dcfix_items on the test connection. */
    private function store(): DataStore
    {
        return new class extends DataStore {
            public $connection = 'dcfix_main';
            public $objectName = 'dcfix_items';
            public $primaryKey = 'id';
        };
    }

    /** The number of rows in dcfix_items, read on a connection of its own. */
    private function countRows(): int
    {
        $pdo = new \PDO('sqlite:' . $this->file);
        return (int) $pdo->query('SELECT COUNT(*) FROM dcfix_items')->fetchColumn();
    }
}
