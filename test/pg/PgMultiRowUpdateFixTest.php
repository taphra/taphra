<?php

require_once __DIR__ . '/PgTestCase.php';

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Taphra\Criteria;
use Taphra\SqlQuery;

/**
 * Regression tests for #16 on a real PostgreSQL server: a multi-row UPDATE
 * (a list of value rows, one run of the statement per row) did not bind the
 * WHERE values on each run. Only the SET values were bound, so a bound WHERE
 * (a Criteria, an array selector or where()) failed with a parameter count
 * error. Each run now binds its SET values followed by the WHERE values.
 */
#[Group('pg')]
#[RequiresPhpExtension('pdo_pgsql')]
class PgMultiRowUpdateFixTest extends PgTestCase
{
    /** Create pg_multi_probe: two rows of kind 'a', one of kind 'b'. */
    protected function setUp(): void
    {
        self::$pdo->exec('DROP TABLE IF EXISTS pg_multi_probe');
        self::$pdo->exec('CREATE TABLE pg_multi_probe (id SERIAL PRIMARY KEY, k TEXT, s TEXT)');
        self::$pdo->exec("INSERT INTO pg_multi_probe (k, s) VALUES ('a', '0'), ('b', '0'), ('a', '0')");
    }

    /** Drop the probe table. */
    public static function tearDownAfterClass(): void
    {
        if (isset(self::$pdo)) {
            self::$pdo->exec('DROP TABLE IF EXISTS pg_multi_probe');
        }
    }

    public function testEachRunBindsTheWhereValuesOfACriteria(): void
    {
        $rows = [['s' => 'x'], ['s' => 'y']];

        $this->assertTrue(self::$conn->update(new Criteria('k', '=', 'a'), $rows, 'pg_multi_probe'));
        $this->assertSame(4, self::$conn->affectedRows(), 'each of the two runs changes the two rows of kind a');
        $this->assertSame(['a' => 'y', 'b' => '0'], $this->states());
    }

    public function testEachRunBindsTheWhereValuesOfAnArraySelector(): void
    {
        $this->assertTrue(self::$conn->update(['k' => 'b'], [['s' => 'p'], ['s' => 'q']], 'pg_multi_probe'));
        $this->assertSame(2, self::$conn->affectedRows());
        $this->assertSame(['a' => '0', 'b' => 'q'], $this->states());
    }

    public function testAQueryWithWhereAndReturningRunsOncePerRow(): void
    {
        $rows = (new SqlQuery(self::$conn))
            ->update('pg_multi_probe', [['s' => 'm'], ['s' => 'n']])
            ->where(['k' => 'a'])
            ->returning(['s'])
            ->execute();

        $this->assertSame(['m', 'm', 'n', 'n'], array_column($rows, 's'));
        $this->assertSame(['a' => 'n', 'b' => '0'], $this->states());
    }

    public function testADataStoreUpdateWithAListOfRows(): void
    {
        self::registerConnection('pg_multi');
        \Taphra\DataStore::flushConnections();
        $ds = new class extends \Taphra\DataStore {
            public $connection = 'pg_multi';
            public $objectName = 'pg_multi_probe';
        };

        $this->assertTrue($ds->update(['k' => 'a'], [['s' => 'u'], ['s' => 'v']]));
        $this->assertSame(['a' => 'v', 'b' => '0'], $this->states());
        \Taphra\DataStore::flushConnections();
    }

    /**
     * The value of s for each kind, read with the raw PDO handle.
     *
     * @return array<string, string>
     */
    private function states(): array
    {
        $out = [];
        foreach (self::$pdo->query('SELECT DISTINCT k, s FROM pg_multi_probe ORDER BY k')->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $this->assertArrayNotHasKey($r['k'], $out, "rows of kind {$r['k']} disagree");
            $out[$r['k']] = $r['s'];
        }
        return $out;
    }
}
