<?php

use PHPUnit\Framework\TestCase;
use Taphra\Config;
use Taphra\DataStoreQueryBuilder;
use Taphra\DataStoreRow;
use Taphra\SqlQuery;

/**
 * Regression tests for DataStore behaviour bugs (SQLite): primary-key
 * declarations, SoftDeletes in counts and pagination, Timestamps on row
 * saves, polymorphic and hasManyVia results, scopes, set operations on
 * SQLite, filters on aggregates, and the AI DataStore traits.
 *
 * @group integration
 * @requires extension pdo_sqlite
 */
class DataStoreBehaviourFixesTest extends TestCase
{
    public const CONN = 'dsfix_sqlite';

    private static string $dbFile;
    private static \PDO $pdo;

    public static function setUpBeforeClass(): void
    {
        self::$dbFile = tempnam(sys_get_temp_dir(), 'taphra_dsfix_');
        foreach ([
            'type' => 'sqlite', 'name' => self::$dbFile, 'host' => '', 'port' => '',
            'user' => '', 'password' => '', 'extra' => [], 'persistent' => false, 'charset' => 'utf8',
        ] as $k => $v) {
            Config::set('databases.' . self::CONN . '.' . $k, $v);
        }
        self::$pdo = new \PDO('sqlite:' . self::$dbFile);
        self::$pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        self::$pdo->exec('CREATE TABLE dsfix_posts (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT \'draft\', user_id INTEGER NOT NULL DEFAULT 0, views INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NULL, updated_at TEXT NULL, deleted_at TEXT NULL, embedding_json TEXT NULL, ai_summary TEXT NULL)');
        self::$pdo->exec('CREATE TABLE dsfix_users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, country_id INTEGER)');
        self::$pdo->exec('CREATE TABLE dsfix_countries (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
        self::$pdo->exec('CREATE TABLE dsfix_reactions (id INTEGER PRIMARY KEY AUTOINCREMENT, emoji TEXT,
            target_type TEXT, target_id INTEGER)');
        self::$pdo->exec('CREATE TABLE dsfix_tags (post_id INTEGER, tag TEXT, PRIMARY KEY (post_id, tag))');
        // A view has no primary key in the schema: the declared key is the only one.
        self::$pdo->exec('CREATE VIEW dsfix_post_view AS SELECT id, title FROM dsfix_posts');
        \Taphra\DataStore::registerPolymorphicTypes(['dsfix_post' => DsFixPostDataStore::class]);
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$dbFile) && file_exists(self::$dbFile)) {
            @unlink(self::$dbFile);
        }
    }

    protected function setUp(): void
    {
        foreach (['dsfix_posts', 'dsfix_users', 'dsfix_countries', 'dsfix_reactions', 'dsfix_tags'] as $t) {
            self::$pdo->exec("DELETE FROM $t");
        }
        self::$pdo->exec("DELETE FROM sqlite_sequence");
        self::$pdo->exec("INSERT INTO dsfix_posts (title, status, user_id, views, deleted_at) VALUES
            ('one', 'live', 1, 10, NULL), ('two', 'live', 2, 20, NULL), ('three', 'draft', 1, 30, NULL),
            ('gone', 'live', 2, 40, '2026-01-01 00:00:00')");
        self::$pdo->exec("INSERT INTO dsfix_countries (name) VALUES ('fr'), ('de')");
        self::$pdo->exec("INSERT INTO dsfix_users (name, country_id) VALUES ('u1', 1), ('u2', 2)");
        self::$pdo->exec("INSERT INTO dsfix_reactions (emoji, target_type, target_id) VALUES ('+1', 'dsfix_post', 1), ('<3', 'dsfix_post', 1), ('x', 'dsfix_post', 2)");
        self::$pdo->exec("INSERT INTO dsfix_tags VALUES (1, 'php'), (1, 'sql'), (2, 'php')");
        \Taphra\DataStore::flushConnections();
        DsFixPostDataStore::flushFilters();
        $_GET = [];
    }

    protected function tearDown(): void
    {
        DsFixPostDataStore::flushFilters();
        \Taphra\Ai\AI::reset();
        $_GET = [];
    }

    // ── 1. Every documented $primaryKey declaration ──────────────────────────

    public function testDeclaredPrimaryKeyFormsAllFindTheRightRow(): void
    {
        foreach ([DsFixPkListDataStore::class, DsFixPkStringDataStore::class, DsFixPkMapDataStore::class, DsFixPostDataStore::class] as $class) {
            $this->assertSame('two', $class::findById(2)['title'], $class);
            $this->assertSame('three', $class::findById('3')['title'], $class);
            $this->assertNull($class::findById(99), $class);
            $this->assertSame(['id'], array_keys((new $class())->getPrimaryKey()), $class);
        }
    }

    public function testDeclaredKeyOnAViewWithoutSchemaKey(): void
    {
        $this->assertSame('one', DsFixPostViewDataStore::findById(1)['title']);
        $this->assertNull(DsFixPostViewDataStore::findById(42));
    }

    public function testDeclaredCompositeKey(): void
    {
        $ds = new DsFixTagDataStore();
        $this->assertSame(['post_id', 'tag'], array_keys($ds->getPrimaryKey()));
        $this->assertSame('sql', DsFixTagDataStore::findById(['post_id' => 1, 'tag' => 'sql'])['tag']);
        $this->assertNull(DsFixTagDataStore::findById(['post_id' => 2, 'tag' => 'sql']));
        DsFixTagDataStore::findById(['post_id' => 1, 'tag' => 'php'])->delete();
        $this->assertSame(2, (int) self::$pdo->query('SELECT COUNT(*) FROM dsfix_tags')->fetchColumn());
    }

    // ── 2. SoftDeletes in counts and pagination ──────────────────────────────

    public function testSoftDeletedRowsAreNotCounted(): void
    {
        $this->assertSame(3, (new DsFixPostDataStore())->query()->count());
        $this->assertSame(2, DsFixPostDataStore::where('status', 'live')->count());
        $this->assertSame(3, (new DsFixPostDataStore())->findCount());
        $this->assertFalse((new DsFixPostDataStore())->exists(['title' => 'gone']));
        $this->assertSame(60, (int) (new DsFixPostDataStore())->query()->sum('views'));
    }

    public function testPaginateTotalsMatchTheRows(): void
    {
        $page = DsFixPostDataStore::where('status', 'live')->paginate(10);
        $this->assertSame(2, $page->total);
        $this->assertCount(2, $page->items);

        $page = DsFixPostDataStore::paginate(10);
        $this->assertSame(3, $page->total);
        $this->assertCount(3, $page->items);

        $page = \Taphra\Http\ListQuery::fromRequest()->paginate(new DsFixPostDataStore(), 10);
        $this->assertSame(3, $page->total);

        // withTrashed() covers the whole paginated query, count and rows alike.
        $ds   = (new DsFixPostDataStore())->withTrashed();
        $page = $ds->query()->paginate(10);
        $this->assertSame(4, $page->total);
        $this->assertCount(4, $page->items);
    }

    // ── 3. Timestamps on DataStoreRow::save() ────────────────────────────────

    public function testRowSaveSetsUpdatedAt(): void
    {
        $row = DsFixPostDataStore::findById(1);
        $this->assertNull($row->updated_at);
        $row->title = 'one!';
        $this->assertNotFalse($row->save());
        $stored = self::$pdo->query('SELECT title, updated_at FROM dsfix_posts WHERE id = 1')->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('one!', $stored['title']);
        $this->assertNotNull($stored['updated_at']);
        $this->assertSame($stored['updated_at'], $row->updated_at);
        $this->assertFalse($row->isDirty());
    }

    // ── 4. Polymorphic and hasManyVia results ────────────────────────────────

    public function testPolymorphicRelationsReturnRows(): void
    {
        $post = new DsFixPostDataStore();
        $post->read(1);
        $children = $post->reactions();
        $this->assertCount(2, $children);
        $this->assertInstanceOf(DataStoreRow::class, $children->first());
        $this->assertInstanceOf(DataStoreRow::class, $post->firstReaction());
        $this->assertSame('+1', $post->firstReaction()['emoji']);

        $post->read(3);
        $this->assertNull($post->firstReaction());
    }

    public function testHasManyViaReturnsRows(): void
    {
        $country = new DsFixCountryDataStore();
        $country->read(1);
        $posts = $country->posts();
        $this->assertSame(['one', 'three'], array_column(array_map(fn($r) => $r->toArray(), $posts->toArray()), 'title'));
        $this->assertInstanceOf(DataStoreRow::class, $posts->first());
    }

    // ── 5. Scopes ────────────────────────────────────────────────────────────

    public function testScopesWithAndWithoutABuilderParameter(): void
    {
        $this->assertSame(2, DsFixPostDataStore::live()->count());
        $this->assertSame(['one', 'three'], array_column(DsFixPostDataStore::byUser(1)->orderBy('id')->get()->toArray(), 'title'));
        $this->assertSame(['one'], array_column(DsFixPostDataStore::liveByUser(1)->get()->toArray(), 'title'));
    }

    // ── 6. Set operations on SQLite ──────────────────────────────────────────

    public function testUnionIntersectExceptRunOnSqlite(): void
    {
        $conn = (new DsFixPostDataStore())->connectionManager->getConnection();
        $q = fn() => (new SqlQuery($conn))->select('title')->from('dsfix_posts');
        $live  = fn() => $q()->where(new \Taphra\Criteria('status', '=', 'live'));
        $user1 = fn() => $q()->where(new \Taphra\Criteria('user_id', '=', 1));

        $titles = fn($rows) => array_column($rows, 'title');
        $union = $titles($live()->union($user1())->fetch(true, false));
        sort($union);
        $this->assertSame(['gone', 'one', 'three', 'two'], $union);
        $this->assertSame(['one'], $titles($live()->intersect($user1())->fetch(true, false)));
        $except = $titles($live()->except($user1())->fetch(true, false));
        sort($except);
        $this->assertSame(['gone', 'two'], $except);
        // A right-hand query with its own ORDER BY / LIMIT
        $limited = $q()->where(new \Taphra\Criteria('status', '=', 'draft'))->orderBy('id', 'DESC')->limit(1);
        $this->assertCount(4, $live()->unionAll($limited)->fetch(true, false));
    }

    public function testRecursiveCteAndAliasedFromSubqueryOnSqlite(): void
    {
        $conn = (new DsFixPostDataStore())->connectionManager->getConnection();
        $conn->execute('CREATE TABLE IF NOT EXISTS dsfix_tree (id INTEGER PRIMARY KEY, parent_id INTEGER NULL)');
        $conn->execute('DELETE FROM dsfix_tree');
        $conn->execute('INSERT INTO dsfix_tree (id, parent_id) VALUES (1, NULL), (2, 1), (3, 2), (4, NULL)');
        $anchor    = (new SqlQuery($conn))->select(['id', 'parent_id'])->from('dsfix_tree')->where(['id' => 1]);
        $recursive = (new SqlQuery($conn))->select(['t.id', 't.parent_id'])->from('dsfix_tree', 't')->join('tree', 'tree.id = t.parent_id');
        $rows = (new SqlQuery($conn))->withRecursive('tree', $anchor->unionAll($recursive))->select('*')->from('tree')->fetch(true, false);
        $this->assertSame([1, 2, 3], array_map('intval', array_column($rows, 'id')));

        $sub  = (new SqlQuery($conn))->select(['id', 'title'])->from('dsfix_posts')->where(['status' => 'live']);
        $rows = (new SqlQuery($conn))->select('*')->from($sub, 'live')->fetch(true, false);
        $this->assertCount(3, $rows);
    }

    // ── 7. Filters apply to every aggregate ──────────────────────────────────

    public function testFiltersApplyToSumAndAvg(): void
    {
        DsFixPostDataStore::addFilter('live', fn($q) => $q->where('status', 'live'));
        $this->assertSame(30, (int) (new DsFixPostDataStore())->query()->sum('views'));
        $this->assertSame(15.0, (float) (new DsFixPostDataStore())->query()->avg('views'));
        $this->assertSame(60, (int) DsFixPostDataStore::unfiltered()->sum("views"));
    }

    public function testRelationsAcceptAClassName(): void
    {
        $countries = (new DsFixCountryDataStore())->find([], 0, 0, 'id', 'ASC');
        $countries->load('users');
        $this->assertSame(['u1'], array_column(array_map(fn($r) => $r->toArray(), $countries->first()->getRelation('users')->toArray()), 'name'));
    }

    public function testFirstOrCreateReturnsAnArrayForAnExistingRow(): void
    {
        $found = (new DsFixPkListDataStore())->firstOrCreate(['title' => 'two']);
        $this->assertSame('two', $found['title']);
        $this->assertIsArray($found);
        $made = (new DsFixPkListDataStore())->firstOrCreate(['title' => 'five'], ['status' => 'live']);
        $this->assertSame('live', $made['status']);
    }

    // ── AI traits write past $fillable and do not swallow errors ─────────────

    private function fakeAi(?\Throwable $fail = null): void
    {
        $provider = new class($fail) implements \Taphra\Ai\ProviderInterface {
            public function __construct(private ?\Throwable $fail) {}
            public function complete(array $messages, array $options = []): array
            {
                if ($this->fail) { throw $this->fail; }
                return ['content' => ' A short summary. '];
            }
            public function stream(array $messages, array $options = []): \Generator { yield ''; }
            public function embed($input, array $options = [])
            {
                if ($this->fail) { throw $this->fail; }
                return [0.5, 0.25, (float) strlen((string) $input)];
            }
            public function getName(): string { return 'fake'; }
            public function withOutputSchema(array $schema): \Taphra\Ai\ProviderInterface { return $this; }
            public function withTools(array $tools): \Taphra\Ai\ProviderInterface { return $this; }
        };
        $prop = new \ReflectionProperty(\Taphra\Ai\AI::class, 'instances');
        $prop->setValue(null, ['fake' => $provider]);
    }

    public function testAiSearchableStoresTheEmbeddingDespiteFillable(): void
    {
        $this->fakeAi();
        $ds = new DsFixAiPostDataStore();
        $ds->resetRecord();
        $ds->fill(['title' => 'hello world', 'embedding_json' => 'nope']);
        $id = $ds->save();
        $stored = self::$pdo->query("SELECT embedding_json FROM dsfix_posts WHERE id = " . (int) $id)->fetchColumn();
        $this->assertEquals([0.5, 0.25, 11], json_decode($stored, true));

        $hits = $ds->semanticSearch('hello', 1);
        $this->assertSame('hello world', $hits[0]['title']);
    }

    public function testAiSearchableEmbeddingErrorsAreNotSwallowed(): void
    {
        $this->fakeAi(new \RuntimeException('provider down'));
        $ds = new DsFixAiPostDataStore();
        $ds->resetRecord();
        $ds->fill(['title' => 'x']);
        $this->expectExceptionMessage('provider down');
        $ds->save();
    }

    public function testAiSummarizableStoresTheSummaryDespiteFillable(): void
    {
        $this->fakeAi();
        $ds = new DsFixAiPostDataStore();
        $ds->read(2);
        $this->assertSame('A short summary.', $ds->getSummary());
        $this->assertSame('A short summary.', self::$pdo->query('SELECT ai_summary FROM dsfix_posts WHERE id = 2')->fetchColumn());
    }
}

