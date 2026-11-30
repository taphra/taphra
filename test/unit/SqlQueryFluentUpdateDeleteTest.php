<?php

use PHPUnit\Framework\TestCase;
use Taphra\SqlQuery;
use Taphra\Criteria;
use Taphra\Database\MysqlAdapter;
use Taphra\Database\PostgreSqlAdapter;
use Taphra\Db\DbException;

/**
 * Unit tests for the fluent UPDATE / DELETE feature (Task 2):
 *
 *   - update() and delete() accept an optional $selector.
 *   - When $selector is omitted, WHERE conditions from where() are used.
 *   - UPDATE or DELETE with no WHERE at all throws DbException.
 *   - The traditional form (direct selector argument) still works.
 *
 * A minimal stub connection is injected into adapters so that
 * criteriaToParams() — which normally needs a live DatabaseConnection —
 * works in pure-unit context.
 */
class SqlQueryFluentUpdateDeleteTest extends TestCase
{
    // ── Stub connection ───────────────────────────────────────────────────────

    /**
     * Returns a minimal anonymous object that satisfies the connection
     * interface used by selector2Params() / criteriaToParams().
     *
     * criteriaToParams(Criteria) is stubbed to return a simple '?' placeholder
     * with the criteria field name as the bound value (sufficient to verify
     * that the WHERE clause is wired up correctly without a real DB).
     */
    private function stubConn(): object
    {
        return new class {
            public function criteriaToParams(\Taphra\Criteria $c): array
            {
                // Simplified: treat the first criterion's field as the value
                $cArr  = $c->toArray();
                $parts = [];
                $vals  = [];
                foreach ($cArr as $item) {
                    if (is_array($item) && isset($item['field'])) {
                        $parts[] = $item['field'] . ' ' . ($item['operator'] ?? '') . ' ?';
                        $vals[]  = $item['value'] ?? null;
                    }
                }
                $sql = $parts ? implode(' AND ', $parts) : '1=1';
                return ['sql' => $sql, 'values' => $vals];
            }

            // Satisfy any other calls that may be forwarded to the connection
            public function criteriaToString($c): string { return '1=1'; }
            public function escapeValue($v): string { return (string) $v; }
        };
    }

    // ── Adapter helpers ───────────────────────────────────────────────────────

    private function mysqlAdapter(): MysqlAdapter
    {
        $conn = $this->stubConn();
        return new class($conn) extends MysqlAdapter {
            public function __construct(object $c) { $this->connection = $c; }
        };
    }

    private function pgAdapter(): PostgreSqlAdapter
    {
        $conn = $this->stubConn();
        return new class($conn) extends PostgreSqlAdapter {
            public function __construct(object $c) { $this->connection = $c; }
        };
    }

    /** Build a query, call queryToString, and return the result array. */
    private function build(object $adapter, SqlQuery $q): array
    {
        $result = $adapter->queryToString($q);
        $this->assertIsArray($result);
        return $result;
    }

    // ── UPDATE via where() ────────────────────────────────────────────────────

    public function testFluentUpdateWhereProducesWhereClause(): void
    {
        $q   = (new SqlQuery())->update('users', ['active' => 0])
                               ->where(new Criteria('id', '=', 5));
        $res = $this->build($this->mysqlAdapter(), $q);

        $this->assertStringContainsString('UPDATE', $res['sqlWithParams']);
        $this->assertStringContainsString('WHERE', $res['sqlWithParams']);
    }

    public function testFluentUpdateMysqlTableIsQuoted(): void
    {
        $q   = (new SqlQuery())->update('users', ['active' => 0])
                               ->where(new Criteria('id', '=', 5));
        $res = $this->build($this->mysqlAdapter(), $q);

        $this->assertStringContainsString('`users`', $res['sqlWithParams']);
    }

    public function testFluentUpdatePgTableIsQuoted(): void
    {
        $q   = (new SqlQuery())->update('users', ['name' => 'Bob'])
                               ->where(new Criteria('id', '=', 7));
        $res = $this->build($this->pgAdapter(), $q);

        $this->assertStringContainsString('"users"', $res['sqlWithParams']);
        $this->assertStringContainsString('WHERE', $res['sqlWithParams']);
    }

    public function testFluentUpdateSetColumnAppears(): void
    {
        $q   = (new SqlQuery())->update('orders', ['status' => 'archived'])
                               ->where(new Criteria('id', '=', 1));
        $res = $this->build($this->mysqlAdapter(), $q);

        $this->assertStringContainsString('`status`=?', $res['sqlWithParams']);
    }

    // ── UPDATE with direct selector (legacy form still works) ─────────────────

    public function testLegacyUpdateWithDirectCriteriaWorks(): void
    {
        $q   = (new SqlQuery())->update('users', ['active' => 0], new Criteria('id', '=', 1));
        $res = $this->build($this->mysqlAdapter(), $q);

        $this->assertStringContainsString('UPDATE', $res['sqlWithParams']);
        $this->assertStringContainsString('WHERE', $res['sqlWithParams']);
    }

    // ── UPDATE with no WHERE throws ───────────────────────────────────────────

    public function testUpdateWithNoWhereThrowsDbException(): void
    {
        $this->expectException(DbException::class);
        $q = (new SqlQuery())->update('users', ['active' => 0]);
        // Adapter with no connection — but it should throw before reaching criteriaToParams
        (new class extends MysqlAdapter { public function __construct() {} })->queryToString($q);
    }

    // ── DELETE via where() ────────────────────────────────────────────────────

    public function testFluentDeleteWhereProducesWhereClause(): void
    {
        $q   = (new SqlQuery())->delete('sessions')
                               ->where(new Criteria('id', '=', 99));
        $res = $this->build($this->mysqlAdapter(), $q);

        $this->assertStringContainsString('DELETE FROM', $res['sqlWithParams']);
        $this->assertStringContainsString('WHERE', $res['sqlWithParams']);
    }

    public function testFluentDeleteMysqlTableIsQuoted(): void
    {
        $q   = (new SqlQuery())->delete('sessions')
                               ->where(new Criteria('user_id', '=', 7));
        $res = $this->build($this->mysqlAdapter(), $q);

        $this->assertStringContainsString('`sessions`', $res['sqlWithParams']);
    }

    public function testFluentDeletePgTableIsQuoted(): void
    {
        $q   = (new SqlQuery())->delete('tokens')
                               ->where(new Criteria('expires_at', '<', '2024-01-01'));
        $res = $this->build($this->pgAdapter(), $q);

        $this->assertStringContainsString('"tokens"', $res['sqlWithParams']);
        $this->assertStringContainsString('WHERE', $res['sqlWithParams']);
    }

    // ── DELETE with direct selector (legacy form still works) ─────────────────

    public function testLegacyDeleteWithDirectCriteriaWorks(): void
    {
        $q   = (new SqlQuery())->delete('items', new Criteria('id', '=', 3));
        $res = $this->build($this->mysqlAdapter(), $q);

        $this->assertStringContainsString('DELETE FROM', $res['sqlWithParams']);
        $this->assertStringContainsString('WHERE', $res['sqlWithParams']);
    }

    // ── DELETE with no WHERE throws ───────────────────────────────────────────

    public function testDeleteWithNoWhereThrowsDbException(): void
    {
        $this->expectException(DbException::class);
        $q = (new SqlQuery())->delete('sessions');
        (new class extends MysqlAdapter { public function __construct() {} })->queryToString($q);
    }
}
