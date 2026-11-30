<?php

use PHPUnit\Framework\TestCase;
use Taphra\Config;
use Taphra\Criteria;
use Taphra\QueryLog;
use Taphra\SqlQuery;
use Taphra\Db\DbException;
use Taphra\Db\DataStoreException;
use Taphra\Db\RecordNotFoundException;
use Taphra\Http\ListQuery;

/**
 * Regression tests for the database-layer security audit (SQLite).
 *
 * Every test here failed before the fix: values interpolated into SQL, array
 * ids and condition keys turned into SQL, primary-key values pasted unquoted
 * into UPDATE/DELETE, raw identifiers, operators and LIMIT values, mass
 * assignment through save(), and the CrudController actions.
 *
 * The same attacks run against PostgreSQL in test/pg/PgSecurityRegressionTest.php
 * and against MariaDB in test/mysql/MysqlSecurityRegressionTest.php.
 *
 * @group integration
 * @requires extension pdo_sqlite
 */
class DbSecurityRegressionTest extends TestCase
{
    public const CONN = 'dbfix_sqlite';

    private static string $dbFile;
    private static \PDO $pdo;

    public static function setUpBeforeClass(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            return;
        }
        self::$dbFile = tempnam(sys_get_temp_dir(), 'taphra_dbfix_');
        foreach ([
            'type' => 'sqlite', 'name' => self::$dbFile, 'host' => '', 'port' => '',
            'user' => '', 'password' => '', 'extra' => [], 'persistent' => false, 'charset' => 'utf8',
        ] as $k => $v) {
            Config::set('databases.' . self::CONN . '.' . $k, $v);
        }
        self::$pdo = new \PDO('sqlite:' . self::$dbFile);
        self::$pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        self::$pdo->exec('CREATE TABLE dbfix_users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            email TEXT,
            role TEXT NOT NULL DEFAULT \'user\',
            is_admin INTEGER NOT NULL DEFAULT 0,
            secret TEXT,
            meta TEXT,
            deleted_at TEXT NULL
        )');
        self::$pdo->exec('CREATE TABLE dbfix_pages (slug TEXT PRIMARY KEY, title TEXT, owner INTEGER)');
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$dbFile) && file_exists(self::$dbFile)) {
            @unlink(self::$dbFile);
        }
    }

    protected function setUp(): void
    {
        self::$pdo->exec('DELETE FROM dbfix_users');
        self::$pdo->exec("DELETE FROM sqlite_sequence WHERE name = 'dbfix_users'");
        self::$pdo->exec("INSERT INTO dbfix_users (name, email, role, is_admin, secret, meta) VALUES
            ('alice', 'a@x', 'user', 0, 'alice-secret', '{\"color\":\"blue\",\"tags\":[\"x\",\"y\"],\"size\":{\"w\":3}}'),
            ('bob',   'b@x', 'user', 0, 'bob-secret',   '{\"color\":\"red\",\"tags\":[\"z\"],\"size\":{\"w\":5}}'),
            ('root',  'r@x', 'admin', 1, 'ROOT-SECRET', '{\"color\":\"green\",\"tags\":[],\"size\":{\"w\":9}}'),
            ('a_b',   'ab@x', 'user', 0, 's4', '{}'),
            ('a%c',   'ac@x', 'user', 0, 's5', '{}')");
        self::$pdo->exec('DELETE FROM dbfix_pages');
        self::$pdo->exec("INSERT INTO dbfix_pages VALUES ('a', 'A', 1), ('b', 'B', 2), ('c', 'C', 3)");
        \Taphra\DataStore::flushConnections();
        $_GET = [];
        $_POST = [];
    }

    protected function tearDown(): void
    {
        QueryLog::disable();
        QueryLog::reset();
        $_GET = [];
        $_POST = [];
    }

    private function roles(): array
    {
        return self::$pdo->query('SELECT id, role FROM dbfix_users ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    private function userCount(): int
    {
        return (int) self::$pdo->query('SELECT COUNT(*) FROM dbfix_users')->fetchColumn();
    }

    /** Run $fn and return the SQL text of every statement it executed. */
    private function capturedSql(callable $fn): array
    {
        QueryLog::reset();
        QueryLog::enable();
        try {
            $fn();
        } finally {
            QueryLog::disable();
        }
        return array_column(QueryLog::all(), 'sql');
    }

    // ── C3: builder values are bound, never interpolated ─────────────────────

    public function testWhereValueIsBoundNotWrittenIntoTheSql(): void
    {
        $payload = "nobody' OR 1=1 --";
        $rows = null;
        $sql = $this->capturedSql(function () use ($payload, &$rows) {
            $rows = DbFixUserDataStore::where('email', $payload)->get();
        });
        $this->assertCount(0, $rows);
        $this->assertNotEmpty($sql);
        foreach ($sql as $s) {
            $this->assertStringNotContainsString('OR 1=1', $s, 'the value must be a bound parameter');
        }
        $this->assertStringContainsString('?', implode("\n", $sql));
    }

    public function testUnionPayloadThroughWhereReturnsNothing(): void
    {
        $payload = "x' UNION SELECT id,name,email,role,is_admin,secret,meta,deleted_at FROM dbfix_users WHERE role='admin' --";
        $sql = $this->capturedSql(function () use ($payload) {
            $this->assertCount(0, DbFixUserDataStore::where('email', $payload)->get());
        });
        $this->assertStringNotContainsString('UNION', implode("\n", $sql));
    }

    public function testWhereInOrWhereAndComplexPathBindValues(): void
    {
        $payload = "x') OR 1=1 --";
        $sql = $this->capturedSql(function () use ($payload) {
            $this->assertCount(0, (new DbFixUserDataStore())->query()->whereIn('email', [$payload])->get());
            $this->assertSame(0, (new DbFixUserDataStore())->query()->where('email', $payload)->count());
            $this->assertCount(1, (new DbFixUserDataStore())->query()->where('name', 'alice')->orWhere('email', $payload)->get());
            $this->assertCount(0, (new DbFixUserDataStore())->query()->where('email', $payload)->groupBy('role')->get());
        });
        $this->assertStringNotContainsString('OR 1=1', implode("\n", $sql));
    }

    public function testToSqlInlinesValuesAsSafeLiterals(): void
    {
        $sql = DbFixUserDataStore::where('email', "it's")->toSql();
        $this->assertStringContainsString("'it''s'", $sql);
        $this->assertStringNotContainsString("\\'", $sql);
    }

    public function testWhereInSubqueryBindsTheSubqueryValues(): void
    {
        $sub  = (new DbFixUserDataStore())->query()->selectRaw('id')->where('email', "x' OR '1'='1");
        $rows = (new DbFixUserDataStore())->query()->whereInSubquery('id', $sub)->get();
        $this->assertCount(0, $rows);

        $sub  = (new DbFixUserDataStore())->query()->selectRaw('id')->where('role', 'admin');
        $rows = (new DbFixUserDataStore())->query()->whereInSubquery('id', $sub)->get();
        $this->assertSame(['root'], array_column($rows->toArray(), 'name'));
    }

    public function testListQueryFixedWhereIsBound(): void
    {
        $sql = $this->capturedSql(function () {
            $rows = ListQuery::fromRequest()->where('name', "zz' OR 1=1 --")->apply(new DbFixUserDataStore())->get();
            $this->assertCount(0, $rows);
        });
        $this->assertStringNotContainsString('OR 1=1', implode("\n", $sql));
    }

    // ── C4: array selectors in DELETE/UPDATE are bound criteria ──────────────

    public function testDeleteWithArraySelectorDeletesOnlyTheMatchingRow(): void
    {
        $this->assertSame(1, (int) (new DbFixUserDataStore())->delete(['id' => '2']));
        $this->assertSame(4, $this->userCount());
        $this->assertSame([], (new DbFixUserDataStore())->find(['id' => 2])->toArray());
    }

    public function testDeleteWithExpressionIdDeletesNothing(): void
    {
        foreach (['+1-id', '1||1', '1 OR 1=1', '0 OR id'] as $id) {
            (new DbFixUserDataStore())->delete(['id' => $id]);
        }
        $this->assertSame(5, $this->userCount());
    }

    public function testDeleteWithEmptyArraySelectorThrowsInsteadOfWhere(): void
    {
        $conn = (new DbFixUserDataStore())->connectionManager->getConnection();
        $this->expectException(DbException::class);
        try {
            (new SqlQuery($conn))->delete('dbfix_users', [])->execute();
        } finally {
            $this->assertSame(5, $this->userCount());
        }
    }

    // ── H6: primary-key values are bound in UPDATE/DELETE ────────────────────

    public function testRowSaveWithTamperedPrimaryKeyUpdatesOnlyTheLoadedRow(): void
    {
        $row = DbFixUserDataStore::findById(1);
        $row->id   = '1 OR 1=1';
        $row->role = 'admin';
        $row->save();
        $this->assertSame([1 => 'admin', 2 => 'user', 3 => 'admin', 4 => 'user', 5 => 'user'], $this->roles());
    }

    public function testRowSaveWritesNonFillableAttributes(): void
    {
        // Attributes set in code are trusted: $fillable only filters payloads.
        $row = DbFixUserDataStore::findById(2);
        $row->role = 'editor';
        $this->assertNotFalse($row->save());
        $this->assertSame('editor', $this->roles()[2]);
        $row->delete();
        $this->assertSame(4, $this->userCount());
    }

    public function testRowRefreshFindsTheRow(): void
    {
        $row = DbFixUserDataStore::findById(3);
        $row->name = 'changed-in-memory';
        $this->assertSame('root', $row->refresh()->name);
    }

    public function testLegacyEqualsPrefixSelectorIsBound(): void
    {
        (new DbFixOpenUserDataStore())->update(['id' => '=' . '1 OR 1=1'], ['role' => 'admin']);
        $this->assertSame([1 => 'user', 2 => 'user', 3 => 'admin', 4 => 'user', 5 => 'user'], $this->roles());

        (new DbFixOpenUserDataStore())->update(['id' => '=2'], ['role' => 'editor']);
        $this->assertSame('editor', $this->roles()[2]);
    }

    public function testSaveWorksForStringKeyedTables(): void
    {
        $ds = new DbFixPageDataStore();
        $ds->save(['slug' => 'b', 'title' => 'Bee']);
        $titles = self::$pdo->query('SELECT slug, title FROM dbfix_pages ORDER BY slug')->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->assertSame(['a' => 'A', 'b' => 'Bee', 'c' => 'C'], $titles);

        $ds->save(['slug' => "a' OR '1'='1", 'title' => 'x']);
        $titles = self::$pdo->query('SELECT slug, title FROM dbfix_pages ORDER BY slug')->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->assertSame(['a' => 'A', 'b' => 'Bee', 'c' => 'C'], $titles, 'a quoted key value matches no row');
    }

    public function testActiveRecordDeleteUsesTheKey(): void
    {
        $ds = new DbFixOpenUserDataStore();
        $ds->read(4);
        $this->assertNotFalse($ds->delete());
        $this->assertSame(4, $this->userCount());
    }

    // ── H8: array ids and condition keys never become SQL ────────────────────

    public function testFindByIdRejectsListIds(): void
    {
        $this->expectException(DataStoreException::class);
        DbFixUserDataStore::findById(['1=1 ORDER BY is_admin DESC --']);
    }

    public function testFindByIdRejectsExpressionKeys(): void
    {
        $this->expectException(DataStoreException::class);
        DbFixUserDataStore::findById(['role=\'admin\' OR id' => '1']);
    }

    public function testReadRejectsListIds(): void
    {
        $this->expectException(DataStoreException::class);
        (new DbFixUserDataStore())->read(['1=1 ORDER BY id DESC --']);
    }

    public function testFindRejectsConditionKeysThatAreNotColumns(): void
    {
        $this->expectException(DbException::class);
        (new DbFixUserDataStore())->find(['is_admin=1 OR name' => 'x']);
    }

    public function testConditionKeysWithOperatorsStillWork(): void
    {
        $ds = new DbFixUserDataStore();
        $this->assertSame(['root'], array_column($ds->find(['is_admin >' => 0])->toArray(), 'name'));
        $this->assertSame(['alice', 'bob'], array_column($ds->find(['name in' => ['alice', 'bob']], 0, 0, 'id', 'ASC')->toArray(), 'name'));
        $this->assertCount(3, $ds->find(['name not in' => ['alice', 'bob']]));
        $this->assertSame('root', DbFixUserDataStore::findById(['id' => 3])['name']);
    }

    public function testChainedSqlQueryWhereCallsAreAnded(): void
    {
        $conn = (new DbFixUserDataStore())->connectionManager->getConnection();
        (new SqlQuery($conn))
            ->update('dbfix_users', ['role' => 'archived'])
            ->where(new Criteria('role', '=', 'admin'))
            ->where(new Criteria('name', '=', 'bob'))
            ->execute();
        // admin AND bob matches nothing; the second where() used to replace the first.
        $this->assertSame([1 => 'user', 2 => 'user', 3 => 'admin', 4 => 'user', 5 => 'user'], $this->roles());
    }

    // ── M7: JSON paths are validated ─────────────────────────────────────────

    public function testJsonPathRejectsInjectedPath(): void
    {
        $this->expectException(DataStoreException::class);
        DbFixUserDataStore::jsonPath('meta', "color' = 'x' OR 1=1 --", '=', 'blue')->get();
    }

    public function testJsonHasAndOrderByJsonRejectInjectedPaths(): void
    {
        foreach ([
            fn() => DbFixUserDataStore::jsonHas('meta', "color') OR 1=1 --")->get(),
            fn() => DbFixUserDataStore::orderByJson('meta', "color'), (SELECT 1) --", 'asc')->get(),
            fn() => DbFixUserDataStore::jsonPath('meta"; --', 'color', '=', 'x')->get(),
        ] as $i => $fn) {
            try {
                $fn();
                $this->fail("case $i should throw");
            } catch (DataStoreException $e) {
                $this->assertStringContainsString('Invalid JSON', $e->getMessage());
            }
        }
    }

    public function testValidJsonPathsWork(): void
    {
        $this->assertSame(['alice'], array_column(DbFixUserDataStore::jsonPath('meta', 'color', '=', 'blue')->get()->toArray(), 'name'));
        $this->assertSame(['root'], array_column(DbFixUserDataStore::jsonPath('meta', 'size.w', '>', 6)->get()->toArray(), 'name'));
        $this->assertSame(['alice'], array_column(DbFixUserDataStore::jsonPath('meta', 'tags.1', '=', 'y')->get()->toArray(), 'name'));
        $this->assertCount(3, DbFixUserDataStore::jsonHas('meta', 'color')->get());
        $this->assertSame(['root', 'bob', 'alice'], array_column(
            DbFixUserDataStore::jsonHas('meta', 'size.w')->orderByJson('meta', 'size.w', 'desc')->get()->toArray(), 'name'
        ));
    }

    // ── M8: identifiers, operators, LIMIT/OFFSET ─────────────────────────────

    public function testOrderByRejectsExpressions(): void
    {
        $this->expectException(DataStoreException::class);
        (new DbFixUserDataStore())->query()->orderBy("(CASE WHEN (SELECT is_admin FROM dbfix_users WHERE id=3) THEN name ELSE email END)");
    }

    public function testFindOrderFieldRejectsExpressions(): void
    {
        $this->expectException(DbException::class);
        (new DbFixUserDataStore())->find([], 0, 0, '(SELECT secret FROM dbfix_users LIMIT 1)', 'ASC');
    }

    public function testFindOrderDirectionRejectsSql(): void
    {
        $this->expectException(DbException::class);
        (new DbFixUserDataStore())->find([], 0, 0, 'name', 'ASC, (SELECT 1)');
    }

    public function testOrderingStillWorks(): void
    {
        $ds = new DbFixUserDataStore();
        $this->assertSame(['root', 'a%c', 'a_b', 'bob', 'alice'], array_column($ds->query()->orderBy('is_admin', 'desc')->orderBy('id', 'desc')->get()->toArray(), 'name'));
        $this->assertSame(['a%c', 'a_b'], array_column($ds->query()->orderBy('id', 'desc')->limit(2)->get()->toArray(), 'name'));
        $this->assertSame('root', $ds->find([], 1, 0, 'dbfix_users.is_admin DESC, id', 'ASC')->first()['name']);
        $this->assertSame('a%c', $ds->find([], 1, 0, 'id', 'desc')->first()['name']);
    }

    public function testCriteriaRejectsOperatorThatCarriesSql(): void
    {
        $this->expectException(DbException::class);
        (new DbFixUserDataStore())->find(new Criteria('name', "= 'x' OR 1=1 OR name =", 'alice'));
    }

    public function testBuilderWhereRejectsOperatorThatCarriesSql(): void
    {
        $this->expectException(DbException::class);
        (new DbFixUserDataStore())->query()->where('name', "= 'x' OR 1=1 OR name =", 'alice');
    }

    public function testFindLimitAndOffsetAreIntegers(): void
    {
        $rows = (new DbFixUserDataStore())->find([], "1 OFFSET (SELECT CASE WHEN 1=1 THEN 0 ELSE 1 END)");
        $this->assertCount(1, $rows);
        $rows = (new DbFixUserDataStore())->find([], 2, '1; DROP TABLE dbfix_users');
        $this->assertCount(2, $rows);
        $this->assertSame(5, $this->userCount());
    }

    public function testGroupByIsQuotedAndRejectsSql(): void
    {
        $rows = (new DbFixUserDataStore())->query()->selectRaw('role, COUNT(*) AS c')->groupBy('role')->orderBy('role')->get();
        $this->assertSame(['admin' => 1, 'user' => 4], array_column($rows->toArray(), 'c', 'role'));

        $this->expectException(DataStoreException::class);
        (new DbFixUserDataStore())->query()->groupBy('role) UNION SELECT secret FROM dbfix_users --');
    }

    // ── M9: column keys are quoted, $fillable / $guarded honoured ───────────

    public function testInsertRejectsColumnKeyThatCarriesSql(): void
    {
        $this->expectException(DbException::class);
        $this->expectExceptionMessage('Invalid column name');
        (new DbFixOpenUserDataStore())->insert(['name","role' => 'mallory', 'email' => 'admin']);
    }

    public function testSaveHonoursFillable(): void
    {
        $id = (new DbFixUserDataStore())->save(['name' => 'eve', 'email' => 'e@x', 'role' => 'admin', 'is_admin' => 1]);
        $row = self::$pdo->query("SELECT id, role, is_admin FROM dbfix_users WHERE name = 'eve'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('user', $row['role']);
        $this->assertSame(0, (int) $row['is_admin']);
        $this->assertSame((int) $row['id'], (int) $id);

        // A key that is not fillable cannot turn the insert into an UPDATE of that row.
        (new DbFixUserDataStore())->save(['id' => 2, 'name' => 'bobby', 'email' => 'bb@x', 'role' => 'admin']);
        $this->assertSame('user', $this->roles()[2]);
        $this->assertSame('bob', self::$pdo->query('SELECT name FROM dbfix_users WHERE id = 2')->fetchColumn());
        $this->assertSame('user', self::$pdo->query("SELECT role FROM dbfix_users WHERE name = 'bobby'")->fetchColumn());
        $this->assertSame(7, $this->userCount());

        // update($key, $data) is the explicit way to update by key.
        (new DbFixUserDataStore())->update(['id' => 2], ['name' => 'bobby2', 'role' => 'admin']);
        $this->assertSame('bobby2', self::$pdo->query('SELECT name FROM dbfix_users WHERE id = 2')->fetchColumn());
        $this->assertSame('user', $this->roles()[2]);
    }

    public function testUpdateAndUpsertHonourGuarded(): void
    {
        (new DbFixGuardedUserDataStore())->update(['id' => 1], ['name' => 'al', 'role' => 'admin']);
        $this->assertSame('user', $this->roles()[1]);
        $this->assertSame('al', self::$pdo->query('SELECT name FROM dbfix_users WHERE id = 1')->fetchColumn());

        (new DbFixGuardedUserDataStore())->upsert(['id' => 1, 'name' => 'al2', 'role' => 'admin'], ['id']);
        $this->assertSame('user', $this->roles()[1]);
        $this->assertSame('al2', self::$pdo->query('SELECT name FROM dbfix_users WHERE id = 1')->fetchColumn());
    }

    /**
     * Final review: $guarded was compared case-sensitively, so {"ROLE":"admin"}
     * wrote the guarded role column (SQLite and MariaDB read ROLE as role).
     * Guarded names now match in any case, and a key that is not a column
     * spelled as in the schema is dropped.
     */
    public function testGuardedMatchesAnyCaseAndKeysMustBeExactColumns(): void
    {
        $ds = new DbFixGuardedUserDataStore();
        $this->assertFalse($ds->isFillable('ROLE'));
        $this->assertFalse($ds->isFillable('Is_Admin'));
        $this->assertFalse($ds->isFillable('NAME'), 'not spelled as the column');
        $this->assertFalse($ds->isFillable('nickname'), 'not a column');
        $this->assertTrue($ds->isFillable('name'));

        (new DbFixGuardedUserDataStore())->save(['name' => 'mallory', 'email' => 'm@x', 'ROLE' => 'admin', 'Is_Admin' => 1, 'nickname' => 'x']);
        $row = self::$pdo->query("SELECT role, is_admin FROM dbfix_users WHERE name = 'mallory'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(['role' => 'user', 'is_admin' => 0], ['role' => $row['role'], 'is_admin' => (int) $row['is_admin']]);

        (new DbFixGuardedUserDataStore())->update(['id' => 1], ['name' => 'al', 'ROLE' => 'admin', 'IS_ADMIN' => 1]);
        $this->assertSame('user', $this->roles()[1]);
        $this->assertSame('al', self::$pdo->query('SELECT name FROM dbfix_users WHERE id = 1')->fetchColumn());

        DbFixGuardedUserDataStore::create(['name' => 'trudy', 'email' => 't@x', 'ROLE' => 'admin']);
        $this->assertSame('user', self::$pdo->query("SELECT role FROM dbfix_users WHERE name = 'trudy'")->fetchColumn());
    }

    /**
     * Final review: firstOrCreate() and the create path of updateOrCreate()
     * wrote $data with forceFill(), so a body with role=admin created an
     * admin through a store whose $fillable leaves role out.
     */
    public function testFirstOrCreateAndUpdateOrCreateHonourFillableForTheData(): void
    {
        $created = (new DbFixUserDataStore())->firstOrCreate(['email' => 'y@x'], ['name' => 'yan', 'role' => 'admin', 'is_admin' => 1]);
        $this->assertSame('yan', $created['name']);
        $row = self::$pdo->query("SELECT name, role, is_admin FROM dbfix_users WHERE email = 'y@x'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(['yan', 'user', 0], [$row['name'], $row['role'], (int) $row['is_admin']]);

        (new DbFixUserDataStore())->updateOrCreate(['email' => 'z@x'], ['name' => 'zed', 'role' => 'admin', 'is_admin' => 1]);
        $row = self::$pdo->query("SELECT name, role, is_admin FROM dbfix_users WHERE email = 'z@x'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(['zed', 'user', 0], [$row['name'], $row['role'], (int) $row['is_admin']]);

        // The update path already filtered; it still does.
        (new DbFixUserDataStore())->updateOrCreate(['email' => 'a@x'], ['name' => 'alice2', 'role' => 'admin']);
        $this->assertSame('user', $this->roles()[1]);
        $this->assertSame('alice2', self::$pdo->query('SELECT name FROM dbfix_users WHERE id = 1')->fetchColumn());

        // Conditions come from code and are written as given.
        (new DbFixUserDataStore())->firstOrCreate(['email' => 'op@x', 'role' => 'operator'], ['name' => 'op']);
        $this->assertSame('operator', self::$pdo->query("SELECT role FROM dbfix_users WHERE email = 'op@x'")->fetchColumn());

        // A guarded store drops the guarded data keys in any case.
        (new DbFixGuardedUserDataStore())->firstOrCreate(['email' => 'g@x'], ['name' => 'gus', 'ROLE' => 'admin', 'secret' => 's']);
        $row = self::$pdo->query("SELECT role, secret FROM dbfix_users WHERE email = 'g@x'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(['user', null], [$row['role'], $row['secret']]);
    }

    public function testStoresWithoutFillableOrGuardedKeepWritingEveryField(): void
    {
        (new DbFixOpenUserDataStore())->save(['name' => 'svc', 'email' => 's@x', 'role' => 'admin']);
        $this->assertSame('admin', self::$pdo->query("SELECT role FROM dbfix_users WHERE name = 'svc'")->fetchColumn());
    }

    // ── L9: LIKE escaping, page overflow ─────────────────────────────────────

    public function testListQuerySearchMatchesWildcardsLiterally(): void
    {
        foreach (['_' => ['a_b'], '%' => ['a%c'], 'ali' => ['alice'], "x' OR 1=1 --" => [], '!' => [], '[' => []] as $term => $expected) {
            $_GET = ['search' => $term];
            $rows = ListQuery::fromRequest()->searchable(['name', 'email'])->apply(new DbFixUserDataStore())->get();
            $this->assertSame($expected, array_column($rows->toArray(), 'name'), "search for '$term'");
        }
    }

    public function testHugePageNumberDoesNotFail(): void
    {
        foreach (['1e20', '99999999999999999999', (string) PHP_INT_MAX, '-3', 'abc'] as $p) {
            $_GET = ['page' => $p];
            $page = ListQuery::fromRequest()->paginate(new DbFixUserDataStore(), 2);
            $this->assertSame(5, $page->total, "page=$p");
            $page = DbFixUserDataStore::paginate(2);
            $this->assertSame(5, $page->total, "static paginate page=$p");
        }
        $_GET = ['page' => ['1'], 'sort' => ['name']];
        $page = ListQuery::fromRequest()->sortable(['name'])->paginate(new DbFixUserDataStore(), 2);
        $this->assertSame(1, $page->currentPage);
    }

    public function testSchemaQuotesDefaultsAndIdentifiersWithoutAddslashes(): void
    {
        $conn   = (new DbFixOpenUserDataStore())->connectionManager->getConnection();
        $schema = new \Taphra\SchemaBuilder($conn);
        $schema->dropIfExists('dbfix_defaults');
        $schema->create('dbfix_defaults', function ($t) {
            $t->id();
            $t->string('quote')->default("it's");
            $t->string('slash')->default('a\\b');
            $t->string('odd"name')->nullable();
        });
        $conn->execute('INSERT INTO dbfix_defaults (id) VALUES (1)');
        $row = $conn->query('SELECT * FROM dbfix_defaults', false, false);
        $this->assertSame("it's", $row['quote']);
        $this->assertSame('a\\b', $row['slash']);
        $this->assertArrayHasKey('odd"name', $row);
        $schema->drop('dbfix_defaults');
    }

    // ── Soft deletes keep filtering builder queries ──────────────────────────

    public function testSoftDeleteFilterWrapsOrConditions(): void
    {
        self::$pdo->exec("UPDATE dbfix_users SET deleted_at = '2026-01-01' WHERE name = 'bob'");
        $rows = DbFixSoftUserDataStore::where('name', 'alice')->orWhere('name', 'bob')->get();
        $this->assertSame(['alice'], array_column($rows->toArray(), 'name'));

        $ds = new DbFixSoftUserDataStore();
        $ds->delete(new Criteria('id', '=', 1));
        $this->assertNotNull(self::$pdo->query('SELECT deleted_at FROM dbfix_users WHERE id = 1')->fetchColumn());
        $this->assertSame(5, $this->userCount());
    }

    // ── Standalone: findOrFail throws the db package's own exception ─────────

    public function testFindOrFailThrowsRecordNotFoundException(): void
    {
        $this->expectException(RecordNotFoundException::class);
        (new DbFixUserDataStore())->findOrFail(['id' => 404]);
    }

    // ── CrudController: all five actions work end to end ────────────────────

    private function crud(callable $fn): mixed
    {
        // RestController calls http_response_code(); PHPUnit has already written
        // output, so PHP warns that headers were sent. Not what is under test.
        set_error_handler(fn($no, $str) => str_contains($str, 'headers already sent') || str_contains($str, 'response code'), E_WARNING);
        $code = http_response_code();
        try {
            return $fn();
        } finally {
            // The status code is process-wide: put it back for later tests.
            http_response_code(is_int($code) ? $code : 200);
            restore_error_handler();
        }
    }

    public function testCrudIndexReturnsTransformedDataAndNoRawRowsInMeta(): void
    {
        $out = json_decode($this->crud(fn() => (new DbFixUserCrudController())->index()), true);
        $this->assertSame([1, 2, 3, 4, 5], array_column($out['data'], 'id'));
        $this->assertSame(['id', 'name'], array_keys($out['data'][0]));
        $this->assertArrayNotHasKey('items', $out['meta']);
        $this->assertSame(5, $out['meta']['total']);
        $this->assertStringNotContainsString('SECRET', json_encode($out));
    }

    public function testCrudIndexSearchAndSort(): void
    {
        $_GET = ['search' => 'a', 'sort' => 'name', 'dir' => 'desc'];
        $c = new DbFixUserCrudController();
        $c->search = ['name'];
        $c->sort   = ['name', 'id'];
        $out = json_decode($this->crud(fn() => $c->index()), true);
        $this->assertSame(['alice', 'a_b', 'a%c'], array_column($out['data'], 'name'));
    }

    public function testCrudShowStoreUpdateDestroy(): void
    {
        $c = new DbFixUserCrudController();

        $show = json_decode($this->crud(fn() => $c->show('3')), true);
        $this->assertSame(['id' => 3, 'name' => 'root'], $show);
        $this->assertSame(404, json_decode($this->crud(fn() => $c->show('999')), true)['status']);
        $this->assertSame(404, json_decode($this->crud(fn() => $c->show(['1=1'])), true)['status']);

        $_POST = ['name' => 'eve', 'email' => 'e@x', 'role' => 'admin', 'id' => 1];
        $stored = json_decode($this->crud(fn() => $c->store()), true);
        $this->assertSame('eve', $stored['name']);
        $this->assertSame(6, $stored['id']);
        $this->assertSame('user', $this->roles()[6]);
        $this->assertSame('eve', $c->stored['name'] ?? null);

        $_POST = ['name' => 'eve2', 'email' => 'e2@x', 'role' => 'admin'];
        $updated = json_decode($this->crud(fn() => $c->update('6')), true);
        $this->assertSame(['id' => 6, 'name' => 'eve2'], $updated);
        $this->assertSame('user', $this->roles()[6]);
        $this->assertSame('eve2', $c->updated['name'] ?? null);

        $this->assertSame('', $this->crud(fn() => $c->destroy('6')));
        $this->assertSame(5, $this->userCount());
        $this->assertSame('eve2', $c->destroyed['name'] ?? null);
    }

    public function testCrudDestroyWithExpressionIdDeletesNothing(): void
    {
        $c = new DbFixUserCrudController();
        foreach (['+1-id', '1 OR 1=1', '0) OR (1=1'] as $id) {
            $this->crud(fn() => $c->destroy($id));
        }
        $this->assertSame(5, $this->userCount());
    }
}

// ── Fixtures ────────────────────────────────────────────────────────────────

class DbFixUserDataStore extends \Taphra\DataStore
{
    public $connection = DbSecurityRegressionTest::CONN;
    public $objectName = 'dbfix_users';
    protected $fillable = ['name', 'email'];
}

/** Declares neither $fillable nor $guarded: every field is written (historical behaviour). */
class DbFixOpenUserDataStore extends \Taphra\DataStore
{
    public $connection = DbSecurityRegressionTest::CONN;
    public $objectName = 'dbfix_users';
}

class DbFixGuardedUserDataStore extends \Taphra\DataStore
{
    public $connection = DbSecurityRegressionTest::CONN;
    public $objectName = 'dbfix_users';
    protected $guarded = ['role', 'is_admin', 'secret'];
}

class DbFixSoftUserDataStore extends \Taphra\DataStore
{
    use \Taphra\Traits\SoftDeletes;
    public $connection = DbSecurityRegressionTest::CONN;
    public $objectName = 'dbfix_users';
}

class DbFixPageDataStore extends \Taphra\DataStore
{
    public $connection = DbSecurityRegressionTest::CONN;
    public $objectName = 'dbfix_pages';
    protected $fillable = ['slug', 'title'];
}

class DbFixUserResource extends \Taphra\ApiResource
{
    public function transform(array $row): array
    {
        return ['id' => isset($row['id']) ? (int) $row['id'] : null, 'name' => $row['name'] ?? null];
    }
}

class DbFixUserFormRequest extends \Taphra\FormRequest
{
    public function rules(): array { return ['name' => 'required', 'email' => 'required']; }
}

class DbFixUserCrudController extends \Taphra\CrudController
{
    public array $sort = [];
    public array $search = [];
    public ?array $stored = null;
    public ?array $updated = null;
    public ?array $destroyed = null;

    protected function datastoreClass(): string   { return DbFixUserDataStore::class; }
    protected function formRequestClass(): string { return DbFixUserFormRequest::class; }
    protected function resourceClass(): string    { return DbFixUserResource::class; }
    protected function sortable(): array          { return $this->sort; }
    protected function searchable(): array        { return $this->search; }
    protected function afterStore(array $row): void   { $this->stored = $row; }
    protected function afterUpdate(array $row): void  { $this->updated = $row; }
    protected function afterDestroy(array $row): void { $this->destroyed = $row; }
    protected function header(string $name, string $value): void {}
}