// ── Fixtures ────────────────────────────────────────────────────────────────

class DsFixPostDataStore extends \Taphra\DataStore
{
    use \Taphra\Traits\Timestamps;
    use \Taphra\Traits\SoftDeletes;

    public $connection = DataStoreBehaviourFixesTest::CONN;
    public $objectName = 'dsfix_posts';
    public $primaryKey = ['id'];
    protected $fillable = ['title', 'status', 'user_id'];

    public function scopeLive(DataStoreQueryBuilder $q): DataStoreQueryBuilder { return $q->where('status', 'live'); }
    public function scopeByUser(int $userId): DataStoreQueryBuilder { return $this->query()->where('user_id', $userId); }
    public function scopeLiveByUser(DataStoreQueryBuilder $q, int $userId): DataStoreQueryBuilder
    {
        return $q->where('status', 'live')->where('user_id', $userId);
    }
    public function reactions() { return $this->polymorphicChildren(DsFixReactionDataStore::class, 'target'); }
    public function firstReaction() { return $this->polymorphicChild(DsFixReactionDataStore::class, 'target'); }
}

class DsFixPkListDataStore extends \Taphra\DataStore
{
    public $connection = DataStoreBehaviourFixesTest::CONN;
    public $objectName = 'dsfix_posts';
    public $primaryKey = ['id'];
}

