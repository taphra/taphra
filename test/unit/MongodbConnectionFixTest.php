<?php

use PHPUnit\Framework\TestCase;
use Taphra\Criteria;
use Taphra\DataStore;
use Taphra\Db\DbException;
use Taphra\DocDatabaseConnection;
use Taphra\MongodbConnection;
use Taphra\SqlRawExpr;

/**
 * Regression tests for MongoDB connections: a condition with no MongoDB
 * filter (a SQL string, a raw SQL expression, an unknown operator) throws
 * instead of becoming an empty filter that matches every document; update()
 * and delete() refuse an empty filter; DataStore key conditions use the
 * field name unquoted; and DataStore::insert() gets the inserted id.
 *
 * No MongoDB server or library is needed: the database object is replaced
 * by a recorder.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
class MongodbConnectionFixTest extends TestCase
{
    private mixed $savedResolver = null;

    protected function setUp(): void
    {
        if (class_exists(\Taphra\PackageWiring::class)) {
            \Taphra\PackageWiring::applyTo(DataStore::class);
        }
        $this->savedResolver = $this->resolverProp()->getValue();
        DataStore::setConfigResolver(static fn(string $name): array => [
            'type' => 'mongodb', 'host' => '', 'port' => '', 'name' => 'app',
            'user' => '', 'password' => '', 'persistent' => false, 'charset' => 'utf8', 'extra' => [],
        ]);
    }

    protected function tearDown(): void
    {
        $this->resolverProp()->setValue(null, $this->savedResolver);
    }

    // ── The connection ────────────────────────────────────────────────────────

    public function testStringConditionThrowsForEveryOperation(): void
    {
        [$mongo, $db] = $this->mongo();

        foreach ([
            'find'      => fn() => $mongo->find('id = 1', 'posts'),
            'findCount' => fn() => $mongo->findCount('id = 1', 'posts'),
            'update'    => fn() => $mongo->update(['title' => 'x'], 'id = 1', 'posts'),
            'delete'    => fn() => $mongo->delete('id = 1', 'posts'),
        ] as $operation => $call) {
            try {
                $call();
                $this->fail("$operation() must refuse a SQL string condition");
            } catch (DbException $e) {
                $this->assertStringContainsString("SQL string condition 'id = 1'", $e->getMessage());
            }
        }
        $this->assertSame([], $db->calls, 'nothing reaches the collection');
    }

    public function testUpdateAndDeleteRefuseAnEmptyFilter(): void
    {
        [$mongo, $db] = $this->mongo();

        foreach ([null, [], new Criteria()] as $empty) {
            foreach (['delete', 'update'] as $operation) {
                try {
                    $operation === 'delete'
                        ? $mongo->delete($empty, 'posts')
                        : $mongo->update(['title' => 'x'], $empty, 'posts');
                    $this->fail("$operation() must refuse an empty filter");
                } catch (DbException $e) {
                    $this->assertStringContainsString("refusing to $operation every document of 'posts'", $e->getMessage());
                }
            }
        }
        $this->assertSame([], $db->calls);
    }

    public function testUntranslatableCriteriaThrow(): void
    {
        [$mongo] = $this->mongo();

        foreach ([
            new Criteria('deleted_at IS NULL'),                       // raw SQL expression
            new Criteria('title', 'NOT LIKE', 'x%'),                  // no MongoDB match
            new Criteria('expires', '<=', new SqlRawExpr('NOW()')),   // SQL value
            new Criteria('age', 'BETWEEN', [18]),                     // one bound
            [0 => 'id = 1'],                                          // no field name
        ] as $condition) {
            try {
                $mongo->parseConditions($condition);
                $this->fail('an untranslatable condition must throw');
            } catch (DbException $e) {
                $this->assertStringContainsString('cannot translate', $e->getMessage());
            }
        }
    }

    public function testTranslatableConditionsStillWork(): void
    {
        [$mongo, $db] = $this->mongo();

        $this->assertSame(['status' => 'live'], $mongo->parseConditions(['status' => 'live']));
        $this->assertSame(['n' => ['$ne' => 2]], $mongo->parseConditions(new Criteria('n', '<>', 2)));
        $this->assertSame(
            ['$and' => [['status' => 'live'], ['n' => ['$gt' => 1]]]],
            $mongo->parseConditions(['status' => 'live', 0 => new Criteria('n', '>', 1)])
        );

        $mongo->delete(['id' => 7], 'posts');
        $this->assertSame([['posts', 'deleteMany', [['id' => 7]]]], $db->calls);
    }

    // ── DataStore on a MongoDB connection ─────────────────────────────────────

    public function testDataStoreDeleteWithAStringConditionThrows(): void
    {
        [$ds, $db] = $this->store();

        try {
            $ds->delete('id = 1');
            $this->fail('a SQL string must not delete anything on MongoDB');
        } catch (DbException $e) {
            $this->assertStringContainsString("SQL string condition 'id = 1'", $e->getMessage());
        }
        $this->assertSame([], $db->calls, 'deleteMany is never called');
    }

    public function testDataStoreDeleteWithoutConditionsNeverDeletesEverything(): void
    {
        [$ds, $db] = $this->store();

        // No condition and no loaded record: DataStore does nothing, on every driver.
        $this->assertFalse($ds->delete([]));

        // An empty Criteria reaches the connection, which refuses it.
        try {
            $ds->delete(new Criteria());
            $this->fail('an empty Criteria must not delete every document');
        } catch (DbException $e) {
            $this->assertStringContainsString('refusing to delete every document', $e->getMessage());
        }
        $this->assertSame([], $db->calls, 'deleteMany is never called with an empty filter');
    }

    public function testKeyConditionUsesTheFieldNameUnquoted(): void
    {
        [$ds, $db] = $this->store(['id']);

        $ds->set('id', 5);
        $ds->delete();

        $this->assertSame([['posts', 'deleteMany', [['id' => 5]]]], $db->calls, 'not `id`');
    }

    public function testInsertReturnsTheInsertedIdForADeclaredKey(): void
    {
        [$ds, $db] = $this->store(['id']);

        $this->assertSame('66a1f0c2e4b0a1b2c3d4e5f6', $ds->insert(['title' => 'x']));
        $this->assertSame([['posts', 'insertOne', [['title' => 'x'], []]]], $db->calls);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * A MongodbConnection whose database object records collection calls.
     *
     * @return array{0: MongodbConnection, 1: object}
     */
    private function mongo(): array
    {
        $db    = $this->recordingDatabase();
        $mongo = new class extends MongodbConnection {
            public function __construct($host = false, $port = false, $name = '', $charset = 'utf8', $username = '', $password = '', $persistent = true, $extraParams = []) {}
            public function useDatabase(object $db): static
            {
                $this->db = $db;
                return $this;
            }
        };
        return [$mongo->useDatabase($db), $db];
    }

    /**
     * A DataStore on the "mongodb" connection whose driver is mongo().
     *
     * @param list<string> $primaryKey
     * @return array{0: DataStore, 1: object}
     */
    private function store(array $primaryKey = []): array
    {
        [$mongo, $db] = $this->mongo();
        $ds = new class('mongodb', 'posts') extends DataStore {};
        if ($primaryKey !== []) {
            $ds->primaryKey = array_fill_keys($primaryKey, ['value' => '']);
        }

        $doc = $ds->getconnectionManager()->getConnection();
        $this->assertInstanceOf(DocDatabaseConnection::class, $doc);
        $prop = new \ReflectionProperty(DocDatabaseConnection::class, 'instance');
        $prop->setAccessible(true);
        $prop->setValue($doc, $mongo);

        return [$ds, $db];
    }

    /** A stand-in for MongoDB\Database: collections record [collection, method, args]. */
    private function recordingDatabase(): object
    {
        return new class {
            /** @var list<array{0: string, 1: string, 2: array}> */
            public array $calls = [];

            public function selectCollection(string $name): object
            {
                $db = $this;
                return new class($db, $name) {
                    public function __construct(private object $db, private string $name) {}
                    public function __call($method, $args)
                    {
                        $this->db->calls[] = [$this->name, $method, $args];
                        return match ($method) {
                            'insertOne' => new class {
                                public function getInsertedId() { return '66a1f0c2e4b0a1b2c3d4e5f6'; }
                            },
                            'find'           => [],
                            'countDocuments' => 0,
                            default          => true,
                        };
                    }
                };
            }
        };
    }

    private function resolverProp(): \ReflectionProperty
    {
        $prop = new \ReflectionProperty(DataStore::class, 'configResolver');
        $prop->setAccessible(true);
        return $prop;
    }
}
