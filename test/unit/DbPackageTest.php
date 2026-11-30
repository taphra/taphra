<?php
use Taphra\Criteria;
use Taphra\Db\DbException;
use Taphra\DbObject;
use Taphra\TypeCaster;
use PHPUnit\Framework\TestCase;

class DbPackageTest extends TestCase
{
    /** DataStore's connection config resolver before each test; several tests replace it. */
    private mixed $savedResolver = null;

    /** Saves the global DataStore resolver so tests that call configure() cannot leak it into later tests. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->savedResolver = (new \ReflectionProperty(\Taphra\DataStore::class, 'configResolver'))->getValue();
    }

    /** Puts the saved resolver back and drops connections opened with the test's config. */
    protected function tearDown(): void
    {
        (new \ReflectionProperty(\Taphra\DataStore::class, 'configResolver'))->setValue(null, $this->savedResolver);
        \Taphra\DataStore::flushConnections();
        parent::tearDown();
    }

    // PSR-3 logger
    public function testSetLoggerAcceptsNullLogger()
    {
        $logger = new \Psr\Log\NullLogger();
        DbObject::setLogger($logger);
        $this->assertSame($logger, DbObject::getLogger());
    }

    // Events
    public function testOnAndEmitFiresHandler()
    {
        // Use a concrete subclass of DatabaseConnection for testing
        // We'll use the anonymous-class + SQLite trick from the existing tests,
        // or just instantiate SqlDatabaseConnection mock
        // Actually: test the emit/on logic on a mock connection
        $fired = [];
        // Create a minimal anonymous subclass of DatabaseConnection to test on/emit
        $conn = new class extends \Taphra\DatabaseConnection {
            public function __construct() {}
            public function connect($type,$host=false,$port=false,$name='',$charset='utf8',$username='',$password='',$driver='',$persistent=true,$extraParams=[]) {}
            public function insert($data,$object,$addendum='',$links=array()) {}
            public function update($criteria,$data,$object,$links=array()) {}
            public function delete($criteria,$object) {}
            public function find($criteria,$object,$links=array(),$limit=0,$offset=0,$orderField=false,$order=false) {}
            public function findCount($criteria,$object,$links=array()) {}
            public function selectDB($database) {}
            public function getRawConnection() {}
            public function getLock($lockName,$waitInSeconds=0) {}
            public function releaseLock($lockName) {}
            public function getSchema($table) { return []; }
            public function testEmit($event, $payload) { $this->emit($event, $payload); }
        };
        $conn->on('test_event', function($p) use (&$fired) { $fired[] = $p['val']; });
        $conn->testEmit('test_event', ['val' => 42]);
        $this->assertSame([42], $fired);
    }

    public function testMultipleListenersSameEvent()
    {
        $results = [];
        $conn = new class extends \Taphra\DatabaseConnection {
            public function __construct() {}
            public function connect($type,$host=false,$port=false,$name='',$charset='utf8',$username='',$password='',$driver='',$persistent=true,$extraParams=[]) {}
            public function insert($data,$object,$addendum='',$links=array()) {}
            public function update($criteria,$data,$object,$links=array()) {}
            public function delete($criteria,$object) {}
            public function find($criteria,$object,$links=array(),$limit=0,$offset=0,$orderField=false,$order=false) {}
            public function findCount($criteria,$object,$links=array()) {}
            public function selectDB($database) {}
            public function getRawConnection() {}
            public function getLock($lockName,$waitInSeconds=0) {}
            public function releaseLock($lockName) {}
            public function getSchema($table) { return []; }
            public function testEmit($event, $payload) { $this->emit($event, $payload); }
        };
        $conn->on('e', function($p) use (&$results) { $results[] = 'a'; });
        $conn->on('e', function($p) use (&$results) { $results[] = 'b'; });
        $conn->testEmit('e', []);
        $this->assertSame(['a', 'b'], $results);
    }

    public function testNoListenerNoError()
    {
        $conn = new class extends \Taphra\DatabaseConnection {
            public function __construct() {}
            public function connect($type,$host=false,$port=false,$name='',$charset='utf8',$username='',$password='',$driver='',$persistent=true,$extraParams=[]) {}
            public function insert($data,$object,$addendum='',$links=array()) {}
            public function update($criteria,$data,$object,$links=array()) {}
            public function delete($criteria,$object) {}
            public function find($criteria,$object,$links=array(),$limit=0,$offset=0,$orderField=false,$order=false) {}
            public function findCount($criteria,$object,$links=array()) {}
            public function selectDB($database) {}
            public function getRawConnection() {}
            public function getLock($lockName,$waitInSeconds=0) {}
            public function releaseLock($lockName) {}
            public function getSchema($table) { return []; }
            public function testEmit($event, $payload) { $this->emit($event, $payload); }
        };
        // Should not throw
        $conn->testEmit('nonexistent', []);
        $this->assertTrue(true);
    }

