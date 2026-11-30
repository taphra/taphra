<?php

use PHPUnit\Framework\TestCase;
use Taphra\SqlQuery;
use Taphra\SqlRawFragment;
use Taphra\WindowSpec;
use Taphra\Database\MysqlAdapter;
use Taphra\Database\PostgreSqlAdapter;
use Taphra\Database\MssqlAdapter;
use Taphra\Database\SqliteAdapter;
use Taphra\Db\DbException;

/**
 * Unit tests for SqlQuery advanced features:
 *   1. Parameterized raw fragments (whereRaw / selectRaw / havingRaw / getBindings)
 *   2. Window functions (WindowSpec / selectWindow)
 *   3. CTEs (with / withRecursive)
 *   4. HAVING raw (havingRaw — also covered under parameterization)
 *   5. INTERSECT / EXCEPT (intersect / except)
 *   6. Row locking (lockForUpdate / sharedLock)
 *
 * Each adapter is tested via a minimal anonymous subclass with a no-op
 * constructor so no live database connection is required.
 */
class SqlQueryAdvancedTest extends TestCase
{
    // ── Helpers ───────────────────────────────────────────────────────────────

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

    /** @return SqlQuery  A query instance with no live DB connection */
    private function query(): SqlQuery
    {
        return new SqlQuery();
    }

    /** Extract the SQL string from getSelectStatement() which now returns an array. */
    private function selectSql(object $adapter, SqlQuery $q): string
    {
        $result = $adapter->getSelectStatement($q);
        return is_array($result) ? ($result['sqlWithParams'] ?? '') : (string) $result;
    }

    // ── SqlRawFragment ────────────────────────────────────────────────────────

    public function testSqlRawFragmentStoresSqlAndBindings(): void
    {
        $frag = new SqlRawFragment('age > ?', [18]);
        $this->assertSame('age > ?', $frag->sql);
        $this->assertSame([18], $frag->bindings);
    }

    public function testSqlRawFragmentDefaultsToEmptyBindings(): void
    {
        $frag = new SqlRawFragment('deleted_at IS NULL');
        $this->assertSame([], $frag->bindings);
    }

    // ── whereRaw ─────────────────────────────────────────────────────────────

    public function testWhereRawStoresFragment(): void
    {
        $q     = $this->query()->whereRaw('age > ?', [18]);
        $frags = $q->getRawWhereFragments();
        $this->assertCount(1, $frags);
        $this->assertSame('age > ?', $frags[0]->sql);
        $this->assertSame([18], $frags[0]->bindings);
    }

    public function testWhereRawMultipleFragmentsStacked(): void
    {
        $q = $this->query()
            ->whereRaw('age > ?', [18])
            ->whereRaw('score < ?', [100]);
        $this->assertCount(2, $q->getRawWhereFragments());
    }

    public function testWhereRawAppearsInMysqlSelectStatement(): void
    {
        $q = $this->query()
            ->select('*')
            ->from('users')
            ->whereRaw('age > ? AND active = ?', [18, 1]);
        $sql = $this->selectSql($this->mysqlAdapter(), $q);
        $this->assertStringContainsString('WHERE', $sql);
        $this->assertStringContainsString('age > ? AND active = ?', $sql);
    }

    public function testWhereRawAppearsInPgSelectStatement(): void
    {
        $q = $this->query()
            ->select('*')
            ->from('users')
            ->whereRaw('deleted_at IS NULL');
        $sql = $this->selectSql($this->pgAdapter(), $q);
        $this->assertStringContainsString('WHERE deleted_at IS NULL', $sql);
    }

    public function testWhereRawWithoutBindingsAppearsSql(): void
    {
        $q = $this->query()
            ->from('sessions')
            ->whereRaw('expires_at > NOW()');
        $sql = $this->selectSql($this->mysqlAdapter(), $q);
        $this->assertStringContainsString('expires_at > NOW()', $sql);
    }

    // ── selectRaw ────────────────────────────────────────────────────────────

    public function testSelectRawStoresFragment(): void
    {
        $q = $this->query()->selectRaw('COUNT(*) AS cnt');
        $this->assertCount(1, $q->getRawSelectFragments());
        $this->assertSame('COUNT(*) AS cnt', $q->getRawSelectFragments()[0]->sql);
    }

    public function testSelectRawAppearsInSelectListMysql(): void
    {
        $q = $this->query()
            ->from('orders')
            ->selectRaw('SUM(amount) AS total');
        $sql = $this->selectSql($this->mysqlAdapter(), $q);
        $this->assertStringContainsString('SUM(amount) AS total', $sql);
        $this->assertStringNotContainsString('SELECT *', $sql);
    }

