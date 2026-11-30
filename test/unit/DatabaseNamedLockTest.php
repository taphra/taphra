<?php

use PHPUnit\Framework\TestCase;
use Taphra\DatabaseConnection;
use Taphra\Db\DbException;
use Taphra\KeyValDatabaseConnection;
use Taphra\SqlDatabaseConnection;

/**
 * Named locks per SQL driver without a server: the SQL each driver sends and
 * how its result is read. SQLite runs for real in the integration suite.
 */
class DatabaseNamedLockTest extends TestCase
{
    /** @var array<int, array{sql: string, params: array}> */
    private array $calls = [];

    /**
     * A connection of the given type whose PDO records every prepared
     * statement and answers fetchColumn() with the next of $results.
     */
    private function conn(int $typeId, string $type, array $results): SqlDatabaseConnection
    {
        $pdo = $this->createMock(\PDO::class);
        $pdo->method('prepare')->willReturnCallback(function (string $sql) use (&$results) {
            $index = count($this->calls);
            $this->calls[] = ['sql' => $sql, 'params' => []];
            $st = $this->createMock(\PDOStatement::class);
            $st->method('execute')->willReturnCallback(function (?array $params = null) use ($index) {
                $this->calls[$index]['params'] = $params ?? [];
                return true;
            });
            $st->method('fetchColumn')->willReturn(count($results) > 1 ? array_shift($results) : $results[0]);
            return $st;
        });

        return new class($typeId, $type, $pdo) extends SqlDatabaseConnection {
            public function __construct(int $tid, string $t, \PDO $pdo)
            {
                $this->typeId = $tid;
                $this->type = $t;
                $this->pdoInstance = $pdo;
            }
        };
    }

    public function testPostgresTakesAndReleasesAnAdvisoryLockOnTheNameKey(): void
    {
        $conn = $this->conn(DatabaseConnection::CONNTYPE_POSTGRES, 'postgres', [true]);

        $this->assertTrue($conn->getLock('cron-import'));
        $this->assertTrue($conn->releaseLock('cron-import'));

        $key = SqlDatabaseConnection::advisoryLockKey('cron-import');
        $this->assertSame([
            ['sql' => 'SELECT pg_try_advisory_lock(CAST(? AS bigint))', 'params' => [$key]],
            ['sql' => 'SELECT pg_advisory_unlock(CAST(? AS bigint))', 'params' => [$key]],
        ], $this->calls);
    }

    public function testPostgresReadsTextBooleans(): void
    {
        $this->assertTrue($this->conn(DatabaseConnection::CONNTYPE_POSTGRES, 'postgres', ['t'])->getLock('a'));
        $this->assertFalse($this->conn(DatabaseConnection::CONNTYPE_POSTGRES, 'postgres', ['f'])->getLock('a'));
    }

    public function testPostgresTriesAgainUntilTheWaitIsOver(): void
    {
        $conn  = $this->conn(DatabaseConnection::CONNTYPE_POSTGRES, 'postgres', [false]);
        $start = microtime(true);

        $this->assertFalse($conn->getLock('busy', 0.15));

        $this->assertGreaterThanOrEqual(0.14, microtime(true) - $start);
        $this->assertGreaterThan(1, count($this->calls));
    }

    public function testPostgresStopsWaitingOnceTheLockIsFree(): void
    {
        $conn = $this->conn(DatabaseConnection::CONNTYPE_POSTGRES, 'postgres', [false, false, true]);

        $this->assertTrue($conn->getLock('busy', 5));
        $this->assertCount(3, $this->calls);
    }

    public function testTheAdvisoryKeyIsAStableSigned64BitHashOfTheName(): void
    {
        // First 8 bytes of sha256('cron-import'), big-endian, as a signed integer.
        $this->assertSame(-7364838123019751425, SqlDatabaseConnection::advisoryLockKey('cron-import'));
        $this->assertSame(SqlDatabaseConnection::advisoryLockKey('a'), SqlDatabaseConnection::advisoryLockKey('a'));
        $this->assertNotSame(SqlDatabaseConnection::advisoryLockKey('a'), SqlDatabaseConnection::advisoryLockKey('b'));
    }

    public function testMysqlUsesGetLockAndReadsItsResultAsABool(): void
    {
        $this->assertTrue($this->conn(DatabaseConnection::CONNTYPE_MYSQL, 'mysql', ['1'])->getLock('job', 2.5));
        $this->assertSame([['sql' => 'SELECT GET_LOCK(?, ?) AS R', 'params' => ['job', 2]]], $this->calls);

        // GET_LOCK() answers NULL on an error; that used to reach DatabaseLock as a TypeError.
        $this->assertFalse($this->conn(DatabaseConnection::CONNTYPE_MYSQL, 'mysql', [null])->getLock('job'));
        $this->assertFalse($this->conn(DatabaseConnection::CONNTYPE_MYSQL, 'mysql', [0])->releaseLock('job'));
    }

    public function testOtherDriversThrowInsteadOfReturningFalse(): void
    {
        foreach (['getLock', 'releaseLock'] as $method) {
            try {
                $this->conn(DatabaseConnection::CONNTYPE_MSSQL, 'mssql', [true])->$method('job');
                $this->fail("$method should throw on mssql");
            } catch (DbException $e) {
                $this->assertStringContainsString("not supported on 'mssql'", $e->getMessage());
            }
        }
        $this->assertSame([], $this->calls);
    }

    public function testRedisReleaseReturnsTheDriversAnswer(): void
    {
        $conn = new KeyValDatabaseConnection();
        $prop = new ReflectionProperty(KeyValDatabaseConnection::class, 'instance');
        $prop->setValue($conn, new class {
            public function releaseLock($name) { return 1; }
        });

        $this->assertSame(1, $conn->releaseLock('job'));
    }
}