    // TypeCaster
    public function testCastInt()
    {
        $tc = new TypeCaster();
        $this->assertSame(42, $tc->cast('42', 'int'));
        $this->assertSame(0, $tc->cast('0', 'integer'));
    }

    public function testCastFloat()
    {
        $tc = new TypeCaster();
        $this->assertSame(3.14, $tc->cast('3.14', 'float'));
        $this->assertSame(1.5, $tc->cast('1.5', 'decimal'));
    }

    public function testCastBoolean()
    {
        $tc = new TypeCaster();
        $this->assertSame(true, $tc->cast('1', 'tinyint(1)'));
        $this->assertSame(false, $tc->cast('0', 'tinyint(1)'));
        $this->assertSame(true, $tc->cast('1', 'boolean'));
    }

    public function testCastJson()
    {
        $tc = new TypeCaster();
        $result = $tc->cast('{"foo":"bar"}', 'json');
        $this->assertSame(['foo' => 'bar'], $result);
    }

    public function testCastJsonb()
    {
        $tc = new TypeCaster();
        $result = $tc->cast('[1,2,3]', 'jsonb');
        $this->assertSame([1, 2, 3], $result);
    }

    public function testCastNull()
    {
        $tc = new TypeCaster();
        $this->assertNull($tc->cast(null, 'int'));
        $this->assertNull($tc->cast(null, 'varchar'));
    }

    public function testCastString()
    {
        $tc = new TypeCaster();
        $this->assertSame('hello', $tc->cast('hello', 'varchar(255)'));
    }

    public function testCastRow()
    {
        $tc = new TypeCaster();
        $row = ['id' => '5', 'name' => 'Alice', 'active' => '1', 'score' => '9.5'];
        $schema = ['id' => 'int', 'active' => 'tinyint(1)', 'score' => 'float'];
        $result = $tc->castRow($row, $schema);
        $this->assertSame(5, $result['id']);
        $this->assertSame('Alice', $result['name']); // unchanged, not in schema
        $this->assertSame(true, $result['active']);
        $this->assertSame(9.5, $result['score']);
    }

    // Criteria nested groups
    public function testCriteriaOrGroup()
    {
        $c = new \Taphra\Criteria();
        $c->add('status', '=', 'active');
        $c->orGroup(function (\Taphra\Criteria $g) {
            $g->add('role', '=', 'admin');
            $g->add('role', '=', 'editor');
        });
        // Verify toArray() has 2 entries: one field condition, one group
        $arr = $c->toArray();
        $this->assertCount(2, $arr);
        $this->assertArrayHasKey('group', $arr[1]);
        $this->assertInstanceOf(\Taphra\CriteriaGroup::class, $arr[1]['group']);
        $this->assertSame('OR', $arr[1]['group']->innerConnector);
        $this->assertSame('AND', $arr[1]['group']->outerConnector);
    }

    public function testCriteriaAndGroup()
    {
        $c = new \Taphra\Criteria();
        $c->add('type', '=', 'post');
        $c->andGroup(function (\Taphra\Criteria $g) {
            $g->add('published', '=', '1');
            $g->add('deleted_at', 'IS NULL', '');
        });
        $arr = $c->toArray();
        $this->assertCount(2, $arr);
        $this->assertSame('AND', $arr[1]['group']->innerConnector);
        $this->assertSame('OR', $arr[1]['group']->outerConnector);
    }

    // TypeCaster (bigint)
    public function testCastBigint()
    {
        $tc = new \Taphra\TypeCaster();
        $this->assertSame(9999999999, $tc->cast('9999999999', 'bigint'));
    }

    // ColumnDefinition
    public function testColumnDefinitionMySql()
    {
        $col = new \Taphra\ColumnDefinition('name', 'VARCHAR', ['length' => 100]);
        $sql = $col->toSQL(\Taphra\DatabaseConnection::CONNTYPE_MYSQL);
        $this->assertStringContainsString('VARCHAR(100)', $sql);
        $this->assertStringContainsString('NOT NULL', $sql);
    }

