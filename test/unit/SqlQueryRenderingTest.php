<?php

use PHPUnit\Framework\TestCase;
use Taphra\SqlQuery;
use Taphra\Database\MysqlAdapter;
use Taphra\Database\PostgreSqlAdapter;
use Taphra\Database\MssqlAdapter;
use Taphra\Database\SqliteAdapter;
use Taphra\Db\DbException;

/**
 * Unit tests for SqlQuery adapter SQL rendering — covering paths not exercised
 * by SqlQueryAdvancedTest:
 *
 *   1. CTE rendering  — WITH / WITH RECURSIVE prefix in MySQL, PG, MSSQL adapters
 *   2. INTERSECT / EXCEPT rendering — keyword appears in the generated SQL
 *
 * No live database connection is needed.  Sub-queries used inside CTEs and set
 * operations are anonymous SqlQuery subclasses whose toString() returns a fixed
 * string, avoiding the "connection required" guard.
 */
class SqlQueryRenderingTest extends TestCase
{
    // ── Adapter helpers ───────────────────────────────────────────────────────

    private function mysqlAdapter(): MysqlAdapter
    {
        return new class extends MysqlAdapter {
            public function __construct() {}
        };
    }

    private function pgAdapter(): PostgreSqlAdapter
    {
        return new class extends PostgreSqlAdapter {
            public function __construct() {}
        };
    }

    private function mssqlAdapter(): MssqlAdapter
    {
        return new class extends MssqlAdapter {
            public function __construct() {}
        };
    }

    private function sqliteAdapter(): SqliteAdapter
    {
        return new class extends SqliteAdapter {
            public function __construct() {}
        };
    }

    /** Outer SqlQuery with no live connection (FROM / SELECT only). */
    private function query(): SqlQuery
    {
        return new SqlQuery();
    }

    // ── Stub connections (typeId only) so toString($conn) picks the right adapter ──

    private function stubConnection(int $typeId, string $type): \Taphra\SqlDatabaseConnection
    {
        return new class($typeId, $type) extends \Taphra\SqlDatabaseConnection {
            public function __construct(int $tid, string $t) { $this->typeId = $tid; $this->type = $t; }
        };
    }

    private function pgConnection(): \Taphra\SqlDatabaseConnection
    {
        return $this->stubConnection(\Taphra\DatabaseConnection::CONNTYPE_POSTGRES, 'postgres');
    }

    private function mysqlConnection(): \Taphra\SqlDatabaseConnection
    {
        return $this->stubConnection(\Taphra\DatabaseConnection::CONNTYPE_MYSQL, 'mysql');
    }

    private function sqliteConnection(): \Taphra\SqlDatabaseConnection
    {
        return $this->stubConnection(\Taphra\DatabaseConnection::CONNTYPE_SQLITE, 'sqlite');
    }

    private function mssqlConnection(): \Taphra\SqlDatabaseConnection
    {
        return $this->stubConnection(\Taphra\DatabaseConnection::CONNTYPE_MSSQL, 'mssql');
    }

    // ── RETURNING ────────────────────────────────────────────────────────────

    public function testReturningRendersOnPostgresInsertUpdateDelete(): void
    {
        $ins = $this->query()->insert('posts', ['title' => 'a'])->returning(['id', 'created_at']);
        $this->assertStringEndsWith(' RETURNING "id", "created_at"', $ins->toString($this->pgConnection())['sqlWithParams']);

        $ups = $this->query()->upsert('posts', ['id' => 1, 'title' => 'a'], ['id'])->returning();
        $this->assertStringEndsWith(' RETURNING *', $ups->toString($this->pgConnection())['sqlWithParams']);

        $upd = $this->query()->update('posts', ['title' => 'b'], new \Taphra\Criteria('id', '=', 1))->returning('id');
        $sql = $upd->toString($this->pgConnection());
        $this->assertStringEndsWith(' RETURNING "id"', $sql['sqlWithParams'] ?? $sql['sql']);

        $del = $this->query()->delete('posts', new \Taphra\Criteria('id', '=', 1))->returning('id');
        $sql = $del->toString($this->pgConnection());
        $this->assertStringEndsWith(' RETURNING "id"', is_array($sql) ? ($sql['sqlWithParams'] ?? $sql['sql']) : $sql);
    }

