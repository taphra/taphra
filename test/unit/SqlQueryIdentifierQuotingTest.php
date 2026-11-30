<?php

use PHPUnit\Framework\TestCase;
use Taphra\Database\MysqlAdapter;
use Taphra\Database\PostgreSqlAdapter;
use Taphra\Database\MssqlAdapter;
use Taphra\Database\SqliteAdapter;

/**
 * Unit tests for identifier quoting in SqlAdapter subclasses.
 *
 * Each adapter is exercised via a minimal anonymous subclass that exposes
 * renderSelectField() and quoteColumnRef() as public methods without
 * requiring a live database connection.
 */
class SqlQueryIdentifierQuotingTest extends TestCase
{
    // ── Helpers ───────────────────────────────────────────────────────────────

    private function mysqlAdapter(): MysqlAdapter
    {
        return new class extends MysqlAdapter {
            public function __construct() {}
            public function expose(string $name, string $as = ''): string {
                $f = new \stdClass();
                $f->name = $name;
                $f->as   = $as;
                return $this->renderSelectField($f);
            }
            public function exposeRef(string $name): string {
                return $this->quoteColumnRef($name);
            }
        };
    }

    private function pgAdapter(): PostgreSqlAdapter
    {
        return new class extends PostgreSqlAdapter {
            public function __construct() {}
            public function expose(string $name, string $as = ''): string {
                $f = new \stdClass();
                $f->name = $name;
                $f->as   = $as;
                return $this->renderSelectField($f);
            }
            public function exposeRef(string $name): string {
                return $this->quoteColumnRef($name);
            }
        };
    }

    private function mssqlAdapter(): MssqlAdapter
    {
        return new class extends MssqlAdapter {
            public function __construct() {}
            public function expose(string $name, string $as = ''): string {
                $f = new \stdClass();
                $f->name = $name;
                $f->as   = $as;
                return $this->renderSelectField($f);
            }
            public function exposeRef(string $name): string {
                return $this->quoteColumnRef($name);
            }
        };
    }

    private function sqliteAdapter(): SqliteAdapter
    {
        return new class extends SqliteAdapter {
            public function __construct() {}
            public function expose(string $name, string $as = ''): string {
                $f = new \stdClass();
                $f->name = $name;
                $f->as   = $as;
                return $this->renderSelectField($f);
            }
            public function exposeRef(string $name): string {
                return $this->quoteColumnRef($name);
            }
        };
    }

    // ── MySQL — backtick quoting ───────────────────────────────────────────────

    public function testMysqlSimpleIdentifier(): void
    {
        $this->assertSame('`name`', $this->mysqlAdapter()->exposeRef('name'));
    }

    public function testMysqlReservedWord(): void
    {
        $this->assertSame('`order`', $this->mysqlAdapter()->exposeRef('order'));
    }

    public function testMysqlDottedReference(): void
    {
        $this->assertSame('`users`.`name`', $this->mysqlAdapter()->exposeRef('users.name'));
    }

    public function testMysqlTableWildcard(): void
    {
        $this->assertSame('`users`.*', $this->mysqlAdapter()->exposeRef('users.*'));
    }

    public function testMysqlBareWildcard(): void
    {
        $this->assertSame('*', $this->mysqlAdapter()->exposeRef('*'));
    }

    public function testMysqlExpressionPassThrough(): void
    {
        $this->assertSame('COUNT(*)', $this->mysqlAdapter()->exposeRef('COUNT(*)'));
    }

    public function testMysqlComplexExpressionPassThrough(): void
    {
        $this->assertSame('COALESCE(a, b)', $this->mysqlAdapter()->exposeRef('COALESCE(a, b)'));
    }

    public function testMysqlFieldWithAlias(): void
    {
        $this->assertSame('`name` AS `author`', $this->mysqlAdapter()->expose('name', 'author'));
    }