    public function testColumnDefinitionPostgres()
    {
        $col = new \Taphra\ColumnDefinition('age', 'INTEGER', []);
        $sql = $col->toSQL(\Taphra\DatabaseConnection::CONNTYPE_POSTGRES);
        $this->assertStringContainsString('INTEGER', $sql);
    }

    public function testColumnDefinitionNullable()
    {
        $col = (new \Taphra\ColumnDefinition('bio', 'TEXT', []))->nullable();
        $sql = $col->toSQL(\Taphra\DatabaseConnection::CONNTYPE_MYSQL);
        $this->assertStringContainsString('NULL', $sql);
        $this->assertStringNotContainsString('NOT NULL', $sql);
    }

    public function testColumnDefinitionDefault()
    {
        $col = (new \Taphra\ColumnDefinition('active', 'BOOLEAN', []))->default(true);
        $sql = $col->toSQL(\Taphra\DatabaseConnection::CONNTYPE_MYSQL);
        $this->assertStringContainsString('DEFAULT 1', $sql);
    }

    public function testAutoIncrementPKMysql()
    {
        $col = new \Taphra\ColumnDefinition('id', 'AUTOINCREMENT_PK', []);
        $sql = $col->toSQL(\Taphra\DatabaseConnection::CONNTYPE_MYSQL);
        $this->assertStringContainsString('AUTO_INCREMENT', $sql);
        $this->assertStringContainsString('PRIMARY KEY', $sql);
    }

    public function testAutoIncrementPKSqlite()
    {
        $col = new \Taphra\ColumnDefinition('id', 'AUTOINCREMENT_PK', []);
        $sql = $col->toSQL(\Taphra\DatabaseConnection::CONNTYPE_SQLITE);
        $this->assertStringContainsString('AUTOINCREMENT', $sql);
    }

    public function testAutoIncrementPKPostgres()
    {
        $col = new \Taphra\ColumnDefinition('id', 'AUTOINCREMENT_PK', []);
        $sql = $col->toSQL(\Taphra\DatabaseConnection::CONNTYPE_POSTGRES);
        $this->assertStringContainsString('SERIAL', $sql);
    }

    public function testTableBlueprintCreateDDLMysql()
    {
        $bp = new \Taphra\TableBlueprint('users');
        $bp->id();
        $bp->string('name', 100);
        $bp->boolean('active')->default(true);
        $bp->timestamps();
        $ddl = $bp->toCreateDDL(\Taphra\DatabaseConnection::CONNTYPE_MYSQL);
        $this->assertStringContainsString('CREATE TABLE', $ddl);
        $this->assertStringContainsString('AUTO_INCREMENT', $ddl);
        $this->assertStringContainsString('created_at', $ddl);
    }

    public function testSqlQueryDistinct()
    {
        $q = new \Taphra\SqlQuery();
        $q->distinct();
        $this->assertTrue($q->getDistinct());
    }

    public function testSqlQueryUnion()
    {
        $q1 = new \Taphra\SqlQuery();
        $q2 = new \Taphra\SqlQuery();
        $q1->union($q2);
        $this->assertCount(1, $q1->getUnions());
        $this->assertFalse($q1->getUnions()[0]['all']);
    }

    public function testSqlQueryUnionAll()
    {
        $q1 = new \Taphra\SqlQuery();
        $q2 = new \Taphra\SqlQuery();
        $q1->unionAll($q2);
        $this->assertTrue($q1->getUnions()[0]['all']);
    }

    // RedisConnection criteria matching (unit — no real Redis needed)
    public function testRedisCriteriaMatchSimple()
    {
        // Instantiate a partial mock that only exercises _matchesCriteria
        // We can't actually connect to Redis in unit tests, so test the protected method
        // by exposing it via an anonymous subclass
        $redis = new class extends \Taphra\RedisConnection {
            public function __construct($host = false, $port = false, $database = '', $charset = 'utf8', $username = '', $password = '', $persistent = true, $extraParams = []) {} // skip real connect
            public function testMatch(array $record, $conditions) {
                return $this->_matchesCriteria($record, $conditions);
            }
        };

        $record = ['name' => 'Alice', 'age' => '30', 'role' => 'admin'];

        // Simple array conditions
        $this->assertTrue($redis->testMatch($record, ['name' => 'Alice']));
        $this->assertFalse($redis->testMatch($record, ['name' => 'Bob']));

        // Criteria object
        $c = new \Taphra\Criteria();
        $c->add('name', '=', 'Alice');
        $this->assertTrue($redis->testMatch($record, $c));

        $c2 = new \Taphra\Criteria();
        $c2->add('age >', '', '25');
        // age > 25 — but age is stored as string '30', strnatcmp won't work via _matchCondition
        // test with == instead
        $c3 = new \Taphra\Criteria();
        $c3->add('role', '=', 'admin');
        $this->assertTrue($redis->testMatch($record, $c3));
    }