    public function testReturningRendersOnSqlite(): void
    {
        $ins = $this->query()->insert('posts', ['title' => 'a'])->returning('id');
        $this->assertStringEndsWith(' RETURNING "id"', $ins->toString($this->sqliteConnection())['sqlWithParams']);
    }

    public function testReturningThrowsOnMysql(): void
    {
        $this->expectException(DbException::class);
        $this->expectExceptionMessageMatches('/RETURNING/');
        $this->query()->insert('posts', ['title' => 'a'])->returning('id')->toString($this->mysqlConnection());
    }

    // ── ON CONFLICT ... WHERE (partial unique index target) ──────────────────

    public function testOnConflictWhereRendersPartialTargetOnPostgres(): void
    {
        $sql = $this->query()
            ->upsert('users', ['email' => 'a@b.c', 'name' => 'A'], ['email'], ['name'])
            ->onConflictWhere('deleted_at IS NULL')
            ->toString($this->pgConnection());
        $this->assertSame(
            'INSERT INTO "users" ("email","name") VALUES (?,?) ON CONFLICT ("email") WHERE deleted_at IS NULL DO UPDATE SET "name" = EXCLUDED."name"',
            $sql['sqlWithParams']
        );
    }

    public function testOnConflictWhereIgnoredOnMysqlAndThrowsOnMssql(): void
    {
        $q = $this->query()->upsert('users', ['email' => 'a', 'name' => 'A'], ['email'], ['name'])->onConflictWhere('x IS NULL');
        $this->assertStringNotContainsString('WHERE', $q->toString($this->mysqlConnection())['sqlWithParams']);

        $this->expectException(DbException::class);
        $q->toString($this->mssqlConnection());
    }

    // ── orderByRaw ───────────────────────────────────────────────────────────

    public function testOrderByRawRendersAfterRegularOrderAndBindsLast(): void
    {
        foreach (['pg' => $this->pgConnection(), 'mysql' => $this->mysqlConnection()] as $label => $conn) {
            $q = $this->query()->select('id')->from('posts')
                ->whereRaw('published = ?', [true])
                ->orderBy('id', 'ASC')
                ->orderByRaw('ts_rank(search, plainto_tsquery(?)) DESC', ['cats']);
            $st = $q->toString($conn);
            $this->assertStringContainsString('ORDER BY id ASC, ts_rank(search, plainto_tsquery(?)) DESC', $st['sqlWithParams'], $label);
            $this->assertSame([true, 'cats'], $st['values'], $label);
            $this->assertSame([true, 'cats'], $q->getBindings(), $label);
        }
    }

    // ── Value normalisation ──────────────────────────────────────────────────

    public function testArrayValueFirstColumnIsJsonEncodedNotTreatedAsRows(): void
    {
        $q  = $this->query()->insert('posts', ['meta' => ['k' => 'v'], 'title' => 'x']);
        $st = $q->toString($this->pgConnection());
        $this->assertSame('INSERT INTO "posts" ("meta","title") VALUES (?,?)', $st['sqlWithParams']);
        $this->assertSame(['{"k":"v"}', 'x'], $st['values']);

        $st = $q->toString($this->mysqlConnection());
        $this->assertSame(['{"k":"v"}', 'x'], $st['values']);
    }

    public function testArrayValueIsJsonEncodedOnMssqlToo(): void
    {
        $q  = $this->query()->insert('posts', ['meta' => ['k' => 'v'], 'title' => 'x']);
        $st = $q->toString($this->mssqlConnection());
        $this->assertSame(['{"k":"v"}', 'x'], $st['values']);

        $u  = $this->query()->update('posts', ['meta' => ['k' => 'v']], new \Taphra\Criteria('id', '=', 1));
        $st = $u->toString($this->mssqlConnection());
        $this->assertSame('{"k":"v"}', $st['values'][0]);
    }

