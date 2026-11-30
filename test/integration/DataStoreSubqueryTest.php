<?php

use PHPUnit\Framework\TestCase;
use Taphra\Config;
use Taphra\DataStoreCollection;

/**
 * Integration tests for DataStoreQueryBuilder subquery WHERE conditions:
 *   - whereInSubquery(field, $subBuilder)
 *   - whereNotInSubquery(field, $subBuilder)
 *
 * Requires pdo_sqlite.  Two tables are created:
 *   - subq_users   (id, name, active)
 *   - subq_orders  (id, user_id, total)
 *
 * @group integration
 * @requires extension pdo_sqlite
 */
class DataStoreSubqueryTest extends TestCase
{
    public const CONN = 'subq_test_sqlite';

    private static string $dbFile;

    // ── Schema & bootstrap ────────────────────────────────────────────────────

    public static function setUpBeforeClass(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            return;
        }

        self::$dbFile = tempnam(sys_get_temp_dir(), 'tphr_subq_test_');

        Config::set('databases.' . self::CONN . '.type',       'sqlite');
        Config::set('databases.' . self::CONN . '.name',       self::$dbFile);
        Config::set('databases.' . self::CONN . '.host',       '');
        Config::set('databases.' . self::CONN . '.port',       '');
        Config::set('databases.' . self::CONN . '.user',       '');
        Config::set('databases.' . self::CONN . '.password',   '');
        Config::set('databases.' . self::CONN . '.extra',      []);
        Config::set('databases.' . self::CONN . '.persistent', false);
        Config::set('databases.' . self::CONN . '.charset',    'utf8');

        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