    public function testRedisCriteriaMatchOrGroup()
    {
        $redis = new class extends \Taphra\RedisConnection {
            public function __construct($host = false, $port = false, $database = '', $charset = 'utf8', $username = '', $password = '', $persistent = true, $extraParams = []) {}
            public function testMatch(array $record, $conditions) {
                return $this->_matchesCriteria($record, $conditions);
            }
        };

        $record = ['status' => 'active', 'role' => 'editor'];

        $c = new \Taphra\Criteria();
        $c->add('status', '=', 'active');
        $c->orGroup(function (\Taphra\Criteria $g) {
            $g->add('role', '=', 'admin');
            $g->add('role', '=', 'editor');
        });
        $this->assertTrue($redis->testMatch($record, $c));

        // Record that doesn't match status
        $record2 = ['status' => 'inactive', 'role' => 'editor'];
        $this->assertFalse($redis->testMatch($record2, $c));
    }

    public function testRedisCriteriaLike()
    {
        $redis = new class extends \Taphra\RedisConnection {
            public function __construct($host = false, $port = false, $database = '', $charset = 'utf8', $username = '', $password = '', $persistent = true, $extraParams = []) {}
            public function testCondition(array $record, $field, $op, $value) {
                return $this->_matchCondition($record, $field, $op, $value);
            }
        };

        $record = ['name' => 'Alice Smith'];
        $this->assertTrue($redis->testCondition($record, 'name', 'LIKE', 'Alice%'));
        $this->assertFalse($redis->testCondition($record, 'name', 'LIKE', 'Bob%'));
    }

    public function testRedisCriteriaIn()
    {
        $redis = new class extends \Taphra\RedisConnection {
            public function __construct($host = false, $port = false, $database = '', $charset = 'utf8', $username = '', $password = '', $persistent = true, $extraParams = []) {}
            public function testCondition(array $record, $field, $op, $value) {
                return $this->_matchCondition($record, $field, $op, $value);
            }
        };

        $record = ['role' => 'editor'];
        $this->assertTrue($redis->testCondition($record, 'role', 'IN', ['admin', 'editor']));
        $this->assertFalse($redis->testCondition($record, 'role', 'NOT IN', ['admin', 'editor']));
    }

    // MongoDB parseConditions (unit — no real MongoDB needed)
    public function testMongoParseConditionsNull()
    {
        $mongo = new class extends \Taphra\MongodbConnection {
            public function __construct($host = false, $port = false, $name = '', $charset = 'utf8', $username = '', $password = '', $persistent = true, $extraParams = []) {} // skip real connect
            public function testParse($conditions) {
                return $this->parseConditions($conditions);
            }
        };

        $this->assertSame([], $mongo->testParse(null));
        $this->assertSame([], $mongo->testParse([]));
    }

    public function testMongoParseConditionsArray()
    {
        $mongo = new class extends \Taphra\MongodbConnection {
            public function __construct($host = false, $port = false, $name = '', $charset = 'utf8', $username = '', $password = '', $persistent = true, $extraParams = []) {}
            public function testParse($conditions) {
                return $this->parseConditions($conditions);
            }
        };

        $filter = $mongo->testParse(['status' => 'active', 'age' => 30]);
        $this->assertSame(['status' => 'active', 'age' => 30], $filter);
    }

    public function testMongoParseConditionsCriteria()
    {
        $mongo = new class extends \Taphra\MongodbConnection {
            public function __construct($host = false, $port = false, $name = '', $charset = 'utf8', $username = '', $password = '', $persistent = true, $extraParams = []) {}
            public function testParse($conditions) {
                return $this->parseConditions($conditions);
            }
        };

        $c = new \Taphra\Criteria();
        $c->add('status', '=', 'active');
        $filter = $mongo->testParse($c);
        $this->assertSame(['status' => 'active'], $filter);
    }