    public function testMysqlExpressionWithAlias(): void
    {
        $this->assertSame('COUNT(*) AS `total`', $this->mysqlAdapter()->expose('COUNT(*)', 'total'));
    }

    public function testMysqlDottedWithAlias(): void
    {
        $this->assertSame('`u`.`name` AS `author`', $this->mysqlAdapter()->expose('u.name', 'author'));
    }

    public function testMysqlNoAlias(): void
    {
        $this->assertSame('`status`', $this->mysqlAdapter()->expose('status'));
    }

    // ── PostgreSQL — double-quote quoting ─────────────────────────────────────

    public function testPgSimpleIdentifier(): void
    {
        $this->assertSame('"name"', $this->pgAdapter()->exposeRef('name'));
    }

    public function testPgReservedWord(): void
    {
        $this->assertSame('"order"', $this->pgAdapter()->exposeRef('order'));
    }

    public function testPgDottedReference(): void
    {
        $this->assertSame('"users"."name"', $this->pgAdapter()->exposeRef('users.name'));
    }

    public function testPgExpressionPassThrough(): void
    {
        $this->assertSame('COUNT(*)', $this->pgAdapter()->exposeRef('COUNT(*)'));
    }

    public function testPgWildcard(): void
    {
        $this->assertSame('*', $this->pgAdapter()->exposeRef('*'));
    }

    public function testPgFieldWithAlias(): void
    {
        $this->assertSame('"created_at" AS "ts"', $this->pgAdapter()->expose('created_at', 'ts'));
    }

    // ── MSSQL — square-bracket quoting ────────────────────────────────────────

    public function testMssqlSimpleIdentifier(): void
    {
        $this->assertSame('[name]', $this->mssqlAdapter()->exposeRef('name'));
    }

    public function testMssqlReservedWord(): void
    {
        $this->assertSame('[order]', $this->mssqlAdapter()->exposeRef('order'));
    }

    public function testMssqlDottedReference(): void
    {
        $this->assertSame('[users].[name]', $this->mssqlAdapter()->exposeRef('users.name'));
    }

    public function testMssqlExpressionPassThrough(): void
    {
        $this->assertSame('COUNT(*)', $this->mssqlAdapter()->exposeRef('COUNT(*)'));
    }

    public function testMssqlFieldWithAlias(): void
    {
        $this->assertSame('[name] AS [author]', $this->mssqlAdapter()->expose('name', 'author'));
    }

    // ── SQLite — inherits PostgreSQL double-quote quoting ─────────────────────

    public function testSqliteSimpleIdentifier(): void
    {
        $this->assertSame('"name"', $this->sqliteAdapter()->exposeRef('name'));
    }

    public function testSqliteDottedReference(): void
    {
        $this->assertSame('"users"."id"', $this->sqliteAdapter()->exposeRef('users.id'));
    }

    public function testSqliteWildcard(): void
    {
        $this->assertSame('*', $this->sqliteAdapter()->exposeRef('*'));
    }

    public function testSqliteExpressionPassThrough(): void
    {
        $this->assertSame('SUM(amount)', $this->sqliteAdapter()->exposeRef('SUM(amount)'));
    }

    // ── Cross-cutting: already-quoted or raw fragments pass through ───────────

    public function testAlreadyBacktickQuotedPassesThroughMysql(): void
    {
        // Contains backtick — isSimpleIdentifier returns false — pass through
        $this->assertSame('`order`', $this->mysqlAdapter()->exposeRef('`order`'));
    }

    public function testAlreadyBracketQuotedPassesThroughMssql(): void
    {
        $this->assertSame('[order]', $this->mssqlAdapter()->exposeRef('[order]'));
    }

    public function testSubqueryFragmentPassesThrough(): void
    {
        // _getNameOrSQL wraps subqueries in () — this should pass through as an expression
        $expr = '(SELECT COUNT(*) FROM posts WHERE posts.user_id = users.id)';
        $this->assertSame($expr, $this->mysqlAdapter()->exposeRef($expr));
    }
}
