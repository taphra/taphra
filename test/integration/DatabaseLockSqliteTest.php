<?php

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Taphra\Config;
use Taphra\Exceptions\ConfigurationException;
use Taphra\Lock\DatabaseLock;
use Taphra\Lock\Lock;
use Taphra\Lock\LockType;
use Taphra\SqlDatabaseConnection;

/**
 * Database locks on SQLite: a row in the _locks_ table holds each name, a
 * second connection cannot take it, and an expired row can be taken over.
 * Each DatabaseLock opens its own connection, like two processes would.
 */
#[RequiresPhpExtension('pdo_sqlite')]
class DatabaseLockSqliteTest extends TestCase
{
    private string $dbFile;

    /** @var array<string, mixed> */
    private array $savedConfig = [];

    protected function setUp(): void
    {
        $this->dbFile = tempnam(sys_get_temp_dir(), 'tphr_lock_');
        foreach (['type' => 'sqlite', 'host' => '', 'port' => '', 'name' => $this->dbFile,
                  'user' => '', 'password' => '', 'persistent' => false] as $k => $v) {
            Config::set("databases.lock_sqlite.$k", $v);
        }
        foreach (['config', 'timeout', 'ttl'] as $k) {
            $this->savedConfig[$k] = Config::get("app.lock.$k");
        }
        Config::set('app.lock.config', 'lock_sqlite');
        Config::set('app.lock.timeout', 0);
        Config::set('app.lock.ttl', '');
    }

    protected function tearDown(): void
    {
        foreach ($this->savedConfig as $k => $v) {
            Config::set("app.lock.$k", $v);
        }
        if (is_file($this->dbFile)) {
            unlink($this->dbFile);
        }
    }

    public function testALockWorksWithoutATimeoutConfigured(): void
    {
        // A missing key reads as ''; '' / 1000 used to throw a TypeError.
        Config::set('app.lock.timeout', '');
        $lock = new DatabaseLock('nightly-import');

        $this->assertTrue($lock->getLock());
        $this->assertTrue($lock->releaseLock());
    }

    public function testASecondConnectionCannotTakeAHeldLock(): void
    {
        $first  = new DatabaseLock('nightly-import');
        $second = new DatabaseLock('nightly-import');

        $this->assertTrue($first->getLock());
        $this->assertFalse($second->getLock());
        $this->assertFalse($second->releaseLock(), 'only the holder can release');
        $this->assertFalse($second->getLock(), 'a refused release leaves the lock held');

        $this->assertTrue($first->releaseLock());
        $this->assertTrue($second->getLock());
        $this->assertTrue($second->releaseLock());
    }

    public function testLocksWithDifferentNamesDoNotBlockEachOther(): void
    {
        $this->assertTrue((new DatabaseLock('a'))->getLock());
        $this->assertTrue((new DatabaseLock('b'))->getLock());
    }

    public function testTheHolderCanTakeItsLockAgain(): void
    {
        $lock = new DatabaseLock('nightly-import');

        $this->assertTrue($lock->getLock());
        $this->assertTrue($lock->getLock());
        $this->assertTrue($lock->releaseLock());
        $this->assertFalse($lock->releaseLock());
    }

    public function testAnExpiredLockCanBeTakenOver(): void
    {
        $crashed = new DatabaseLock('nightly-import');
        $this->assertTrue($crashed->getLock());

        $pdo = new PDO('sqlite:' . $this->dbFile);
        $this->assertSame(1, $pdo->exec('UPDATE "' . SqlDatabaseConnection::LOCK_TABLE . '" SET expires_at = ' . (time() - 1)));
        $pdo = null;

        $next = new DatabaseLock('nightly-import');
        $this->assertTrue($next->getLock());
        $this->assertFalse($crashed->releaseLock(), 'the old holder no longer holds it');
        $this->assertTrue($next->releaseLock());
    }

    public function testTheLockRowExpiresAfterTheConfiguredTtl(): void
    {
        Config::set('app.lock.ttl', 120);
        $before = time();
        $this->assertTrue((new DatabaseLock('nightly-import'))->getLock());

        $pdo     = new PDO('sqlite:' . $this->dbFile);
        $expires = (int) $pdo->query('SELECT expires_at FROM "' . SqlDatabaseConnection::LOCK_TABLE . '"')->fetchColumn();
        $this->assertGreaterThanOrEqual($before + 120, $expires);
        $this->assertLessThanOrEqual(time() + 120, $expires);
    }

    public function testAHeldLockIsWaitedForUpToTheTimeout(): void
    {
        Config::set('app.lock.timeout', 200);
        $this->assertTrue((new DatabaseLock('nightly-import'))->getLock());

        $start = microtime(true);
        $this->assertFalse((new DatabaseLock('nightly-import'))->getLock());
        $this->assertGreaterThanOrEqual(0.19, microtime(true) - $start);
    }

    public function testAnInvalidTimeoutOrTtlIsRejected(): void
    {
        $lock = new DatabaseLock('nightly-import');

        Config::set('app.lock.timeout', 'soon');
        try {
            $lock->getLock();
            $this->fail('a timeout that is not a number should throw');
        } catch (ConfigurationException $e) {
            $this->assertStringContainsString('app.lock.timeout', $e->getMessage());
        }

        Config::set('app.lock.timeout', 0);
        Config::set('app.lock.ttl', 0);
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('app.lock.ttl');
        $lock->getLock();
    }

    public function testTheLockFacadeUsesTheDatabaseDriver(): void
    {
        $name = 'facade-' . bin2hex(random_bytes(4));

        $this->assertTrue(Lock::getLock($name, LockType::Database));
        $this->assertFalse((new DatabaseLock($name))->getLock());
        $this->assertTrue(Lock::releaseLock($name, LockType::Database));
    }
}