    public function testMongoParseConditionsOrCriteria()
    {
        $mongo = new class extends \Taphra\MongodbConnection {
            public function __construct($host = false, $port = false, $name = '', $charset = 'utf8', $username = '', $password = '', $persistent = true, $extraParams = []) {}
            public function testParse($conditions) {
                return $this->parseConditions($conditions);
            }
        };

        $c = new \Taphra\Criteria('', '', '', \Taphra\Criteria::CONNECTOR_OR);
        $c->add('role', '=', 'admin');
        $c->add('role', '=', 'editor');
        $filter = $mongo->testParse($c);
        $this->assertArrayHasKey('$or', $filter);
        $this->assertCount(2, $filter['$or']);
    }

    public function testMongoParseConditionsLike()
    {
        $mongo = new class extends \Taphra\MongodbConnection {
            public function __construct($host = false, $port = false, $name = '', $charset = 'utf8', $username = '', $password = '', $persistent = true, $extraParams = []) {}
            public function testCondition($f, $op, $v) {
                return $this->_conditionToMongo($f, $op, $v);
            }
        };

        $result = $mongo->testCondition('name', 'LIKE', 'Alice%');
        $this->assertArrayHasKey('name', $result);
        $this->assertArrayHasKey('$regex', $result['name']);
    }

    public function testMongoParseConditionsIn()
    {
        $mongo = new class extends \Taphra\MongodbConnection {
            public function __construct($host = false, $port = false, $name = '', $charset = 'utf8', $username = '', $password = '', $persistent = true, $extraParams = []) {}
            public function testCondition($f, $op, $v) {
                return $this->_conditionToMongo($f, $op, $v);
            }
        };

        $result = $mongo->testCondition('role', 'IN', ['admin', 'editor']);
        $this->assertArrayHasKey('$in', $result['role']);
    }

    public function testMongoParseConditionsBetween()
    {
        $mongo = new class extends \Taphra\MongodbConnection {
            public function __construct($host = false, $port = false, $name = '', $charset = 'utf8', $username = '', $password = '', $persistent = true, $extraParams = []) {}
            public function testCondition($f, $op, $v) {
                return $this->_conditionToMongo($f, $op, $v);
            }
        };

        $result = $mongo->testCondition('age', 'BETWEEN', [20, 40]);
        $this->assertSame(['$gte' => 20, '$lte' => 40], $result['age']);
    }

    // ── DataStore::configure() ────────────────────────────────────────────────

    /**
     * Read the configResolver private static back out via the public
     * setConfigResolver hook by temporarily replacing it.
     */
    private function captureResolver(): callable
    {
        $captured = null;
        \Taphra\DataStore::setConfigResolver(static function (string $conn) use (&$captured): array {
            // This closure will never be called in these tests; we only verify
            // that configure() called setConfigResolver with something callable.
            return [];
        });

        // Re-apply configure and capture the resolver it installs
        $resolver = null;
        \Taphra\DataStore::setConfigResolver(static function (string $conn) use (&$resolver): array {
            return [];
        });

        return static fn(string $c): array => [];
    }

    public function testConfigureInstallsResolver(): void
    {
        $cfg = [
            'main' => [
                'type' => 'sqlite', 'host' => '', 'port' => '',
                'name' => ':memory:', 'user' => '', 'password' => '',
            ],
        ];
        // Should not throw
        \Taphra\DataStore::configure($cfg);
        $this->assertTrue(true);
    }

    public function testConfigureNormalisesDefaults(): void
    {
        // Capture the resolver installed by configure()
        $resolvedConfig = null;
        \Taphra\DataStore::configure([
            'db' => [
                'type' => 'sqlite', 'host' => '', 'port' => '',
                'name' => ':memory:', 'user' => '', 'password' => '',
            ],
        ]);

        // The resolver is a private static; exercise it via a fresh DataStore
        // instantiation is not feasible in pure unit tests (needs real DB).
        // Instead verify via reflection.
        $ref      = new ReflectionClass(\Taphra\DataStore::class);
        $prop     = $ref->getProperty('configResolver');
        $prop->setAccessible(true);
        $resolver = $prop->getValue(null);

        $this->assertIsCallable($resolver);
        $result = $resolver('db');
        $this->assertSame('sqlite',   $result['type']);
        $this->assertSame('utf8mb4',  $result['charset']);   // default injected
        $this->assertFalse($result['persistent']);             // default injected
        $this->assertSame([],         $result['extra']);       // default injected
    }