    public function testMultiRowUpdateIsFlaggedExplicitlyInsteadOfSniffed(): void
    {
        foreach (['pg' => $this->pgConnection(), 'mysql' => $this->mysqlConnection(), 'mssql' => $this->mssqlConnection()] as $label => $conn) {
            $multi = $this->query()->update('t', [['a' => 1], ['a' => 2]], new \Taphra\Criteria('id', '=', 1))->toString($conn);
            $this->assertTrue($multi['multi'] ?? false, "$label multi-row UPDATE carries multi=true");
            // One value list per run: the row's SET values, then the WHERE value (#16).
            $this->assertSame([[1, 1], [2, 1]], $multi['values'], $label);

            $single = $this->query()->update('t', ['a' => ['x' => 1]], new \Taphra\Criteria('id', '=', 1))->toString($conn);
            $this->assertArrayNotHasKey('multi', $single, "$label single-row UPDATE has no multi flag");
        }
    }

    /**
     * A SqlQuery whose toString() returns a fixed SQL string.
     * Used as a sub-query inside CTEs and set operations without needing a real
     * database connection.
     */
    private function fixedQuery(string $sql = 'SELECT 1'): SqlQuery
    {
        return new class($sql) extends SqlQuery {
            private $fixedSql;
            public function __construct(string $sql) { $this->fixedSql = $sql; }
            public function toString($connection = null): string { return $this->fixedSql; }
            public function toSqlString(): string { return $this->fixedSql; }
        };
    }

    /** Extract the SQL string from getSelectStatement() which now returns an array. */
    private function selectSql(object $adapter, SqlQuery $q): string
    {
        $result = $adapter->getSelectStatement($q);
        return is_array($result) ? ($result['sqlWithParams'] ?? '') : (string) $result;
    }

    // ── CTE rendering — MySQL adapter ─────────────────────────────────────────

    public function testNonRecursiveCteRenderedWithPlainWithMysql(): void
    {
        $sub = $this->fixedQuery('SELECT id FROM events WHERE ts > 100');
        $q   = $this->query()->with('recent', $sub)->select('*')->from('recent');
        $sql = $this->selectSql($this->mysqlAdapter(), $q);

        $this->assertStringStartsWith('WITH ', $sql);
        $this->assertStringNotContainsString('WITH RECURSIVE', $sql);
        $this->assertStringContainsString('`recent`', $sql);
        $this->assertStringContainsString('AS (SELECT id FROM events WHERE ts > 100)', $sql);
    }

    public function testRecursiveCteRenderedWithWithRecursiveMysql(): void
    {
        $sub = $this->fixedQuery('SELECT id, parent_id FROM nodes WHERE id = 1 UNION ALL SELECT n.id, n.parent_id FROM nodes n JOIN tree t ON t.id = n.parent_id');
        $q   = $this->query()->withRecursive('tree', $sub)->select('*')->from('tree');
        $sql = $this->selectSql($this->mysqlAdapter(), $q);

        $this->assertStringStartsWith('WITH RECURSIVE ', $sql);
        $this->assertStringContainsString('`tree`', $sql);
    }

    public function testMultipleCtesMysql(): void
    {
        $a = $this->fixedQuery('SELECT 1 AS x');
        $b = $this->fixedQuery('SELECT 2 AS y');
        $q = $this->query()->with('cte_a', $a)->with('cte_b', $b)->select('*')->from('cte_a');
        $sql = $this->selectSql($this->mysqlAdapter(), $q);

        $this->assertStringStartsWith('WITH ', $sql);
        $this->assertStringContainsString('`cte_a`', $sql);
        $this->assertStringContainsString('`cte_b`', $sql);
        $this->assertStringContainsString('AS (SELECT 1 AS x)', $sql);
        $this->assertStringContainsString('AS (SELECT 2 AS y)', $sql);
    }

