<?php

use PHPUnit\Framework\TestCase;
use Taphra\Cache\AbstractCacher;
use Taphra\Cache\Cache;
use Taphra\Cache\CacheRules;
use Taphra\DataStore;

/**
 * Regression tests for DataStore: insert() passes its links in the links
 * slot (not as SQL appended to the INSERT), the schema cache is keyed by
 * connection as well as table, and so is the query-result cache: two
 * databases that share a cache never get each other's rows.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\RequiresPhpExtension('pdo_sqlite')]
class DataStoreFixTest extends TestCase
{
    /** @var array<string, string> connection name => SQLite file */
    private array $files = [];

    /** @var array<string, mixed> DataStore statics saved in setUp() */
    private array $saved = [];

    protected function setUp(): void
    {
        // Let the framework wiring run now, so it does not replace ours later.
        if (class_exists(\Taphra\PackageWiring::class)) {
            \Taphra\PackageWiring::applyTo(DataStore::class);
        }
        foreach (['configResolver', 'schemaCacheRead', 'schemaCacheWrite', 'resultCacheDriver'] as $prop) {
            $this->saved[$prop] = $this->staticProp($prop)->getValue();
        }

        foreach (['dsfix_a' => 'title TEXT', 'dsfix_b' => 'body TEXT'] as $conn => $column) {
            $file = tempnam(sys_get_temp_dir(), 'taphra_dsfix_');
            $pdo  = new \PDO('sqlite:' . $file);
            $pdo->exec("CREATE TABLE dsfix_items (id INTEGER PRIMARY KEY AUTOINCREMENT, $column)");
            $this->files[$conn] = $file;
        }
        $files = $this->files;
        DataStore::setConfigResolver(static fn(string $name): array => [
            'type' => 'sqlite', 'name' => $files[$name], 'host' => '', 'port' => '',
            'user' => '', 'password' => '', 'persistent' => false, 'charset' => 'utf8', 'extra' => [],
        ]);
        DataStore::flushConnections();
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $prop => $value) {
            $this->staticProp($prop)->setValue(null, $value);
        }
        DataStore::flushConnections();
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    public function testInsertPassesLinksInTheLinksSlot(): void
    {
        $ds = $this->store('dsfix_a');
        $manager = new class {
            /** @var list<array> */
            public array $inserts = [];
            public function insert(...$args) { $this->inserts[] = $args; return true; }
            public function lastInsertId() { return 7; }
        };
        $ds->setConnectionManager($manager);

        $links = [['name' => 'hasMany', 'className' => 'Other']];
        $this->assertSame(7, $ds->insert(['title' => 'x'], $links));

        [$data, $table, $addendum, $passedLinks] = $manager->inserts[0] + [null, null, null, null];
        $this->assertSame(['title' => 'x'], $data);
        $this->assertSame('dsfix_items', $table);
        $this->assertSame('', $addendum, 'links must never reach the SQL addendum');
        $this->assertSame($links, $passedLinks);
    }

    public function testSchemaCacheKeepsSameNamedTablesOfTwoConnectionsApart(): void
    {
        $cache = new \ArrayObject();
        DataStore::setSchemaCache(
            static fn(string $key) => $cache[$key] ?? false,
            static function (string $key, $definition) use ($cache): void { $cache[$key] = $definition; }
        );

        $a = $this->store('dsfix_a');
        $b = $this->store('dsfix_b');

        $this->assertArrayHasKey('title', $a->dataDefinition);
        $this->assertArrayHasKey('body', $b->dataDefinition, 'dsfix_b must not get dsfix_a\'s cached columns');
        $this->assertArrayNotHasKey('title', $b->dataDefinition);
        $this->assertSame(['dsfix_a/dsfix_items', 'dsfix_b/dsfix_items'], array_keys($cache->getArrayCopy()));

        // A second DataStore on dsfix_b is served from its own entry.
        $this->assertArrayHasKey('body', $this->store('dsfix_b')->dataDefinition);
    }

    // ── Query-result cache ────────────────────────────────────────────────────

    public function testResultCacheKeepsTwoDatabasesApart(): void
    {
        $this->seed('tenant-a-private', 'tenant-b-private');
        $this->useResultCache();
        $rules = new CacheRules([], 60);

        // Same table, same query, two databases.
        $a = $this->store('dsfix_a')->find(['id' => 1], 0, 0, false, false, false, $rules)->first();
        $b = $this->store('dsfix_b')->find(['id' => 1], 0, 0, false, false, false, $rules)->first();

        $this->assertSame('tenant-a-private', $a['title']);
        $this->assertSame('tenant-b-private', $b['body'], "database B must not get database A's cached row");
        $this->assertArrayNotHasKey('title', $b->toArray());

        $this->pdo('dsfix_b')->exec("INSERT INTO dsfix_items (body) VALUES ('second')");
        $this->assertSame(1, $this->store('dsfix_a')->findCount([], $rules));
        $this->assertSame(2, $this->store('dsfix_b')->findCount([], $rules), "B's count is not A's cached count");
    }

    public function testResultCacheStillHitsForTheSameDatabase(): void
    {
        $this->seed('before', 'b');
        $cache = $this->useResultCache();
        $rules = new CacheRules([], 60);

        $this->store('dsfix_a')->find(['id' => 1], 0, 0, false, false, false, $rules);
        $this->pdo('dsfix_a')->exec("UPDATE dsfix_items SET title = 'after' WHERE id = 1");

        $again = $this->store('dsfix_a')->find(['id' => 1], 0, 0, false, false, false, $rules)->first();
        $this->assertSame('before', $again['title'], 'served from the cache');
        $this->assertNotEmpty($cache->driver->data);
        foreach (array_keys($cache->driver->data) as $key) {
            $this->assertStringNotContainsString($this->files['dsfix_a'], (string) $key, 'no connection details in the key');
        }
    }

    public function testInvalidationEventRefreshesEveryDatabase(): void
    {
        $this->seed('a1', 'b1');
        $cache = $this->useResultCache();
        $rules = new CacheRules(['dsfix.items.changed' => []], 60);

        $this->store('dsfix_a')->find(['id' => 1], 0, 0, false, false, false, $rules);
        $this->store('dsfix_b')->find(['id' => 1], 0, 0, false, false, false, $rules);
        $this->pdo('dsfix_a')->exec("UPDATE dsfix_items SET title = 'a2' WHERE id = 1");
        $this->pdo('dsfix_b')->exec("UPDATE dsfix_items SET body = 'b2' WHERE id = 1");

        $this->assertTrue($cache->triggerCacheEvent('dsfix.items.changed'));

        $this->assertSame('a2', $this->store('dsfix_a')->find(['id' => 1], 0, 0, false, false, false, $rules)->first()['title']);
        $this->assertSame('b2', $this->store('dsfix_b')->find(['id' => 1], 0, 0, false, false, false, $rules)->first()['body']);
    }

    /** Row id 1 in each database: title $a in dsfix_a, body $b in dsfix_b. */
    private function seed(string $a, string $b): void
    {
        $this->pdo('dsfix_a')->prepare('INSERT INTO dsfix_items (id, title) VALUES (1, ?)')->execute([$a]);
        $this->pdo('dsfix_b')->prepare('INSERT INTO dsfix_items (id, body) VALUES (1, ?)')->execute([$b]);
    }

    private function pdo(string $connection): \PDO
    {
        $pdo = new \PDO('sqlite:' . $this->files[$connection]);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        return $pdo;
    }

    /**
     * Route DataStore's result cache through a real Cache (its own key
     * composition) on an in-memory driver both databases share.
     */
    private function useResultCache(): Cache
    {
        $driver = new class extends AbstractCacher {
            /** @var array<string, mixed> */
            public array $data = [];
            public function __construct(mixed $config = '') {}
            public function write(mixed $key, mixed $value, mixed $ttl = 0): bool { $this->data[$key] = $value; return true; }
            public function read(mixed $key, bool &$found): mixed { $found = array_key_exists($key, $this->data); return $found ? $this->data[$key] : false; }
            public function delete(mixed $key): bool { unset($this->data[$key]); return true; }
            public function clear(mixed $app = ''): bool { $this->data = []; return true; }
        };
        $cache = new class($driver) extends Cache {
            public AbstractCacher $driver;
            public function __construct(AbstractCacher &$driver)
            {
                parent::__construct($driver);
                $this->driver = $driver;
            }
        };
        DataStore::setResultCacheDriver(static fn($callback, $args, $rules) => $cache->getCachedFunctionOutput($callback, $args, $rules));
        return $cache;
    }

    private function store(string $connection): DataStore
    {
        return new class($connection, 'dsfix_items') extends DataStore {};
    }

    private function staticProp(string $name): \ReflectionProperty
    {
        $prop = new \ReflectionProperty(DataStore::class, $name);
        $prop->setAccessible(true);
        return $prop;
    }
}
