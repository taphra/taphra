<?php

use PHPUnit\Framework\TestCase;
use Taphra\SqlDatabaseConnection;
use Taphra\SqlQuery;

/**
 * Integration tests for DataStore against SQLite.
 *
 * Requires the pdo_sqlite PHP extension.
 * In CI: `apt-get install php-sqlite3` or add pdo_sqlite to the container.
 *
 * @group integration
 * @requires extension pdo_sqlite
 */
class DataStoreSqliteTest extends TestCase
{
    private static \PDO $pdo;

    public static function setUpBeforeClass(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            return; // @requires annotation handles the skip
        }

        self::$pdo = new \PDO('sqlite::memory:');
        self::$pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

        self::$pdo->exec(<<<SQL
            CREATE TABLE test_items (
                id    INTEGER PRIMARY KEY AUTOINCREMENT,
                name  TEXT    NOT NULL,
                value INTEGER NOT NULL DEFAULT 0
            )
        SQL);
    }

    // -----------------------------------------------------------------------
    // Raw SqlDatabaseConnection wrapping the in-memory SQLite PDO
    // -----------------------------------------------------------------------

    public function testConnectionQueryWithBoundParams(): void
    {
        $conn = new SqlDatabaseConnection();
        $conn->connect('sqlite', '', 0, ':memory:', 'utf8', '', '', '', false);
        $conn->execute('CREATE TABLE q (id INTEGER PRIMARY KEY, name TEXT, score INTEGER)');
        $conn->execute('INSERT INTO q (name, score) VALUES (?, ?)', ['ann', 5]);
        $conn->execute('INSERT INTO q (name, score) VALUES (?, ?)', ['bob', 9]);

        $rows = $conn->query('SELECT name FROM q WHERE score > ? ORDER BY name', true, false, [6]);
        $this->assertSame([['name' => 'bob']], $rows);

        $one = $conn->query('SELECT name FROM q WHERE name = ?', false, false, ['ann']);
        $this->assertSame('ann', $one['name']);
    }

    public function testWriteAfterAFailedStatementSucceeds(): void
    {
        $conn = new SqlDatabaseConnection();
        $conn->connect('sqlite', '', 0, ':memory:', 'utf8', '', '', '', false);
        $conn->execute('CREATE TABLE w (id INTEGER PRIMARY KEY, a TEXT)');
        try {
            (new SqlQuery($conn))->insert('missing_table', ['a' => 'x'])->execute();
            $this->fail('the insert into a missing table should fail');
        } catch (\Taphra\Db\DbException $e) {
            $this->assertStringContainsString('missing_table', $e->getMessage());
        }
        // The next write used to fail with the previous statement's error.
        $this->assertTrue((new SqlQuery($conn))->insert('w', ['a' => 'y'])->execute());
        $this->assertSame(1, (int) $conn->query('SELECT COUNT(*) AS c FROM w', false, false)['c']);
    }

    public function testDeleteWithArrayCriteriaValueBindsJsonNotFirstElement(): void
    {
        $conn = new SqlDatabaseConnection();
        $conn->connect('sqlite', '', 0, ':memory:', 'utf8', '', '', '', false);
        $conn->execute('CREATE TABLE j (id INTEGER PRIMARY KEY, meta TEXT)');
        (new SqlQuery($conn))->insert('j', ['meta' => ['k' => 'v']])->execute();
        $this->assertSame(1, (int) $conn->query('SELECT COUNT(*) AS c FROM j', false, false)['c']);

        (new SqlQuery($conn))->delete('j')->where(new \Taphra\Criteria('meta', '=', ['k' => 'v']))->execute();
        $this->assertSame(0, (int) $conn->query('SELECT COUNT(*) AS c FROM j', false, false)['c'], 'array criteria value must bind as JSON text');
    }

    public function testGetSchemaReportsGeneratedColumnsOnSqlite(): void
    {
        $conn = new SqlDatabaseConnection();
        $conn->connect('sqlite', '', 0, ':memory:', 'utf8', '', '', '', false);
        $conn->execute('CREATE TABLE g (id INTEGER PRIMARY KEY, a TEXT, u TEXT GENERATED ALWAYS AS (upper(a)) STORED, v TEXT GENERATED ALWAYS AS (lower(a)) VIRTUAL)');
        $schema = $conn->getSchema('g');
        $this->assertSame(['id', 'a', 'u', 'v'], array_keys($schema));
        $this->assertFalse($schema['a']['isGenerated']);
        $this->assertTrue($schema['u']['isGenerated']);
        $this->assertTrue($schema['v']['isGenerated']);
        $this->assertTrue($schema['id']['isPrimary']);
    }

    public function testRawPdoInsertAndSelect(): void
    {
        self::$pdo->exec("INSERT INTO test_items (name, value) VALUES ('alpha', 1)");
        $row = self::$pdo->query("SELECT * FROM test_items WHERE name='alpha'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('alpha', $row['name']);
        $this->assertSame(1, (int) $row['value']);
    }

    public function testRawPdoUpdate(): void
    {
        self::$pdo->exec("INSERT INTO test_items (name, value) VALUES ('beta', 2)");
        self::$pdo->exec("UPDATE test_items SET value=99 WHERE name='beta'");
        $row = self::$pdo->query("SELECT value FROM test_items WHERE name='beta'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(99, (int) $row['value']);
    }

    public function testRawPdoDelete(): void
    {
        self::$pdo->exec("INSERT INTO test_items (name, value) VALUES ('gamma', 3)");
        $deleted = self::$pdo->exec("DELETE FROM test_items WHERE name='gamma'");
        $this->assertSame(1, $deleted);
    }

    public function testRawPdoFindCount(): void
    {
        self::$pdo->exec("DELETE FROM test_items");
        self::$pdo->exec("INSERT INTO test_items (name, value) VALUES ('x', 1), ('y', 2), ('z', 3)");
        $count = self::$pdo->query("SELECT COUNT(*) FROM test_items")->fetchColumn();
        $this->assertSame(3, (int) $count);
    }

    // -----------------------------------------------------------------------
    // SqlQuery builder against SQLite
    // -----------------------------------------------------------------------

    public function testSqlQuerySelectBuildsCorrectSql(): void
    {
        // SqlQuery is a query builder — test the SQL string it produces
        $conn  = new SqlDatabaseConnection('sqlite', '', 0, ':memory:', '', '', 'sqlite');
        $query = new SqlQuery($conn);
        $sql   = (string) $query->select('id, name')->from('test_items');
        $this->assertStringContainsString('SELECT', strtoupper($sql));
        $this->assertStringContainsString('test_items', $sql);
    }

    public function testSqlQueryWhereClause(): void
    {
        $conn  = new SqlDatabaseConnection('sqlite', '', 0, ':memory:', '', '', 'sqlite');
        $query = new SqlQuery($conn);
        $sql   = (string) $query->select('*')->from('items')->where('id = 1');
        $this->assertStringContainsString('WHERE', strtoupper($sql));
    }

    // -----------------------------------------------------------------------
    // DataStore::upsert() — SQLite INSERT OR REPLACE
    // -----------------------------------------------------------------------

    public function testUpsertInsertsNewRow(): void
    {
        $ds  = $this->makeDs();
        $pdo = new \PDO('sqlite:' . self::$upsertDbFile);
        $pdo->exec("DELETE FROM upsert_items WHERE name = 'upsert_new'");

        $ds->upsert(['name' => 'upsert_new', 'value' => 42], ['name']);

        $row = $pdo->query("SELECT value FROM upsert_items WHERE name='upsert_new'")
                   ->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(42, (int) $row['value']);
    }

    public function testUpsertUpdatesExistingRow(): void
    {
        $ds  = $this->makeDs();
        $pdo = new \PDO('sqlite:' . self::$upsertDbFile);
        $pdo->exec("DELETE FROM upsert_items WHERE name = 'upsert_upd'");
        $pdo->exec("INSERT INTO upsert_items (name, value) VALUES ('upsert_upd', 1)");

        $ds->upsert(['name' => 'upsert_upd', 'value' => 99], ['name']);

        $row = $pdo->query("SELECT value FROM upsert_items WHERE name='upsert_upd'")
                   ->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(99, (int) $row['value']);
    }

    public function testUpsertWithExplicitUpdateColumns(): void
    {
        $ds  = $this->makeDs();
        $pdo = new \PDO('sqlite:' . self::$upsertDbFile);
        $pdo->exec("DELETE FROM upsert_items WHERE name = 'upsert_cols'");
        $pdo->exec("INSERT INTO upsert_items (name, value) VALUES ('upsert_cols', 5)");

        // Only 'value' listed in updateColumns — name stays unchanged on conflict
        $ds->upsert(['name' => 'upsert_cols', 'value' => 77], ['name'], ['value']);

        $row = $pdo->query("SELECT name, value FROM upsert_items WHERE name='upsert_cols'")
                   ->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('upsert_cols', $row['name']);
        $this->assertSame(77, (int) $row['value']);
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /** SQLite file shared by all upsert tests; created on first call. */
    private static ?string $upsertDbFile = null;
    private const UPSERT_CONN = 'sqlite_upsert_test';

    private static function ensureUpsertDb(): void
    {
        if (self::$upsertDbFile !== null) {
            return;
        }
        self::$upsertDbFile = tempnam(sys_get_temp_dir(), 'tphr_upsert_');
        \Taphra\Config::set('databases.' . self::UPSERT_CONN . '.type',       'sqlite');
        \Taphra\Config::set('databases.' . self::UPSERT_CONN . '.name',       self::$upsertDbFile);
        \Taphra\Config::set('databases.' . self::UPSERT_CONN . '.host',       '');
        \Taphra\Config::set('databases.' . self::UPSERT_CONN . '.port',       '');
        \Taphra\Config::set('databases.' . self::UPSERT_CONN . '.user',       '');
        \Taphra\Config::set('databases.' . self::UPSERT_CONN . '.password',   '');
        \Taphra\Config::set('databases.' . self::UPSERT_CONN . '.extra',      []);
        \Taphra\Config::set('databases.' . self::UPSERT_CONN . '.persistent', false);
        \Taphra\Config::set('databases.' . self::UPSERT_CONN . '.charset',    'utf8');

        $pdo = new \PDO('sqlite:' . self::$upsertDbFile);
        $pdo->exec('CREATE TABLE upsert_items (
            name  TEXT    PRIMARY KEY,
            value INTEGER NOT NULL DEFAULT 0
        )');
    }

    private function makeDs(): \Taphra\DataStore
    {
        self::ensureUpsertDb();
        $conn = self::UPSERT_CONN;
        return new class($conn) extends \Taphra\DataStore {
            public $objectName = 'upsert_items';
            public function __construct(string $c) {
                $this->connection = $c;
                parent::__construct();
            }
        };
    }
}