    public function testMixedRecursiveFlagUsesWithRecursiveMysql(): void
    {
        // Even one recursive CTE triggers WITH RECURSIVE for the whole clause
        $a = $this->fixedQuery('SELECT 1');
        $b = $this->fixedQuery('SELECT 2');
        $q = $this->query()->with('plain', $a)->withRecursive('rec', $b)->select('*')->from('plain');
        $sql = $this->selectSql($this->mysqlAdapter(), $q);

        $this->assertStringStartsWith('WITH RECURSIVE ', $sql);
    }

    public function testCteAppearsBeforeSelectMysql(): void
    {
        $sub = $this->fixedQuery('SELECT id FROM foo');
        $q   = $this->query()->with('bar', $sub)->select('*')->from('bar');
        $sql = $this->selectSql($this->mysqlAdapter(), $q);

        $this->assertLessThan(strpos($sql, 'SELECT'), strpos($sql, 'WITH'));
    }

    // ── CTE rendering — PostgreSQL adapter ────────────────────────────────────

    public function testNonRecursiveCteRenderedWithPlainWithPg(): void
    {
        $sub = $this->fixedQuery('SELECT id FROM events');
        $q   = $this->query()->with('evts', $sub)->select('*')->from('evts');
        $sql = $this->selectSql($this->pgAdapter(), $q);

        $this->assertStringStartsWith('WITH ', $sql);
        $this->assertStringNotContainsString('WITH RECURSIVE', $sql);
        $this->assertStringContainsString('"evts"', $sql);
    }

    public function testRecursiveCteRenderedWithWithRecursivePg(): void
    {
        $sub = $this->fixedQuery('SELECT 1');
        $q   = $this->query()->withRecursive('t', $sub)->select('*')->from('t');
        $sql = $this->selectSql($this->pgAdapter(), $q);

        $this->assertStringStartsWith('WITH RECURSIVE ', $sql);
        $this->assertStringContainsString('"t"', $sql);
    }

    // ── CTE rendering — MSSQL adapter (never emits RECURSIVE) ────────────────

    public function testNonRecursiveCteRenderedWithPlainWithMssql(): void
    {
        $sub = $this->fixedQuery('SELECT id FROM foo');
        $q   = $this->query()->with('cte', $sub)->select('*')->from('cte');
        $sql = $this->selectSql($this->mssqlAdapter(), $q);

        $this->assertStringStartsWith('WITH ', $sql);
        $this->assertStringNotContainsString('RECURSIVE', $sql);
        $this->assertStringContainsString('[cte]', $sql);
    }

    public function testRecursiveCteNeverEmitsRecursiveKeywordOnMssql(): void
    {
        // MSSQL uses WITH (no RECURSIVE keyword) even for recursive CTEs
        $sub = $this->fixedQuery('SELECT id, parent FROM tree WHERE id = 1 UNION ALL SELECT t.id, t.parent FROM tree t INNER JOIN cte ON cte.id = t.parent');
        $q   = $this->query()->withRecursive('cte', $sub)->select('*')->from('cte');
        $sql = $this->selectSql($this->mssqlAdapter(), $q);

        $this->assertStringStartsWith('WITH [cte]', $sql);
        $this->assertStringNotContainsString('RECURSIVE', $sql);
    }

    public function testMultipleCtesMssql(): void
    {
        $a = $this->fixedQuery('SELECT 1');
        $b = $this->fixedQuery('SELECT 2');
        $q = $this->query()->with('cte_a', $a)->with('cte_b', $b)->select('*')->from('cte_a');
        $sql = $this->selectSql($this->mssqlAdapter(), $q);

        $this->assertStringStartsWith('WITH ', $sql);
        $this->assertStringContainsString('[cte_a]', $sql);
        $this->assertStringContainsString('[cte_b]', $sql);
    }

    // ── CTE rendering — SQLite adapter ────────────────────────────────────────

    public function testNonRecursiveCteRenderedWithPlainWithSqlite(): void
    {
        $sub = $this->fixedQuery('SELECT id FROM items');
        $q   = $this->query()->with('my_cte', $sub)->select('*')->from('my_cte');
        $sql = $this->selectSql($this->sqliteAdapter(), $q);

        $this->assertStringStartsWith('WITH ', $sql);
        $this->assertStringNotContainsString('WITH RECURSIVE', $sql);
        $this->assertStringContainsString('"my_cte"', $sql);  // SQLite uses double-quote identifiers
    }

