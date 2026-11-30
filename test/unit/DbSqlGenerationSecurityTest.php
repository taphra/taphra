<?php

use PHPUnit\Framework\TestCase;
use Taphra\Criteria;
use Taphra\DatabaseConnection;
use Taphra\SqlDatabaseConnection;
use Taphra\SqlQuery;
use Taphra\Db\DbException;

/**
 * Generated SQL for the database security fixes, per dialect, without a
 * server (MSSQL has no test server, so this is its coverage). Values must
 * arrive as bindings; identifiers, operators, directions and limits must be
 * validated or quoted.
 */
class DbSqlGenerationSecurityTest extends TestCase
{
    private function conn(int $typeId, string $type): SqlDatabaseConnection
    {
        return new class($typeId, $type) extends SqlDatabaseConnection {
            public function __construct(int $tid, string $t) { $this->typeId = $tid; $this->type = $t; }
        };
    }

    public static function dialects(): array
    {
        return [
            'mysql'    => [DatabaseConnection::CONNTYPE_MYSQL, 'mysql', '`id`'],
            'postgres' => [DatabaseConnection::CONNTYPE_POSTGRES, 'postgres', '"id"'],
            'sqlite'   => [DatabaseConnection::CONNTYPE_SQLITE, 'sqlite', '"id"'],
            'mssql'    => [DatabaseConnection::CONNTYPE_MSSQL, 'mssql', '[id]'],
        ];
    }

    /** @dataProvider dialects */
    public function testArraySelectorDeleteIsBound(int $typeId, string $type, string $qid): void
    {
        $st = (new SqlQuery($this->conn($typeId, $type)))->delete('users', ['id' => '+1-id'])->toString();
        $this->assertStringEndsWith("WHERE {$qid} = ?", $st['sqlWithParams']);
        $this->assertSame(['+1-id'], $st['values']);

        $st = (new SqlQuery($this->conn($typeId, $type)))->update('users', ['role' => 'admin'], ['id' => '=1 OR 1=1'])->toString();
        $this->assertStringEndsWith("WHERE {$qid} = ?", $st['sqlWithParams']);
        $this->assertSame(['admin', '1 OR 1=1'], $st['values']);
    }

    /** @dataProvider dialects */
    public function testDataColumnKeysAreQuotedAndRejectQuotes(int $typeId, string $type, string $qid): void
    {
        $st = (new SqlQuery($this->conn($typeId, $type)))->insert('users', ['id' => 1, 'name' => 'x'])->toString();
        $this->assertStringContainsString($qid, $st['sqlWithParams']);

        $this->expectException(DbException::class);
        (new SqlQuery($this->conn($typeId, $type)))->insert('users', ['name","role' => 'x'])->toString();
    }

