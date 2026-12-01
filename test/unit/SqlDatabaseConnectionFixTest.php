<?php

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Taphra\SqlDatabaseConnection;

/**
 * Regression tests for SqlDatabaseConnection:
 *
 * - connect(): "param.*" keys in the extra parameters become DSN parameters
 *   (they used to throw "[] operator not supported for strings").
 * - execute() with parameters returns the rows the statement changed (#2): it
 *   used to add one per value row, so an UPDATE that matched nothing returned
 *   1. A statement run once per value row ('multi') sums its rowCount()s.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
class SqlDatabaseConnectionFixTest extends TestCase
{
    public function testParamKeysAreAddedToTheDsn(): void
    {
        $conn = $this->dsnRecorder();
        $conn->connect('mysql', 'db.example', 3306, 'app', 'utf8mb4', 'u', 'p', '', false, [
            'param.sslmode' => 'require',
            'option.other'  => 'ignored',
        ]);

        $this->assertSame('mysql:host=db.example;charset=utf8mb4;dbname=app;port=3306;sslmode=require', $conn->dsn);
    }

    public function testNoParamKeysLeaveTheDsnAlone(): void
    {
        $conn = $this->dsnRecorder();
        $conn->connect('mysql', 'db.example', 3306, 'app', 'utf8mb4', 'u', 'p', '', false, ['option.other' => 'x']);
        $this->assertSame('mysql:host=db.example;charset=utf8mb4;dbname=app;port=3306', $conn->dsn);

        $conn->connect('mysql', 'db.example', false, 'app', 'utf8mb4', 'u', 'p', '', false, []);
        $this->assertSame('mysql:host=db.example;charset=utf8mb4;dbname=app', $conn->dsn);
    }

    #[RequiresPhpExtension('pdo_sqlite')]
    public function testExecuteWithParametersReturnsTheRowsItChanged(): void
    {
        $db = $this->sqliteWithTwoRows();

        $this->assertSame(0, $db->execute('UPDATE t SET s = ? WHERE s = ?', ['b', 'zzz']), 'no row matched');
        $this->assertSame(0, $db->affectedRows());
        $this->assertSame(2, $db->execute('UPDATE t SET s = ? WHERE s = ?', ['b', 'a']));
        $this->assertSame(1, $db->execute('INSERT INTO t (s) VALUES (?)', ['c']));
        $this->assertSame(1, $db->execute('DELETE FROM t WHERE s = :s', [':s' => 'c']));
        $this->assertSame(2, $db->execute("UPDATE t SET s = 'd' WHERE s = 'b'"), 'without parameters, as before');
        $this->assertSame(0, $db->execute("UPDATE t SET s = 'd' WHERE s = 'zzz'"));
    }

    #[RequiresPhpExtension('pdo_sqlite')]
    public function testAStatementRunOncePerValueRowSumsTheRowsItChanged(): void
    {
        $db = $this->sqliteWithTwoRows();
        $db->execute('INSERT INTO t (s) VALUES (?)', ['b']);

        $ok = $db->executeStatement([
            'sqlWithParams' => 'UPDATE t SET s = ? WHERE s = ?',
            'values'        => [['x', 'a'], ['y', 'b'], ['z', 'nothing']],
            'multi'         => true,
        ]);

        $this->assertTrue($ok);
        $this->assertSame(3, $db->affectedRows(), '2 rows for a, 1 for b, 0 for nothing');
    }

    #[RequiresPhpExtension('pdo_sqlite')]
    public function testInsertUpdateAndDeleteStillReturnTrueAndCountTheirRows(): void
    {
        $db = $this->sqliteWithTwoRows();

        $this->assertTrue($db->insert(['s' => 'c'], 't'));
        $this->assertSame(1, $db->affectedRows());
        $this->assertTrue($db->update(['s' => 'zzz'], ['s' => 'b'], 't'), 'no row matched is still a success');
        $this->assertSame(0, $db->affectedRows());
        $this->assertTrue($db->update(['s' => 'a'], ['s' => 'b'], 't'));
        $this->assertSame(2, $db->affectedRows());
        $this->assertTrue($db->delete(['s' => 'b'], 't'));
        $this->assertSame(2, $db->affectedRows());
        $this->assertSame(1, (int) $db->findCount([], 't'));
    }

    /** An in-memory SQLite connection with a table t holding two rows whose s is 'a'. */
    private function sqliteWithTwoRows(): SqlDatabaseConnection
    {
        $db = new SqlDatabaseConnection('sqlite', '', '', ':memory:', 'utf8', '', '', '', false);
        $db->execute('CREATE TABLE t (id INTEGER PRIMARY KEY, s TEXT)');
        $db->execute('INSERT INTO t (s) VALUES (?)', ['a']);
        $db->execute('INSERT INTO t (s) VALUES (?)', ['a']);
        return $db;
    }

    /** A connection that records the DSN instead of opening it. */
    private function dsnRecorder(): SqlDatabaseConnection
    {
        return new class extends SqlDatabaseConnection {
            public string $dsn = '';
            public function __construct() {}
            protected function _dsnConnect($dsn, $username, $password, $persistent = true, $extraParams = []) {
                $this->dsn = $dsn;
                return true;
            }
        };
    }
}