    public function testRecursiveCteRenderedWithWithRecursiveSqlite(): void
    {
        $sub = $this->fixedQuery('SELECT 1');
        $q   = $this->query()->withRecursive('t', $sub)->select('*')->from('t');
        $sql = $this->selectSql($this->sqliteAdapter(), $q);

        $this->assertStringStartsWith('WITH RECURSIVE ', $sql);
    }

    // ── INTERSECT rendering ───────────────────────────────────────────────────

    public function testIntersectRenderedInMysqlSql(): void
    {
        $other = $this->fixedQuery('SELECT id FROM archived_users');
        $q     = $this->query()->select('id')->from('active_users')->intersect($other);
        $sql   = $this->selectSql($this->mysqlAdapter(), $q);

        $this->assertStringContainsString('INTERSECT', $sql);
        $this->assertStringContainsString('(SELECT id FROM archived_users)', $sql);
        $this->assertStringNotContainsString('UNION', $sql);
    }

    public function testIntersectRenderedInPgSql(): void
    {
        $other = $this->fixedQuery('SELECT id FROM archived_users');
        $q     = $this->query()->select('id')->from('active_users')->intersect($other);
        $sql   = $this->selectSql($this->pgAdapter(), $q);

        $this->assertStringContainsString('INTERSECT', $sql);
        $this->assertStringNotContainsString('UNION', $sql);
    }

    // ── EXCEPT rendering ──────────────────────────────────────────────────────

    public function testExceptRenderedInMysqlSql(): void
    {
        $other = $this->fixedQuery('SELECT id FROM banned_users');
        $q     = $this->query()->select('id')->from('all_users')->except($other);
        $sql   = $this->selectSql($this->mysqlAdapter(), $q);

        $this->assertStringContainsString('EXCEPT', $sql);
        $this->assertStringContainsString('(SELECT id FROM banned_users)', $sql);
        $this->assertStringNotContainsString('UNION', $sql);
    }

    public function testExceptRenderedInPgSql(): void
    {
        $other = $this->fixedQuery('SELECT id FROM banned_users');
        $q     = $this->query()->select('id')->from('all_users')->except($other);
        $sql   = $this->selectSql($this->pgAdapter(), $q);

        $this->assertStringContainsString('EXCEPT', $sql);
        $this->assertStringNotContainsString('UNION', $sql);
    }

    // ── Mixed set operations ──────────────────────────────────────────────────

    public function testUnionIntersectExceptAllRenderCorrectKeywords(): void
    {
        $a = $this->fixedQuery('SELECT 1');
        $b = $this->fixedQuery('SELECT 2');
        $c = $this->fixedQuery('SELECT 3');
        $q = $this->query()
            ->select('id')->from('users')
            ->union($a)
            ->intersect($b)
            ->except($c);
        $sql = $this->selectSql($this->mysqlAdapter(), $q);

        $this->assertStringContainsString('UNION', $sql);
        $this->assertStringContainsString('INTERSECT', $sql);
        $this->assertStringContainsString('EXCEPT', $sql);
    }

    public function testUnionAllKeywordStillRenderedCorrectly(): void
    {
        $other = $this->fixedQuery('SELECT id FROM old_users');
        $q     = $this->query()->select('id')->from('users')->unionAll($other);
        $sql   = $this->selectSql($this->mysqlAdapter(), $q);

        $this->assertStringContainsString('UNION ALL', $sql);
    }

    // ── CTE + lock interaction (CTE wraps whole statement before the lock) ────

    public function testCtePrefixAppearsBeforeLockClauseMysql(): void
    {
        $sub = $this->fixedQuery('SELECT id FROM events');
        $q   = $this->query()->with('evts', $sub)->select('*')->from('evts')->lockForUpdate();
        $sql = $this->selectSql($this->mysqlAdapter(), $q);

        $this->assertStringStartsWith('WITH ', $sql);
        $this->assertStringEndsWith('FOR UPDATE', $sql);
    }
}