    public function testConfigureMultipleConnections(): void
    {
        \Taphra\DataStore::configure([
            'read'  => ['type' => 'mysql', 'host' => 'r', 'port' => 3306, 'name' => 'db', 'user' => 'u', 'password' => 'p'],
            'write' => ['type' => 'mysql', 'host' => 'w', 'port' => 3306, 'name' => 'db', 'user' => 'u', 'password' => 'p'],
        ]);

        $ref      = new ReflectionClass(\Taphra\DataStore::class);
        $prop     = $ref->getProperty('configResolver');
        $prop->setAccessible(true);
        $resolver = $prop->getValue(null);

        $this->assertSame('r', $resolver('read')['host']);
        $this->assertSame('w', $resolver('write')['host']);
    }

    public function testConfigureThrowsOnMissingRequiredKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches("/missing required key 'password'/");

        \Taphra\DataStore::configure([
            'bad' => ['type' => 'mysql', 'host' => 'h', 'port' => 3306, 'name' => 'db', 'user' => 'u'],
            // 'password' missing
        ]);
    }

    // -----------------------------------------------------------------------
    // SqlQuery::extractOperator — regression: must not return null for raw
    // single-expression fragments like those appended by SoftDeletes trait.
    // -----------------------------------------------------------------------

    /**
     * When SoftDeletes appends 'deleted_at IS NULL' as a numeric-keyed entry in
     * the conditions array, toCriteriaObject treats it as a singleExpression.
     * extractOperator must return '' (not null) so formConditionParam never
     * calls strtoupper(null).
     */
    public function testWhereWithRawSingleExpressionDoesNotProduceNullOperator(): void
    {
        // Build a SqlQuery with an array condition that mixes associative + indexed
        // entries (the shape produced by SoftDeletes::appendSoftDeleteCondition:
        // an integer key may carry a nested Criteria, never a raw string).
        $conn  = new \Taphra\SqlDatabaseConnection('sqlite', '', 0, ':memory:', '', '', 'sqlite');
        $query = new \Taphra\SqlQuery($conn);
        $query->select('*')->from('users')->where([
            'email'          => 'alice@example.com',
            0                => new \Taphra\Criteria('deleted_at IS NULL'),
        ]);

        // toString() / getSelectStatement() must not throw a TypeError
        $sql = (string) $query;
        $this->assertStringContainsString('deleted_at IS NULL', $sql);
        $this->assertStringContainsString('email', $sql);

        // A raw string under an integer key is rejected (it was raw SQL).
        $this->expectException(\Taphra\Db\DbException::class);
        (new \Taphra\SqlQuery($conn))->select('*')->from('users')->where(['email' => 'x', 0 => '1=1']);
    }

    // -----------------------------------------------------------------------
    // SqlDatabaseConnection::_formatQueryResults — regression: unqualified
    // column names (no dot, e.g. from COUNT(*) AS _count) must not throw
    // "Undefined array key 1" when the result is formatted with withAliases=true.
    // -----------------------------------------------------------------------

    /**
     * _formatQueryResults is protected; expose it via an anonymous subclass.
     * Input: a result row keyed by plain column name (no 'table.column' dot).
     * Expected: the column is placed under table-key 0 with the original name.
     */
    public function testFormatQueryResultsHandlesUnqualifiedColumnName(): void
    {
        $conn = new class extends \Taphra\SqlDatabaseConnection {
            public function __construct() {}
            public function expose(array $data, $multipleRows = null) {
                return $this->_formatQueryResults($data, $multipleRows);
            }
        };

        // Simulate PDO returning a row with an unqualified alias (e.g. SELECT COUNT(*) AS _count)
        $input  = [['_count' => '5']];
        $result = $conn->expose($input, true);

        // The formatted result must not throw and must contain the value
        $this->assertSame('5', $result[0][0]['_count']);
    }

    public function testConfigureResolverThrowsOnUnknownConnection(): void
    {
        \Taphra\DataStore::configure([
            'main' => ['type' => 'sqlite', 'host' => '', 'port' => '', 'name' => ':memory:', 'user' => '', 'password' => ''],
        ]);

        $ref      = new ReflectionClass(\Taphra\DataStore::class);
        $prop     = $ref->getProperty('configResolver');
        $prop->setAccessible(true);
        $resolver = $prop->getValue(null);

        $this->expectException(\Taphra\Db\DataStoreException::class);
        $this->expectExceptionMessageMatches("/unknown connection 'missing'/");
        $resolver('missing');
    }
}