    public function testSelectRawCombinedWithRegularSelectPg(): void
    {
        $q = $this->query()
            ->select('id')
            ->from('orders')
            ->selectRaw('SUM(amount) AS total');
        $sql = $this->selectSql($this->pgAdapter(), $q);
        $this->assertStringContainsString('"id"', $sql);
        $this->assertStringContainsString('SUM(amount) AS total', $sql);
    }

    public function testSelectRawWithBindingsCollectedByGetBindings(): void
    {
        $q = $this->query()
            ->from('items')
            ->selectRaw('price * ? AS discounted', [0.9]);
        $this->assertSame([0.9], $q->getBindings());
    }

    // ── havingRaw ────────────────────────────────────────────────────────────

    public function testHavingRawAppearsInMysqlHavingClause(): void
    {
        $q = $this->query()
            ->select('user_id')
            ->selectRaw('COUNT(*) AS cnt')
            ->from('orders')
            ->groupBy(['user_id'])
            ->havingRaw('COUNT(*) > ?', [5]);
        $sql = $this->selectSql($this->mysqlAdapter(), $q);
        $this->assertStringContainsString('HAVING', $sql);
        $this->assertStringContainsString('COUNT(*) > ?', $sql);
    }

    public function testHavingRawAppearsInPgHavingClause(): void
    {
        $q = $this->query()
            ->from('sales')
            ->selectRaw('dept_id, SUM(amount)')
            ->groupBy(['dept_id'])
            ->havingRaw('SUM(amount) >= ?', [1000]);
        $sql = $this->selectSql($this->pgAdapter(), $q);
        $this->assertStringContainsString('HAVING SUM(amount) >= ?', $sql);
    }

    // ── getBindings ───────────────────────────────────────────────────────────

    public function testGetBindingsCollectsFromAllRawFragments(): void
    {
        $q = $this->query()
            ->selectRaw('x + ?', [10])
            ->whereRaw('age > ?', [18])
            ->havingRaw('COUNT(*) > ?', [5]);
        $this->assertSame([10, 18, 5], $q->getBindings());
    }

    public function testGetBindingsEmptyWhenNoRawFragments(): void
    {
        $q = $this->query()->select('*')->from('users');
        $this->assertSame([], $q->getBindings());
    }

    public function testGetBindingsOrderIsSelectThenWhereThenHaving(): void
    {
        // Call order should not affect binding order — SQL clause order governs
        $q = $this->query()
            ->whereRaw('b = ?', [2])
            ->selectRaw('a + ?', [1])
            ->havingRaw('c = ?', [3]);
        $this->assertSame([1, 2, 3], $q->getBindings());
    }

    public function testGetBindingsMultipleValuesPerFragment(): void
    {
        $q = $this->query()
            ->whereRaw('a BETWEEN ? AND ?', [10, 20])
            ->whereRaw('b = ?', [5]);
        $this->assertSame([10, 20, 5], $q->getBindings());
    }

    // ── INTERSECT / EXCEPT ────────────────────────────────────────────────────

    public function testIntersectStoresCorrectType(): void
    {
        $sub = $this->query();
        $q   = $this->query()->intersect($sub);
        $ops = $q->getUnions();
        $this->assertCount(1, $ops);
        $this->assertSame('INTERSECT', $ops[0]['type']);
        $this->assertSame($sub, $ops[0]['query']);
    }

    public function testExceptStoresCorrectType(): void
    {
        $sub = $this->query();
        $q   = $this->query()->except($sub);
        $this->assertSame('EXCEPT', $q->getUnions()[0]['type']);
    }

    public function testUnionStillStoresTypeKeyAndBcAllKey(): void
    {
        $sub = $this->query();
        $q   = $this->query()->union($sub);
        $ops = $q->getUnions();
        $this->assertSame('UNION', $ops[0]['type']);
        $this->assertFalse($ops[0]['all']);  // BC key preserved
    }

    public function testUnionAllStoresTypeKeyAndBcAllKey(): void
    {
        $sub = $this->query();
        $q   = $this->query()->unionAll($sub);
        $ops = $q->getUnions();
        $this->assertSame('UNION ALL', $ops[0]['type']);
        $this->assertTrue($ops[0]['all']);  // BC key preserved
    }

    public function testMultipleMixedSetOperations(): void
    {
        $a = $this->query();
        $b = $this->query();
        $c = $this->query();
        $q = $this->query()
            ->union($a)
            ->intersect($b)
            ->except($c);
        $ops = $q->getUnions();
        $this->assertCount(3, $ops);
        $this->assertSame('UNION',     $ops[0]['type']);
        $this->assertSame('INTERSECT', $ops[1]['type']);
        $this->assertSame('EXCEPT',    $ops[2]['type']);
    }

