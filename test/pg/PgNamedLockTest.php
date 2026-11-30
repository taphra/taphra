<?php

require_once __DIR__ . '/PgTestCase.php';

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Taphra\Config;
use Taphra\Lock\DatabaseLock;
use Taphra\SqlDatabaseConnection;

/**
 * Named locks on a real PostgreSQL server: session advisory locks keyed by
 * SqlDatabaseConnection::advisoryLockKey(), seen by every other session.
 */
#[Group('pg')]
#[RequiresPhpExtension('pdo_pgsql')]
class PgNamedLockTest extends PgTestCase
{
    private const NAME = 'pg-named-lock-test';

    private function otherConnection(): SqlDatabaseConnection
    {
        $c    = self::connectionConfig();
        $conn = new SqlDatabaseConnection();
        $conn->connect('postgres', $c['host'], $c['port'], $c['name'], 'UTF8', $c['user'], $c['password'], '', false);
        return $conn;
    }

    public function testAnotherSessionCannotTakeAHeldLock(): void
    {
        $other = $this->otherConnection();

        $this->assertTrue(self::$conn->getLock(self::NAME));
        $this->assertFalse($other->getLock(self::NAME));
        $this->assertFalse($other->releaseLock(self::NAME), 'only the holder can release');

        // The lock is the advisory lock on the documented key.
        $st = $other->getRawConnection()->prepare('SELECT pg_try_advisory_lock(CAST(? AS bigint))');
        $st->execute([SqlDatabaseConnection::advisoryLockKey(self::NAME)]);
        $this->assertFalse($st->fetchColumn());

        $this->assertTrue(self::$conn->releaseLock(self::NAME));
        $this->assertTrue($other->getLock(self::NAME));
        $this->assertTrue($other->releaseLock(self::NAME));
    }

    public function testAHeldLockIsWaitedForUpToTheTimeout(): void
    {
        $other = $this->otherConnection();
        $this->assertTrue(self::$conn->getLock(self::NAME));
        try {
            $start = microtime(true);
            $this->assertFalse($other->getLock(self::NAME, 0.2));
            $this->assertGreaterThanOrEqual(0.19, microtime(true) - $start);
        } finally {
            self::$conn->releaseLock(self::NAME);
        }
    }

    public function testTheLockIsFreedWhenTheHolderDisconnects(): void
    {
        $holder = $this->otherConnection();
        $this->assertTrue($holder->getLock(self::NAME));
        $holder->close();

        $this->assertTrue(self::$conn->getLock(self::NAME, 5));
        $this->assertTrue(self::$conn->releaseLock(self::NAME));
    }

    public function testDatabaseLockWorksOnPostgresWithoutATimeoutConfigured(): void
    {
        self::registerConnection('pg_named_lock');
        $saved = [Config::get('app.lock.config'), Config::get('app.lock.timeout')];
        Config::set('app.lock.config', 'pg_named_lock');
        Config::set('app.lock.timeout', '');
        try {
            $first  = new DatabaseLock(self::NAME);
            $second = new DatabaseLock(self::NAME);
            $this->assertTrue($first->getLock());
            $this->assertFalse($second->getLock());
            $this->assertTrue($first->releaseLock());
            $this->assertTrue($second->getLock());
            $this->assertTrue($second->releaseLock());
        } finally {
            Config::set('app.lock.config', $saved[0]);
            Config::set('app.lock.timeout', $saved[1]);
        }
    }
}