        $pdo->exec('CREATE TABLE IF NOT EXISTS subq_users (
            id     INTEGER PRIMARY KEY AUTOINCREMENT,
            name   TEXT    NOT NULL,
            active INTEGER NOT NULL DEFAULT 1
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS subq_orders (
            id      INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            total   INTEGER NOT NULL DEFAULT 0
        )');
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$dbFile) && file_exists(self::$dbFile)) {
            @unlink(self::$dbFile);
        }
    }

    protected function setUp(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec('DELETE FROM subq_orders');
        $pdo->exec('DELETE FROM subq_users');
        $pdo->exec("DELETE FROM sqlite_sequence WHERE name IN ('subq_users','subq_orders')");
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function users(): SubqUserDataStore
    {
        return new SubqUserDataStore();
    }

    private function orders(): SubqOrderDataStore
    {
        return new SubqOrderDataStore();
    }

    private function pdo(): \PDO
    {
        return new \PDO('sqlite:' . self::$dbFile);
    }

    // ── whereInSubquery ───────────────────────────────────────────────────────

    public function testWhereInSubqueryReturnsMatchingRows(): void
    {
        $pdo = $this->pdo();
        $pdo->exec("INSERT INTO subq_users (name, active) VALUES ('Alice', 1)");   // id 1
        $pdo->exec("INSERT INTO subq_users (name, active) VALUES ('Bob',   1)");   // id 2
        $pdo->exec("INSERT INTO subq_users (name, active) VALUES ('Carol', 0)");   // id 3
        $pdo->exec("INSERT INTO subq_orders (user_id, total) VALUES (1, 100)");
        $pdo->exec("INSERT INTO subq_orders (user_id, total) VALUES (3, 200)");    // inactive user

        // Find users who have placed an order
        $subQuery = $this->orders()
            ->query()
            ->selectRaw('user_id');

        $result = $this->users()
            ->query()
            ->whereInSubquery('id', $subQuery)
            ->get();

        $this->assertInstanceOf(DataStoreCollection::class, $result);
        $ids = array_map(fn($r) => (int) $r['id'], $result->toArray());
        sort($ids);
        $this->assertSame([1, 3], $ids);
    }

    public function testWhereInSubqueryWithAdditionalWhereCondition(): void
    {
        $pdo = $this->pdo();
        $pdo->exec("INSERT INTO subq_users (name, active) VALUES ('Alice', 1)");   // id 1
        $pdo->exec("INSERT INTO subq_users (name, active) VALUES ('Bob',   1)");   // id 2
        $pdo->exec("INSERT INTO subq_users (name, active) VALUES ('Carol', 0)");   // id 3
        $pdo->exec("INSERT INTO subq_orders (user_id, total) VALUES (1, 100)");
        $pdo->exec("INSERT INTO subq_orders (user_id, total) VALUES (3, 200)");

        // Only active users who have placed an order
        $subQuery = $this->orders()
            ->query()
            ->selectRaw('user_id');

        $result = $this->users()
            ->query()
            ->where('active', '=', 1)
            ->whereInSubquery('id', $subQuery)
            ->get();

        $ids = array_map(fn($r) => (int) $r['id'], $result->toArray());
        $this->assertSame([1], $ids);
    }

    public function testWhereInSubqueryReturnsEmptyWhenSubqueryEmpty(): void
    {
        $pdo = $this->pdo();
        $pdo->exec("INSERT INTO subq_users (name, active) VALUES ('Alice', 1)");

        // Empty subquery — no orders exist
        $subQuery = $this->orders()
            ->query()
            ->selectRaw('user_id');

        $result = $this->users()
            ->query()
            ->whereInSubquery('id', $subQuery)
            ->get();

        $this->assertCount(0, $result);
    }

    // ── whereNotInSubquery ────────────────────────────────────────────────────

    public function testWhereNotInSubqueryExcludesMatchingRows(): void
    {
        $pdo = $this->pdo();
        $pdo->exec("INSERT INTO subq_users (name, active) VALUES ('Alice', 1)");   // id 1
        $pdo->exec("INSERT INTO subq_users (name, active) VALUES ('Bob',   1)");   // id 2
        $pdo->exec("INSERT INTO subq_users (name, active) VALUES ('Carol', 1)");   // id 3
        $pdo->exec("INSERT INTO subq_orders (user_id, total) VALUES (1, 100)");
        $pdo->exec("INSERT INTO subq_orders (user_id, total) VALUES (3, 50)");

        // Users who have NOT placed an order
        $subQuery = $this->orders()
            ->query()
            ->selectRaw('user_id');

        $result = $this->users()
            ->query()
            ->whereNotInSubquery('id', $subQuery)
            ->get();

        $ids = array_map(fn($r) => (int) $r['id'], $result->toArray());
        $this->assertSame([2], $ids);
    }

    public function testWhereNotInSubqueryReturnsAllRowsWhenSubqueryEmpty(): void
    {
        $pdo = $this->pdo();
        $pdo->exec("INSERT INTO subq_users (name, active) VALUES ('Alice', 1)");
        $pdo->exec("INSERT INTO subq_users (name, active) VALUES ('Bob',   1)");

        // No orders — subquery empty → all users pass the NOT IN check
        $subQuery = $this->orders()
            ->query()
            ->selectRaw('user_id');

        $result = $this->users()
            ->query()
            ->whereNotInSubquery('id', $subQuery)
            ->get();

        $this->assertCount(2, $result);
    }

    // ── toSql output ─────────────────────────────────────────────────────────

    public function testWhereInSubqueryToSqlContainsInKeyword(): void
    {
        $subQuery = $this->orders()->query()->selectRaw('user_id');
        $sql      = $this->users()->query()->whereInSubquery('id', $subQuery)->toSql();

        $this->assertStringContainsString(' IN (', $sql);
        $this->assertStringContainsString('user_id', $sql);
    }

    public function testWhereNotInSubqueryToSqlContainsNotInKeyword(): void
    {
        $subQuery = $this->orders()->query()->selectRaw('user_id');
        $sql      = $this->users()->query()->whereNotInSubquery('id', $subQuery)->toSql();

        $this->assertStringContainsString('NOT IN (', $sql);
        $this->assertStringContainsString('user_id', $sql);
    }
}

// ── DataStore stubs ───────────────────────────────────────────────────────────

class SubqUserDataStore extends \Taphra\DataStore
{
    public $connection  = DataStoreSubqueryTest::CONN;
    public $objectName  = 'subq_users';
    public $primaryKey  = ['id' => null];
    public $tableName   = 'subq_users';
}

class SubqOrderDataStore extends \Taphra\DataStore
{
    public $connection  = DataStoreSubqueryTest::CONN;
    public $objectName  = 'subq_orders';
    public $primaryKey  = ['id' => null];
    public $tableName   = 'subq_orders';
}
