<?php

use PHPUnit\Framework\TestCase;
use Taphra\DataStore;
use Taphra\DataStoreCollection;
use Taphra\DataStoreQueryBuilder;
use Taphra\DataStoreRow;
use Taphra\Db\DbException;

/** The DataStore the DataStoreQueryBuilderFixTest queries. */
class QbFixItemStore extends DataStore
{
    public $connection = 'qbfix';
    public $objectName = 'qbfix_items';
    public $noCache    = true;
    protected $casts   = ['active' => 'bool', 'metadata' => 'json'];
}

/**
 * Regression tests for DataStoreQueryBuilder: raw, grouped and JSON-ordered
 * queries give typed rows like the others (first() used to throw a
 * TypeError), paginate() on a grouped query counts groups while sum(),
 * avg(), min() and max() refuse one, and a sub-query builder changed after
 * use is seen by the parent.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\RequiresPhpExtension('pdo_sqlite')]
class DataStoreQueryBuilderFixTest extends TestCase
{
    private string $file = '';
    private mixed $savedResolver = null;

    protected function setUp(): void
    {
        if (class_exists(\Taphra\PackageWiring::class)) {
            \Taphra\PackageWiring::applyTo(DataStore::class);
        }
        $this->savedResolver = $this->resolverProp()->getValue();

        $this->file = tempnam(sys_get_temp_dir(), 'taphra_qbfix_');
        $pdo = new \PDO('sqlite:' . $this->file);
        $pdo->exec('CREATE TABLE qbfix_items (id INTEGER PRIMARY KEY, category TEXT, active INT, metadata TEXT)');
        $pdo->exec("INSERT INTO qbfix_items VALUES (1,'a',1,'{\"a\":1}'),(2,'a',1,'{}'),(3,'a',0,'{}'),(4,'b',0,'{}')");

        $file = $this->file;
        DataStore::setConfigResolver(static fn(string $name): array => [
            'type' => 'sqlite', 'name' => $file, 'host' => '', 'port' => '',
            'user' => '', 'password' => '', 'persistent' => false, 'charset' => 'utf8', 'extra' => [],
        ]);
        DataStore::flushConnections();
    }

    protected function tearDown(): void
    {
        $this->resolverProp()->setValue(null, $this->savedResolver);
        DataStore::flushConnections();
        @unlink($this->file);
    }

    // ── F02: raw and grouped queries give the same rows ──────────────────────

    public function testWhereRawFirstReturnsACastRow(): void
    {
        $row = $this->builder()->whereRaw('id = ?', [1])->first();

        $this->assertInstanceOf(DataStoreRow::class, $row);
        $this->assertTrue($row['active']);
        $this->assertSame(['a' => 1], $row['metadata']);
    }

    public function testSelectRawFirstReturnsARow(): void
    {
        $row = $this->builder()->selectRaw('*')->where('id', 2)->first();

        $this->assertInstanceOf(DataStoreRow::class, $row);
        $this->assertSame(2, (int) $row['id']);
    }

    public function testOrderByRawRowsAreCastAndKeepTheirDataStore(): void
    {
        $rows = $this->builder()->orderByRaw('id DESC')->get();

        $this->assertSame(QbFixItemStore::class, $this->collectionClass($rows));
        $first = $rows->first();
        $this->assertInstanceOf(DataStoreRow::class, $first);
        $this->assertSame(4, (int) $first['id']);
        $this->assertFalse($first['active']);
        $this->assertSame([], $first['metadata']);
    }

    public function testRawAndPlainQueriesGiveTheSameRows(): void
    {
        $plain = $this->builder()->where('id', 1)->first()->toArray();
        $raw   = $this->builder()->whereRaw('id = ?', [1])->first()->toArray();

        $this->assertSame($plain, $raw);
    }

    // ── F03: grouped pagination counts groups ─────────────────────────────────

    public function testGroupedPaginationCountsGroups(): void
    {
        $page = $this->builder()->selectRaw('category')->groupBy('category')->paginate(1);

        $this->assertSame(2, $page->total);
        $this->assertSame(2, $page->lastPage);
        $this->assertCount(1, $page->items);
    }

    public function testGroupedCountRespectsHavingAndWhere(): void
    {
        $grouped = $this->builder()->selectRaw('category, COUNT(*) AS n')->groupBy('category');
        $this->assertSame(2, $grouped->count());

        $big = $this->builder()->selectRaw('category, COUNT(*) AS n')->groupBy('category')->having('COUNT(*) > 1');
        $this->assertSame(1, $big->count());

        $active = $this->builder()->selectRaw('category')->where('active', 1)->groupBy('category');
        $this->assertSame(1, $active->count(), 'only category a has active rows');
    }

    public function testGroupedSumAvgMinMaxThrowInsteadOfAGroupValue(): void
    {
        foreach (['sum', 'avg', 'min', 'max'] as $fn) {
            foreach ([
                'groupBy' => fn() => $this->builder()->groupBy('category'),
                'having'  => fn() => $this->builder()->having('COUNT(*) > 0'),
            ] as $kind => $make) {
                try {
                    $make()->{$fn}('id');
                    $this->fail("$fn() on a $kind query must throw");
                } catch (DbException $e) {
                    $this->assertStringContainsString("$fn() cannot run on a grouped query", $e->getMessage());
                    $this->assertStringContainsString('selectRaw()', $e->getMessage());
                    $this->assertStringContainsString('get()', $e->getMessage());
                }
            }
        }
    }

    public function testUngroupedAggregatesStillWork(): void
    {
        $this->assertSame(10, (int) $this->builder()->sum('id'));
        $this->assertSame(1, (int) $this->builder()->min('id'));
        $this->assertSame(4, (int) $this->builder()->max('id'));
        $this->assertEquals(2.5, (float) $this->builder()->avg('id'));
        $this->assertSame(2, $this->builder()->groupBy('category')->count(), 'count() counts groups');
    }

    public function testUngroupedCountIsUnchanged(): void
    {
        $this->assertSame(4, $this->builder()->count());
        $this->assertSame(2, $this->builder()->where('active', 1)->count());
    }

    // ── F04: a changed sub-query is seen by the parent ────────────────────────

    public function testParentSeesASubqueryChangedAfterUse(): void
    {
        $sub    = $this->builder()->selectRaw('id')->where('active', 1);
        $parent = $this->builder()->whereInSubquery('id', $sub);

        $this->assertSame(2, $parent->count());

        $sub->where('id', 1);
        $this->assertSame(1, $parent->count());
        $this->assertSame([1], array_map(fn($r) => (int) $r['id'], $parent->get()->toArray()));
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function builder(): DataStoreQueryBuilder
    {
        return new DataStoreQueryBuilder(new QbFixItemStore());
    }

    private function collectionClass(DataStoreCollection $c): ?string
    {
        $prop = new \ReflectionProperty(DataStoreCollection::class, 'datastoreClass');
        $prop->setAccessible(true);
        return $prop->getValue($c);
    }

    private function resolverProp(): \ReflectionProperty
    {
        $prop = new \ReflectionProperty(DataStore::class, 'configResolver');
        $prop->setAccessible(true);
        return $prop;
    }
}
