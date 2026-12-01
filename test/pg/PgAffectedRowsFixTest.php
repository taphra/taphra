<?php

require_once __DIR__ . '/PgTestCase.php';

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/**
 * Regression tests for #2 on a real PostgreSQL server: execute() with
 * parameters returns the rows the statement changed (it used to add one per
 * value row), and a multi-row UPDATE (one execution per value row) sums the
 * rows of every execution in affectedRows().
 */
#[Group('pg')]
#[RequiresPhpExtension('pdo_pgsql')]
class PgAffectedRowsFixTest extends PgTestCase
{
    /** Create pg_affected_probe with two rows whose s is 'a'. */
    protected function setUp(): void
    {
        self::$pdo->exec('DROP TABLE IF EXISTS pg_affected_probe');
        self::$pdo->exec('CREATE TABLE pg_affected_probe (id SERIAL PRIMARY KEY, s TEXT)');
        self::$pdo->exec("INSERT INTO pg_affected_probe (s) VALUES ('a'), ('a')");
    }

    /** Drop the probe table. */
    public static function tearDownAfterClass(): void
    {
        if (isset(self::$pdo)) {
            self::$pdo->exec('DROP TABLE IF EXISTS pg_affected_probe');
        }
    }

    public function testExecuteWithParametersReturnsTheRowsItChanged(): void
    {
        $db = self::$conn;

        $this->assertSame(0, $db->execute('UPDATE pg_affected_probe SET s = ? WHERE s = ?', ['b', 'zzz']), 'no row matched');
        $this->assertSame(2, $db->execute('UPDATE pg_affected_probe SET s = ? WHERE s = ?', ['b', 'a']));
        $this->assertSame(1, $db->execute('INSERT INTO pg_affected_probe (s) VALUES (?)', ['c']));
        $this->assertSame(1, $db->execute('DELETE FROM pg_affected_probe WHERE s = ?', ['c']));
        $this->assertSame(2, $db->execute("UPDATE pg_affected_probe SET s = 'd' WHERE s = 'b'"), 'without parameters, as before');
    }

    public function testAMultiRowUpdateSumsTheRowsOfEveryExecution(): void
    {
        // A list of rows is one UPDATE run once per row: each run changes both rows.
        $this->assertTrue(self::$conn->update('s IS NOT NULL', [['s' => 'x'], ['s' => 'y']], 'pg_affected_probe'));
        $this->assertSame(4, self::$conn->affectedRows());

        $this->assertTrue(self::$conn->update('s = \'none\'', [['s' => 'x'], ['s' => 'y']], 'pg_affected_probe'));
        $this->assertSame(0, self::$conn->affectedRows());
    }

    public function testDataStoreWritesKeepTheirReturnValues(): void
    {
        self::registerConnection('pg_affected');
        \Taphra\DataStore::flushConnections();
        $ds = new class extends \Taphra\DataStore {
            public $connection = 'pg_affected';
            public $objectName = 'pg_affected_probe';
        };

        $id = $ds->insert(['s' => 'c']);
        $this->assertIsNumeric($id);
        $this->assertTrue($ds->update(['s' => 'zzz'], ['s' => 'b']), 'no row matched is still a success');
        $this->assertSame(0, $ds->getconnectionManager()->getConnection()->affectedRows());
        $this->assertTrue($ds->update(['s' => 'a'], ['s' => 'b']));
        $this->assertSame(2, $ds->getconnectionManager()->getConnection()->affectedRows());
        $this->assertTrue($ds->delete(['s' => 'b']));
        $this->assertSame(2, $ds->getconnectionManager()->getConnection()->affectedRows());
        $this->assertSame(1, $ds->findCount());
        \Taphra\DataStore::flushConnections();
    }
}