    // ── Row locking ───────────────────────────────────────────────────────────

    public function testLockForUpdateSetsModeString(): void
    {
        $q = $this->query()->lockForUpdate();
        $this->assertSame('FOR UPDATE', $q->getLockMode());
    }

    public function testSharedLockSetsModeString(): void
    {
        $q = $this->query()->sharedLock();
        $this->assertSame('SHARED', $q->getLockMode());
    }

    public function testDefaultLockModeIsEmpty(): void
    {
        $this->assertSame('', $this->query()->getLockMode());
    }

    public function testLockForUpdateAppearsAtEndOfMysqlSql(): void
    {
        $q = $this->query()
            ->select('*')
            ->from('users')
            ->lockForUpdate();
        $sql = $this->selectSql($this->mysqlAdapter(), $q);
        $this->assertStringEndsWith('FOR UPDATE', $sql);
    }

    public function testSharedLockMysqlRenderLockInShareMode(): void
    {
        $q = $this->query()
            ->select('*')
            ->from('orders')
            ->sharedLock();
        $sql = $this->selectSql($this->mysqlAdapter(), $q);
        $this->assertStringEndsWith('LOCK IN SHARE MODE', $sql);
    }

    public function testLockForUpdateAppearsAtEndOfPgSql(): void
    {
        $q = $this->query()
            ->select('*')
            ->from('users')
            ->lockForUpdate();
        $sql = $this->selectSql($this->pgAdapter(), $q);
        $this->assertStringEndsWith('FOR UPDATE', $sql);
    }

    public function testSharedLockPgRendersForShare(): void
    {
        $q = $this->query()
            ->select('*')
            ->from('orders')
            ->sharedLock();
        $sql = $this->selectSql($this->pgAdapter(), $q);
        $this->assertStringEndsWith('FOR SHARE', $sql);
    }

    public function testNoLockClauseWhenModeEmpty(): void
    {
        $q = $this->query()->select('*')->from('users');
        $sql = $this->selectSql($this->mysqlAdapter(), $q);
        $this->assertStringNotContainsString('FOR UPDATE', $sql);
        $this->assertStringNotContainsString('LOCK IN SHARE MODE', $sql);
    }

    public function testLockForUpdateThrowsOnSqlite(): void
    {
        $this->expectException(DbException::class);
        $q = $this->query()
            ->select('*')
            ->from('users')
            ->lockForUpdate();
        $this->sqliteAdapter()->getSelectStatement($q);
    }

    public function testLockForUpdateThrowsOnMssql(): void
    {
        $this->expectException(DbException::class);
        $q = $this->query()
            ->select('*')
            ->from('users')
            ->lockForUpdate();
        $this->mssqlAdapter()->getSelectStatement($q);
    }

    // ── CTEs ─────────────────────────────────────────────────────────────────

    public function testWithStoresCteEntry(): void
    {
        $sub  = $this->query();
        $q    = $this->query()->with('recent', $sub);
        $ctes = $q->getCtes();
        $this->assertCount(1, $ctes);
        $this->assertSame('recent', $ctes[0]['name']);
        $this->assertSame($sub, $ctes[0]['query']);
        $this->assertFalse($ctes[0]['recursive']);
    }

    public function testWithRecursiveStoresCteEntry(): void
    {
        $sub  = $this->query();
        $q    = $this->query()->withRecursive('tree', $sub);
        $ctes = $q->getCtes();
        $this->assertTrue($ctes[0]['recursive']);
        $this->assertSame('tree', $ctes[0]['name']);
    }

    public function testMultipleCtes(): void
    {
        $a = $this->query();
        $b = $this->query();
        $q = $this->query()->with('cte_a', $a)->with('cte_b', $b);
        $this->assertCount(2, $q->getCtes());
        $this->assertSame('cte_a', $q->getCtes()[0]['name']);
        $this->assertSame('cte_b', $q->getCtes()[1]['name']);
    }

    public function testNoCteClauseWhenEmpty(): void
    {
        $q   = $this->query()->select('*')->from('users');
        $sql = $this->selectSql($this->mysqlAdapter(), $q);
        $this->assertStringNotContainsString('WITH', $sql);
    }

    // ── Window functions ─────────────────────────────────────────────────────

    public function testWindowSpecToSqlEmptyOver(): void
    {
        $spec = new WindowSpec();
        $this->assertSame('OVER ()', $spec->toSql());
    }