class DsFixPkStringDataStore extends \Taphra\DataStore
{
    public $connection = DataStoreBehaviourFixesTest::CONN;
    public $objectName = 'dsfix_posts';
    public $primaryKey = 'id';
}

class DsFixPkMapDataStore extends \Taphra\DataStore
{
    public $connection = DataStoreBehaviourFixesTest::CONN;
    public $objectName = 'dsfix_posts';
    public $primaryKey = ['id' => 'int'];
}

class DsFixPostViewDataStore extends \Taphra\DataStore
{
    public $connection = DataStoreBehaviourFixesTest::CONN;
    public $objectName = 'dsfix_post_view';
    public $primaryKey = 'id';
}

class DsFixTagDataStore extends \Taphra\DataStore
{
    public $connection = DataStoreBehaviourFixesTest::CONN;
    public $objectName = 'dsfix_tags';
    public $primaryKey = ['post_id', 'tag'];
}

class DsFixReactionDataStore extends \Taphra\DataStore
{
    public $connection = DataStoreBehaviourFixesTest::CONN;
    public $objectName = 'dsfix_reactions';
}

class DsFixUserDataStore extends \Taphra\DataStore
{
    public $connection = DataStoreBehaviourFixesTest::CONN;
    public $objectName = 'dsfix_users';
}

class DsFixCountryDataStore extends \Taphra\DataStore
{
    public $connection = DataStoreBehaviourFixesTest::CONN;
    public $objectName = 'dsfix_countries';

    public function posts() { return $this->hasManyVia(DsFixPostDataStore::class, DsFixUserDataStore::class, 'country_id', 'user_id'); }
    public function users() { return $this->hasMany(DsFixUserDataStore::class, 'country_id'); }
}

class DsFixAiPostDataStore extends \Taphra\DataStore
{
    use \Taphra\Ai\Traits\AiSearchable;
    use \Taphra\Ai\Traits\AiSummarizable;

    public $connection = DataStoreBehaviourFixesTest::CONN;
    public $objectName = 'dsfix_posts';
    protected $fillable = ['title'];
    protected $embeddableColumns = ['title'];
    protected $embeddingProvider = 'fake';
    protected $summarizableColumns = ['title'];
    protected $summaryColumn = 'ai_summary';
    protected $summaryProvider = 'fake';
}
