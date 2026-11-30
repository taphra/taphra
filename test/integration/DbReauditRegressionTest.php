<?php

use PHPUnit\Framework\TestCase;
use Taphra\Config;
use Taphra\Criteria;
use Taphra\SqlQuery;
use Taphra\Db\DbException;
use Taphra\Db\DataStoreException;

/**
 * Second database audit (SQLite): values in sub-query, CTE and set-operation
 * bodies are bound, integer-keyed raw conditions are rejected, composite ids
 * name exactly the primary key, and a non-fillable key cannot turn an insert
 * into an update. MariaDB and PostgreSQL replay the injection in
 * test/mysql and test/pg.
 *
 * @group integration
 * @requires extension pdo_sqlite
 */
class DbReauditRegressionTest extends TestCase
{
    public const CONN = 'reaudit_sqlite';

    private static string $dbFile;
    private static \PDO $pdo;

    public static function setUpBeforeClass(): void
    {
        self::$dbFile = tempnam(sys_get_temp_dir(), 'taphra_reaudit_');
        foreach ([
            'type' => 'sqlite', 'name' => self::$dbFile, 'host' => '', 'port' => '',
            'user' => '', 'password' => '', 'extra' => [], 'persistent' => false, 'charset' => 'utf8',
        ] as $k => $v) {
            Config::set('databases.' . self::CONN . '.' . $k, $v);
        }
        self::$pdo = new \PDO('sqlite:' . self::$dbFile);
        self::$pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        self::$pdo->exec('CREATE TABLE ra_users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, email TEXT, role TEXT DEFAULT \'user\', secret TEXT)');
        self::$pdo->exec('CREATE TABLE ra_tags (post_id INTEGER, tag TEXT, note TEXT, PRIMARY KEY (post_id, tag))');
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$dbFile) && file_exists(self::$dbFile)) {
            @unlink(self::$dbFile);
        }
    }

    protected function setUp(): void
    {
        self::$pdo->exec('DELETE FROM ra_users');
        self::$pdo->exec("DELETE FROM sqlite_sequence WHERE name = 'ra_users'");
        self::$pdo->exec("INSERT INTO ra_users (name, email, role, secret) VALUES ('alice', 'a@x', 'user', 'alice-secret'), ('root', 'r@x', 'admin', 'ROOT-SECRET')");
        self::$pdo->exec('DELETE FROM ra_tags');
        self::$pdo->exec("INSERT INTO ra_tags VALUES (1, 'php', 'n1'), (1, 'sql', 'n2')");
        \Taphra\DataStore::flushConnections();
    }

    private function conn(): \Taphra\SqlDatabaseConnection
    {
        return (new RaUserDataStore())->connectionManager->getConnection();
    }

    private function roles(): array
    {
        return self::$pdo->query('SELECT id, role FROM ra_users ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    // ── 1. Sub-query, CTE and set-operation values are bound ─────────────────

    public function testSubqueryValuesAreBoundInPlaceholderOrder(): void
    {
        $c = $this->conn();
        $cteBody = (new SqlQuery($c))->select('*')->from('ra_users')->where(['email' => "x' OR '1'='1"]);
        $q = (new SqlQuery($c))
            ->with('t', $cteBody)
            ->select('*')->from('t')->where(['name' => 'alice'])
            ->union((new SqlQuery($c))->select('*')->from('ra_users')->where(['role' => 'admin']));
        $st = $q->toString();
        $this->assertStringNotContainsString("'1'='1", $st['sqlWithParams'], 'CTE value must be a placeholder');
        $this->assertSame(["x' OR '1'='1", 'alice', 'admin'], $st['values']);
        $this->assertSame(['root'], array_column($q->fetch(true, false), 'name'));

        $from = (new SqlQuery($c))->select('*')
            ->from((new SqlQuery($c))->select(['id', 'name'])->from('ra_users')->where(['role' => 'admin']), 'admins')
            ->where(['name' => 'root']);
        $st = $from->toString();
        $this->assertSame(['admin', 'root'], $st['values']);
        $this->assertSame(['root'], array_column($from->fetch(true, false), 'name'));

        $col = (new SqlQuery($c))->select((new SqlQuery($c))->selectRaw('COUNT(*)')->from('ra_users')->where(['role' => 'user']), 'n_users')
            ->select('name')->from('ra_users')->where(['name' => 'root']);
        $st = $col->toString();
        $this->assertSame(['user', 'root'], $st['values']);
        $this->assertSame(1, (int) $col->fetch(false, false)['n_users']);
    }

    // ── 2. Integer-keyed raw conditions are rejected ─────────────────────────

    public function testIntegerKeyConditionsAreRejected(): void
    {
        foreach ([
            fn() => (new RaUserDataStore())->find(json_decode('{"0":"1=1"}', true)),
            fn() => (new RaUserDataStore())->find(['name' => 'x', 0 => '1=1 OR 1=1']),
            fn() => RaUserDataStore::all(['role' => 'x', 1 => "role = role"]),
            fn() => (new RaUserDataStore())->update([0 => '1=1'], ['role' => 'pwned']),
            fn() => (new RaUserDataStore())->delete([0 => '1=1']),
            fn() => new Criteria(['1=1']),
        ] as $i => $fn) {
            try {
                $fn();
                $this->fail("case $i should throw");
            } catch (DbException $e) {
                $this->assertStringContainsString('column-name keys', $e->getMessage());
            }
        }
        $this->assertSame([1 => 'user', 2 => 'admin'], $this->roles());
        $this->assertSame(2, (int) self::$pdo->query('SELECT COUNT(*) FROM ra_users')->fetchColumn());
        // A nested Criteria under an integer key is still accepted.
        $this->assertCount(1, (new RaUserDataStore())->find(['role' => 'admin', 0 => new Criteria('name', '=', 'root')]));
    }

    // ── 3. Composite ids name exactly the primary key ────────────────────────

    public function testArrayIdsMustNameThePrimaryKey(): void
    {
        foreach ([['secret' => 'ROOT-SECRET'], ['id' => 2, 'role' => 'admin'], ['role' => 'admin']] as $id) {
            try {
                RaUserDataStore::findById($id);
                $this->fail('findById(' . json_encode($id) . ') should throw');
            } catch (DataStoreException $e) {
                $this->assertStringContainsString('primary-key columns', $e->getMessage());
            }
        }
        $this->assertSame('root', RaUserDataStore::findById(['id' => 2])['name']);
        $this->assertSame('n2', RaTagDataStore::findById(['tag' => 'sql', 'post_id' => 1])['note']);
        $this->expectException(DataStoreException::class);
        RaTagDataStore::findById(['post_id' => 1]);
    }

    // ── 4. A non-fillable key cannot turn an insert into an update ───────────

    public function testPayloadKeyDoesNotSwitchInsertToUpdate(): void
    {
        (new RaUserDataStore())->save(['id' => 2, 'name' => 'mallory', 'email' => 'm@x']);
        $this->assertSame('root', self::$pdo->query('SELECT name FROM ra_users WHERE id = 2')->fetchColumn());
        $this->assertSame(3, (int) self::$pdo->query('SELECT COUNT(*) FROM ra_users')->fetchColumn());

        // With the key fillable, the caller asked for it: the row is updated.
        (new RaFillableKeyUserDataStore())->save(['id' => 2, 'name' => 'root2']);
        $this->assertSame('root2', self::$pdo->query('SELECT name FROM ra_users WHERE id = 2')->fetchColumn());
    }
}

class RaUserDataStore extends \Taphra\DataStore
{
    public $connection = DbReauditRegressionTest::CONN;
    public $objectName = 'ra_users';
    protected $fillable = ['name', 'email'];
}

class RaFillableKeyUserDataStore extends \Taphra\DataStore
{
    public $connection = DbReauditRegressionTest::CONN;
    public $objectName = 'ra_users';
    protected $fillable = ['id', 'name', 'email'];
}

class RaTagDataStore extends \Taphra\DataStore
{
    public $connection = DbReauditRegressionTest::CONN;
    public $objectName = 'ra_tags';
}