    public function testWindowSpecPartitionBy(): void
    {
        $spec = (new WindowSpec())->partitionBy('dept_id');
        $this->assertSame('OVER (PARTITION BY dept_id)', $spec->toSql());
    }

    public function testWindowSpecOrderByAscIsDefault(): void
    {
        $spec = (new WindowSpec())->orderBy('salary');
        $this->assertSame('OVER (ORDER BY salary ASC)', $spec->toSql());
    }

    public function testWindowSpecOrderByDesc(): void
    {
        $spec = (new WindowSpec())->orderBy('salary', 'DESC');
        $this->assertSame('OVER (ORDER BY salary DESC)', $spec->toSql());
    }

    public function testWindowSpecPartitionAndOrderBy(): void
    {
        $spec = (new WindowSpec())
            ->partitionBy('dept_id')
            ->orderBy('salary', 'DESC');
        $this->assertSame('OVER (PARTITION BY dept_id ORDER BY salary DESC)', $spec->toSql());
    }

    public function testWindowSpecRowsBetween(): void
    {
        $spec = (new WindowSpec())
            ->orderBy('row_num')
            ->rowsBetween('UNBOUNDED PRECEDING', 'CURRENT ROW');
        $this->assertSame(
            'OVER (ORDER BY row_num ASC ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW)',
            $spec->toSql()
        );
    }

    public function testWindowSpecRangeBetween(): void
    {
        $spec = (new WindowSpec())->rangeBetween('CURRENT ROW', 'UNBOUNDED FOLLOWING');
        $this->assertSame('OVER (RANGE BETWEEN CURRENT ROW AND UNBOUNDED FOLLOWING)', $spec->toSql());
    }

    public function testWindowSpecMultiplePartitionByColumns(): void
    {
        $spec = (new WindowSpec())->partitionBy('region', 'dept_id');
        $this->assertSame('OVER (PARTITION BY region, dept_id)', $spec->toSql());
    }

    public function testSelectWindowStoresEntry(): void
    {
        $spec = new WindowSpec();
        $q    = $this->query()->from('employees')->selectWindow('ROW_NUMBER()', $spec, 'rn');
        $wins = $q->getWindowSelects();
        $this->assertCount(1, $wins);
        $this->assertSame('ROW_NUMBER()', $wins[0]['expr']);
        $this->assertSame('rn', $wins[0]['alias']);
        $this->assertSame($spec, $wins[0]['over']);
    }

    public function testSelectWindowAppearsInMysqlSql(): void
    {
        $spec = (new WindowSpec())->partitionBy('dept_id')->orderBy('salary', 'DESC');
        $q    = $this->query()
            ->from('employees')
            ->selectWindow('RANK()', $spec, 'rnk');
        $sql = $this->selectSql($this->mysqlAdapter(), $q);
        $this->assertStringContainsString('RANK()', $sql);
        $this->assertStringContainsString('OVER (PARTITION BY dept_id ORDER BY salary DESC)', $sql);
        $this->assertStringContainsString('AS `rnk`', $sql);
    }

    public function testSelectWindowAppearsInPgSqlWithDoubleQuoteAlias(): void
    {
        $spec = (new WindowSpec())->orderBy('ts');
        $q    = $this->query()
            ->from('events')
            ->selectWindow('ROW_NUMBER()', $spec, 'rn');
        $sql = $this->selectSql($this->pgAdapter(), $q);
        $this->assertStringContainsString('ROW_NUMBER()', $sql);
        $this->assertStringContainsString('AS "rn"', $sql);
    }

    public function testSelectWindowOnlyNoAsterisk(): void
    {
        $spec = new WindowSpec();
        $q    = $this->query()
            ->from('employees')
            ->selectWindow('ROW_NUMBER()', $spec, 'rn');
        $sql = $this->selectSql($this->pgAdapter(), $q);
        // Should not fall back to SELECT * when there are window selects
        $this->assertStringNotContainsString('SELECT *', $sql);
        $this->assertStringNotContainsString(', *', $sql);
    }

    public function testWindowSelectCombinedWithRegularSelect(): void
    {
        $spec = new WindowSpec();
        $q    = $this->query()
            ->select('id', 'name')
            ->from('employees')
            ->selectWindow('DENSE_RANK()', $spec, 'dr');
        $sql = $this->selectSql($this->mysqlAdapter(), $q);
        $this->assertStringContainsString('`id`', $sql);
        $this->assertStringContainsString('`name`', $sql);
        $this->assertStringContainsString('DENSE_RANK()', $sql);
    }
}