    /** @dataProvider dialects */
    public function testConditionKeysOrderGroupAndLimitAreChecked(int $typeId, string $type, string $qid): void
    {
        $q  = (new SqlQuery($this->conn($typeId, $type)))->select('*')->from('users')
            ->where(['id >=' => '5'])->orderBy('id', 'desc')->groupBy('id')->limit('10; DROP TABLE users', '2 x');
        $st  = $q->toString();
        $qid = $this->conn($typeId, $type)->quoteIdentifier('id'); // SQLite: backticks here, double quotes in the adapter
        $this->assertStringContainsString("{$qid} >= ?", $st['sqlWithParams']);
        $this->assertStringContainsString("ORDER BY {$qid} DESC", $st['sqlWithParams']);
        $this->assertStringContainsString("GROUP BY {$qid}", $st['sqlWithParams']);
        $this->assertStringNotContainsString('DROP', $st['sqlWithParams']);
        $this->assertSame(10, $q->getLimit());
        $this->assertSame(2, $q->getOffset());

        foreach ([
            fn() => (new SqlQuery($this->conn($typeId, $type)))->select('*')->from('users')->where(['is_admin=1 OR name' => 'x']),
            fn() => (new SqlQuery($this->conn($typeId, $type)))->orderBy('(SELECT 1)', 'ASC'),
            fn() => (new SqlQuery($this->conn($typeId, $type)))->orderBy('name', 'ASC; DROP TABLE users'),
            fn() => (new SqlQuery($this->conn($typeId, $type)))->groupBy('role) UNION SELECT 1 --'),
            fn() => $this->conn($typeId, $type)->criteriaToParams(new Criteria('name', "= 'x' OR 1=1 OR name =", 'a')),
        ] as $i => $fn) {
            try {
                $fn();
                $this->fail("case $i should throw");
            } catch (DbException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    /** @dataProvider dialects */
    public function testInlineLiteralsUseStandardQuoting(int $typeId, string $type, string $qid): void
    {
        $conn = $this->conn($typeId, $type);
        $sql  = $conn->interpolate('SELECT * FROM t WHERE a = ? AND b = \'keep ?\' AND c IN (?, ?)', ["x' OR 1=1 --", 5, null]);
        $this->assertStringContainsString("a = 'x'' OR 1=1 --'", $sql);
        $this->assertStringContainsString("'keep ?'", $sql);
        $this->assertStringContainsString('IN (5, NULL)', $sql);
        $this->assertSame("'a\\\\b'", (new class(DatabaseConnection::CONNTYPE_MYSQL, 'mysql') extends SqlDatabaseConnection {
            public function __construct(int $tid, string $t) { $this->typeId = $tid; $this->type = $t; }
        })->quoteValue('a\\b'), 'MySQL doubles the backslash');
        if ($typeId !== DatabaseConnection::CONNTYPE_MYSQL) {
            $this->assertSame("'a\\b'", $conn->quoteValue('a\\b'), 'standard SQL keeps the backslash');
            $this->assertSame("o''neil", $conn->escapeValue("o'neil"));
        }
    }

    /** @dataProvider dialects */
    public function testSubqueryCteAndSetOperationValuesAreBound(int $typeId, string $type, string $qid): void
    {
        $c   = $this->conn($typeId, $type);
        $cte = (new SqlQuery($c))->select('*')->from('users')->where(['email' => "x\\' ? "]);
        $q   = (new SqlQuery($c))
            ->with('t', $cte)
            ->select((new SqlQuery($c))->selectRaw('COUNT(*)')->from('orders')->where(['status' => 'paid']), 'n')
            ->from((new SqlQuery($c))->select('*')->from('users')->where(['role' => 'admin']), 'a')
            ->where(['name' => 'OR 1=1) --'])
            ->union((new SqlQuery($c))->select('*')->from('users')->where(['role' => 'guest']));
        $st = $q->toString();
        $this->assertStringNotContainsString("'", $st['sqlWithParams'], 'no value is written into the SQL text');
        $this->assertSame(["x\\' ? ", 'paid', 'admin', 'OR 1=1) --', 'guest'], $st['values']);
        $this->assertSame(5, substr_count($st['sqlWithParams'], '?'));
    }

    public function testMssqlLimitWithOffset(): void
    {
        $c = $this->conn(DatabaseConnection::CONNTYPE_MSSQL, 'mssql');
        $sql = (new SqlQuery($c))->select('*')->from('users')->orderBy('id', 'ASC')->limit(10, 20)->toString()['sqlWithParams'];
        $this->assertStringEndsWith('ORDER BY [id] ASC OFFSET 20 ROWS FETCH NEXT 10 ROWS ONLY', $sql);
        $this->assertStringNotContainsString('LIMIT', $sql);
        $this->assertStringNotContainsString('TOP', $sql);

        $sql = (new SqlQuery($c))->select('*')->from('users')->limit(10, 20)->toString()['sqlWithParams'];
        $this->assertStringEndsWith('ORDER BY (SELECT NULL) OFFSET 20 ROWS FETCH NEXT 10 ROWS ONLY', $sql);

        $sql = (new SqlQuery($c))->select('*')->from('users')->limit(5)->toString()['sqlWithParams'];
        $this->assertStringStartsWith('SELECT TOP 5 *', $sql);
        $this->assertStringNotContainsString('OFFSET', $sql);

        $sql = (new SqlQuery($c))->select('*')->distinct()->from('users')->limit(5)->toString()['sqlWithParams'];
        $this->assertStringStartsWith('SELECT DISTINCT TOP 5 *', $sql);

        $cte = (new SqlQuery($c))->select('*')->from('users');
        $sql = (new SqlQuery($c))->with('u', $cte)->select('*')->from('u')->limit(3)->toString()['sqlWithParams'];
        $this->assertStringStartsWith('WITH [u] AS (SELECT * FROM users ) SELECT TOP 3 *', $sql);
    }

    public function testOperatorAllowlistAndIdentifierRules(): void
    {
        $this->assertSame('NOT IN', DatabaseConnection::normalizeOperator(' not   in '));
        $this->assertSame('>=', DatabaseConnection::normalizeOperator('>='));
        $this->assertTrue(DatabaseConnection::isValidIdentifier('users.id'));
        $this->assertTrue(DatabaseConnection::isValidIdentifier('public.users.id'));
        $this->assertFalse(DatabaseConnection::isValidIdentifier('id; --'));
        $this->assertFalse(DatabaseConnection::isValidIdentifier('LOWER(email)'));
        $this->expectException(DbException::class);
        DatabaseConnection::normalizeOperator('= 1 OR 1 =');
    }

    public function testEmptyInListMatchesNothingInsteadOfBreakingTheQuery(): void
    {
        $r = $this->conn(DatabaseConnection::CONNTYPE_POSTGRES, 'postgres')->criteriaToParams(new Criteria('id', 'IN', []));
        $this->assertSame(['sql' => '1 = 0', 'values' => []], $r);
    }

    public function testCriteriaArrayKeysMustBeColumns(): void
    {
        $c = new Criteria(['id' => 5, 'deleted_at' => null, 'role' => ['a', 'b']]);
        $r = $this->conn(DatabaseConnection::CONNTYPE_POSTGRES, 'postgres')->criteriaToParams($c);
        $this->assertSame('id = ? AND deleted_at IS NULL AND role IN (?,?)', $r['sql']);
        $this->assertSame([5, 'a', 'b'], $r['values']);

        $this->expectException(DbException::class);
        new Criteria(['1=1 OR id' => 5]);
    }
}
