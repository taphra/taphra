<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Taphra\Criteria;
use Taphra\DatabaseConnection;
use Taphra\SqlDatabaseConnection;
use Taphra\SqlQuery;

/**
 * Regression tests for #16: a multi-row UPDATE (a list of value rows, one run
 * of the statement per row) bound only the SET values on each run, not the
 * WHERE values, in the PostgreSQL, SQLite (which inherits the PostgreSQL
 * adapter), MSSQL and MySQL adapters. A bound WHERE then failed with a
 * parameter count error. Each run's value list is now the row's SET values
 * followed by the WHERE values. No MSSQL or MySQL server is needed: the
 * generated statements and bindings are checked here, SQLite runs for real,
 * and test/pg/PgMultiRowUpdateFixTest.php runs on PostgreSQL.
 */
#[Group('unit')]
class SqlMultiRowUpdateFixTest extends TestCase
{
    /**
     * Stub connections (type only), so SqlQuery::toString() picks each adapter.
     *
     * @return array<string, array{0: SqlDatabaseConnection, 1: string}> label => [connection, quote character]
     */
    public static function adapters(): array
    {
        $stub = static fn(int $typeId, string $type): SqlDatabaseConnection => new class($typeId, $type) extends SqlDatabaseConnection {
            /** Set the type without connecting. */
            public function __construct(int $tid, string $t) { $this->typeId = $tid; $this->type = $t; }
        };
        return [
            'postgres' => [$stub(DatabaseConnection::CONNTYPE_POSTGRES, 'postgres'), '"'],
            'sqlite'   => [$stub(DatabaseConnection::CONNTYPE_SQLITE, 'sqlite'), '"'],
            'mysql'    => [$stub(DatabaseConnection::CONNTYPE_MYSQL, 'mysql'), '`'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('adapters')]
    public function testEachRunBindsItsSetValuesThenTheWhereValues(SqlDatabaseConnection $conn, string $q): void
    {
        $criteria = new Criteria('k', '=', 'a');
        $criteria->add('n', '>', 2);
        $st = (new SqlQuery())->update('t', [['s' => 'x', 'm' => 1], ['s' => 'y', 'm' => 2]], $criteria)->toString($conn);

        $this->assertTrue($st['multi']);
        $this->assertSame(4, substr_count($st['sqlWithParams'], '?'), 'two SET and two WHERE placeholders');
        $this->assertStringStartsWith("UPDATE {$q}t{$q} SET {$q}s{$q}=?,{$q}m{$q}=? WHERE ", $st['sqlWithParams']);
        $this->assertSame([['x', 1, 'a', 2], ['y', 2, 'a', 2]], $st['values']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('adapters')]
    public function testAnArraySelectorIsBoundOnEachRunToo(SqlDatabaseConnection $conn, string $q): void
    {
        $st = (new SqlQuery())->update('t', [['s' => 'x'], ['s' => 'y']], ['id' => 7])->toString($conn);

        $this->assertSame([['x', 7], ['y', 7]], $st['values']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('adapters')]
    public function testARawStringSelectorHasNoWhereValues(SqlDatabaseConnection $conn, string $q): void
    {
        $st = (new SqlQuery())->update('t', [['s' => 'x'], ['s' => 'y']], 's IS NOT NULL')->toString($conn);

        $this->assertSame([['x'], ['y']], $st['values']);
        $this->assertStringEndsWith(' WHERE s IS NOT NULL', $st['sqlWithParams']);
    }

    public function testMssqlBindsTheWhereValuesOnEachRun(): void
    {
        $conn = new class extends SqlDatabaseConnection {
            /** Set the type without connecting. */
            public function __construct() { $this->typeId = DatabaseConnection::CONNTYPE_MSSQL; $this->type = 'mssql'; }
        };
        $st = (new SqlQuery())->update('t', [['s' => 'x'], ['s' => 'y']], new Criteria('k', '=', 'a'))->toString($conn);

        $this->assertTrue($st['multi']);
        $this->assertSame('UPDATE [t] SET [s]=? WHERE k = ?', $st['sqlWithParams']);
        $this->assertSame([['x', 'a'], ['y', 'a']], $st['values']);
    }

    public function testASingleRowUpdateIsUnchanged(): void
    {
        foreach (self::adapters() as $label => [$conn]) {
            $st = (new SqlQuery())->update('t', ['s' => 'x'], new Criteria('k', '=', 'a'))->toString($conn);
            $this->assertArrayNotHasKey('multi', $st, $label);
            $this->assertSame(['x', 'a'], $st['values'], $label);
        }
    }

    #[RequiresPhpExtension('pdo_sqlite')]
    public function testAMultiRowUpdateRunsOnSqlite(): void
    {
        $db = new SqlDatabaseConnection('sqlite', '', '', ':memory:', 'utf8', '', '', '', false);
        $db->execute('CREATE TABLE t (id INTEGER PRIMARY KEY, k TEXT, s TEXT)');
        foreach (['a', 'b', 'a'] as $k) {
            $db->execute('INSERT INTO t (k, s) VALUES (?, ?)', [$k, '0']);
        }

        $this->assertTrue($db->update(new Criteria('k', '=', 'a'), [['s' => 'x'], ['s' => 'y']], 't'));
        $this->assertSame(4, $db->affectedRows(), 'each of the two runs changes the two rows of kind a');
        $this->assertTrue($db->update(['k' => 'b'], [['s' => 'p'], ['s' => 'q']], 't'));
        $this->assertSame(2, $db->affectedRows());

        $rows = $db->query('SELECT k, s FROM t ORDER BY id', true, false);
        $this->assertSame([['k' => 'a', 's' => 'y'], ['k' => 'b', 's' => 'q'], ['k' => 'a', 's' => 'y']], $rows);
    }
}
