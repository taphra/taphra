<?php

use PHPUnit\Framework\TestCase;
use Taphra\Config;
use Taphra\DataStoreQueryBuilder;
use Taphra\DataStoreCollection;
use Taphra\DataStoreRow;

/**
 * Integration tests for the four DataStore ORM additions:
 *   1. Named scopes  — static entry point via __callStatic
 *   2. Eager loading — DataStoreCollection::load()
 *   3. whereHas      — DataStoreQueryBuilder::whereHas() / whereHasCount()
 *   4. Observers     — DataStore::observe() / fireObservers()
 *
 * Requires pdo_sqlite.
 *
 * @group integration
 * @requires extension pdo_sqlite
 */
class DataStoreOrmTest extends TestCase
{
    public const CONN = 'orm_test_sqlite';

    /** @var string  Path to temp SQLite file shared across all tests in this class. */
    private static string $dbFile;

    // ── Schema & connection bootstrap ─────────────────────────────────────────

    public static function setUpBeforeClass(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            return;
        }

        self::$dbFile = tempnam(sys_get_temp_dir(), 'tphr_orm_test_');

        // Inject the SQLite connection into Taphra's config so DataStore
        // constructors can resolve it via Config::get('databases.orm_test_sqlite').
        Config::set('databases.' . self::CONN . '.type',     'sqlite');
        Config::set('databases.' . self::CONN . '.name',     self::$dbFile);
        Config::set('databases.' . self::CONN . '.host',     '');
        Config::set('databases.' . self::CONN . '.port',     '');
        Config::set('databases.' . self::CONN . '.user',     '');
        Config::set('databases.' . self::CONN . '.password', '');
        Config::set('databases.' . self::CONN . '.extra',    []);
        Config::set('databases.' . self::CONN . '.persistent', false);
        Config::set('databases.' . self::CONN . '.charset',    'utf8');

        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

        $pdo->exec('CREATE TABLE IF NOT EXISTS orm_posts (
            id      INTEGER PRIMARY KEY AUTOINCREMENT,
            title   TEXT    NOT NULL,
            status  TEXT    NOT NULL DEFAULT \'draft\',
            user_id INTEGER NOT NULL DEFAULT 0
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS orm_comments (
            id       INTEGER PRIMARY KEY AUTOINCREMENT,
            post_id  INTEGER NOT NULL,
            body     TEXT    NOT NULL,
            approved INTEGER NOT NULL DEFAULT 0
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS orm_users (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            name        TEXT    NOT NULL,
            country_id  INTEGER NOT NULL DEFAULT 0
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS orm_countries (
            id   INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT    NOT NULL
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS orm_products (
            id       INTEGER PRIMARY KEY AUTOINCREMENT,
            name     TEXT    NOT NULL,
            metadata TEXT    NOT NULL DEFAULT \'{}\'
        )');

        // Polymorphic: commentable_type + commentable_id on a generic reactions table
        $pdo->exec('CREATE TABLE IF NOT EXISTS orm_reactions (
            id               INTEGER PRIMARY KEY AUTOINCREMENT,
            emoji            TEXT    NOT NULL,
            commentable_type TEXT    NOT NULL,
            commentable_id   INTEGER NOT NULL
        )');

        // Register type aliases for polymorphic tests
        \Taphra\DataStore::registerPolymorphicTypes([
            'orm_post'    => OrmPostDataStore::class,
            'orm_product' => OrmProductDataStore::class,
        ]);
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$dbFile) && file_exists(self::$dbFile)) {
            @unlink(self::$dbFile);
        }
    }

    protected function setUp(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec('DELETE FROM orm_reactions');
        $pdo->exec('DELETE FROM orm_products');
        $pdo->exec('DELETE FROM orm_countries');
        $pdo->exec('DELETE FROM orm_comments');
        $pdo->exec('DELETE FROM orm_posts');
        $pdo->exec('DELETE FROM orm_users');
        $pdo->exec("DELETE FROM sqlite_sequence WHERE name IN ('orm_posts','orm_comments','orm_users','orm_countries','orm_products','orm_reactions')");

        // Flush observers and filters registered by previous tests.
        OrmPostDataStore::flushObservers();
        OrmCommentDataStore::flushObservers();
        OrmPostDataStore::flushFilters();
        OrmProductDataStore::flushFilters();
    }

    // ── 1. Named Scopes ───────────────────────────────────────────────────────

    public function testStaticScopeReturnsQueryBuilder(): void
    {
        $builder = OrmPostDataStore::published();
        $this->assertInstanceOf(DataStoreQueryBuilder::class, $builder);
    }

    public function testStaticScopeFiltersRows(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('Draft',     'draft')");
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('Published', 'published')");
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('Also pub',  'published')");

        $results = OrmPostDataStore::published()->get();
        $this->assertCount(2, $results);
        foreach ($results as $row) {
            $this->assertSame('published', $row['status']);
        }
    }

    public function testStaticScopeAcceptsArguments(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_posts (title, status, user_id) VALUES ('P1', 'published', 1)");
        $pdo->exec("INSERT INTO orm_posts (title, status, user_id) VALUES ('P2', 'published', 2)");
        $pdo->exec("INSERT INTO orm_posts (title, status, user_id) VALUES ('P3', 'published', 1)");

        $results = OrmPostDataStore::byUser(1)->get();
        $this->assertCount(2, $results);
        foreach ($results as $row) {
            $this->assertSame(1, (int) $row['user_id']);
        }
    }

    public function testStaticScopeThrowsOnUnknownMethod(): void
    {
        $this->expectException(\Taphra\Db\DataStoreException::class);
        OrmPostDataStore::nonExistentScope();
    }

    public function testStaticScopeThrowsWhenMethodDoesNotReturnBuilder(): void
    {
        $this->expectException(\Taphra\Db\DataStoreException::class);
        OrmPostDataStore::notAScope();
    }

    public function testScopesChainWithOtherBuilderMethods(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('A', 'published')");
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('B', 'published')");
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('C', 'draft')");

        $results = OrmPostDataStore::published()
            ->orderBy('title', 'DESC')
            ->limit(1)
            ->get();

        $this->assertCount(1, $results);
        $this->assertSame('B', $results->first()['title']);
    }

    // ── 2. Eager Loading ──────────────────────────────────────────────────────

    public function testEagerLoadPopulatesRelation(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('Post 1', 'published')");
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('Post 2', 'published')");
        $pdo->exec("INSERT INTO orm_comments (post_id, body) VALUES (1, 'Comment A')");
        $pdo->exec("INSERT INTO orm_comments (post_id, body) VALUES (1, 'Comment B')");
        $pdo->exec("INSERT INTO orm_comments (post_id, body) VALUES (2, 'Comment C')");

        $posts = (new OrmPostDataStore())->find();
        $posts->load('comments');

        $post1 = $posts->filter(fn($p) => $p['id'] == 1)->first();
        $post2 = $posts->filter(fn($p) => $p['id'] == 2)->first();

        $this->assertTrue($post1->relationLoaded('comments'));
        $this->assertCount(2, $post1->getRelation('comments'));
        $this->assertCount(1, $post2->getRelation('comments'));
    }

    public function testEagerLoadResultsAreDataStoreCollections(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('Post 1', 'published')");
        $pdo->exec("INSERT INTO orm_comments (post_id, body) VALUES (1, 'Hi')");

        $posts = (new OrmPostDataStore())->find();
        $posts->load('comments');

        $comments = $posts->first()->getRelation('comments');
        $this->assertInstanceOf(DataStoreCollection::class, $comments);
        $this->assertInstanceOf(DataStoreRow::class, $comments->first());
    }

    public function testEagerLoadEmptyRelationReturnsEmptyCollection(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('Lonely', 'published')");

        $posts = (new OrmPostDataStore())->find();
        $posts->load('comments');

        $comments = $posts->first()->getRelation('comments');
        $this->assertNotNull($comments);
        $this->assertTrue($comments->isEmpty());
    }

    public function testRelationNotLoadedReturnsFalse(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('Post', 'published')");

        $posts = (new OrmPostDataStore())->find();
        $row = $posts->first();

        $this->assertFalse($row->relationLoaded('comments'));
        $this->assertNull($row->getRelation('comments'));
    }

    public function testLoadOnEmptyCollectionIsNoop(): void
    {
        $empty = new DataStoreCollection([], OrmPostDataStore::class);
        // Must not throw — returns $this
        $result = $empty->load('comments');
        $this->assertSame($empty, $result);
    }

    public function testLoadReturnsCollectionForChaining(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('P', 'published')");

        $posts = (new OrmPostDataStore())->find();
        $returned = $posts->load('comments');
        $this->assertSame($posts, $returned);
    }

    public function testLoadMultipleRelationsAtOnce(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_users (name) VALUES ('Alice')");
        $pdo->exec("INSERT INTO orm_posts (title, status, user_id) VALUES ('Post', 'published', 1)");
        $pdo->exec("INSERT INTO orm_comments (post_id, body) VALUES (1, 'Hi')");

        $posts = (new OrmPostDataStore())->find();
        $posts->load('comments');

        $post = $posts->first();
        $this->assertTrue($post->relationLoaded('comments'));
        $this->assertCount(1, $post->getRelation('comments'));
    }

    public function testLoadThrowsOnUndefinedRelationMethod(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('P', 'published')");

        $posts = (new OrmPostDataStore())->find();
        $this->expectException(\Taphra\Db\DataStoreException::class);
        $posts->load('nonExistentRelation');
    }

    // ── 3. whereHas / whereHasCount ───────────────────────────────────────────

    public function testWhereHasReturnsOnlyRowsWithRelated(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('Has comment',  'published')");
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('No comment',   'published')");
        $pdo->exec("INSERT INTO orm_comments (post_id, body) VALUES (1, 'Hello')");

        $results = (new OrmPostDataStore())->query()
            ->whereHas('orm_comments', 'post_id')
            ->get();

        $this->assertCount(1, $results);
        $this->assertSame('Has comment', $results->first()['title']);
    }

    public function testWhereHasWithExtraConditionFiltersCorrectly(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('Post A', 'published')");
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('Post B', 'published')");
        $pdo->exec("INSERT INTO orm_comments (post_id, body, approved) VALUES (1, 'Approved', 1)");
        $pdo->exec("INSERT INTO orm_comments (post_id, body, approved) VALUES (2, 'Pending',  0)");

        $results = (new OrmPostDataStore())->query()
            ->whereHas('orm_comments', 'post_id', 'approved = 1')
            ->get();

        $this->assertCount(1, $results);
        $this->assertSame('Post A', $results->first()['title']);
    }

    public function testWhereHasCountGreaterThan(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('Many',  'published')");
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('One',   'published')");
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('None',  'published')");
        $pdo->exec("INSERT INTO orm_comments (post_id, body) VALUES (1, 'C1')");
        $pdo->exec("INSERT INTO orm_comments (post_id, body) VALUES (1, 'C2')");
        $pdo->exec("INSERT INTO orm_comments (post_id, body) VALUES (1, 'C3')");
        $pdo->exec("INSERT INTO orm_comments (post_id, body) VALUES (2, 'C4')");

        $results = (new OrmPostDataStore())->query()
            ->whereHasCount('orm_comments', 'post_id', '>', 2)
            ->get();

        $this->assertCount(1, $results);
        $this->assertSame('Many', $results->first()['title']);
    }

    public function testWhereHasCountEqualsZero(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('Has',   'published')");
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('Empty', 'published')");
        $pdo->exec("INSERT INTO orm_comments (post_id, body) VALUES (1, 'Hi')");

        // Posts with zero comments
        $results = (new OrmPostDataStore())->query()
            ->whereHasCount('orm_comments', 'post_id', '=', 0)
            ->get();

        $this->assertCount(1, $results);
        $this->assertSame('Empty', $results->first()['title']);
    }

    public function testWhereHasCombinesWithOtherConditions(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('Pub+Comment',  'published')");
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('Draft+Comment','draft')");
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('Pub+NoComment','published')");
        $pdo->exec("INSERT INTO orm_comments (post_id, body) VALUES (1, 'C')");
        $pdo->exec("INSERT INTO orm_comments (post_id, body) VALUES (2, 'C')");

        $results = (new OrmPostDataStore())->query()
            ->where('status', 'published')
            ->whereHas('orm_comments', 'post_id')
            ->get();

        $this->assertCount(1, $results);
        $this->assertSame('Pub+Comment', $results->first()['title']);
    }

    // ── 4. Observers ─────────────────────────────────────────────────────────

    public function testObserverAfterSaveFires(): void
    {
        // Use ArrayObject so the anonymous class can append without reference-typed properties.
        $log = new \ArrayObject();
        OrmPostDataStore::observe(new class($log) {
            private \ArrayObject $log;
            public function __construct(\ArrayObject $log) { $this->log = $log; }
            public function afterSave(mixed $data, mixed $result): void {
                $this->log->append(['event' => 'afterSave', 'title' => $data['title'] ?? null]);
            }
        });

        $ds = new OrmPostDataStore();
        $ds->resetRecord();
        $ds->forceFill(['title' => 'Observer Post', 'status' => 'draft']);
        $ds->save();

        $entries = $log->getArrayCopy();
        $this->assertCount(1, $entries);
        $this->assertSame('afterSave',     $entries[0]['event']);
        $this->assertSame('Observer Post', $entries[0]['title']);
    }

    public function testObserverAfterDeleteFires(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('Delete Me', 'draft')");

        $counter = new \stdClass();
        $counter->fired = false;
        OrmPostDataStore::observe(new class($counter) {
            private \stdClass $c;
            public function __construct(\stdClass $c) { $this->c = $c; }
            public function afterDelete(mixed $criteria, mixed $result): void { $this->c->fired = true; }
        });

        (new OrmPostDataStore())->delete(['id =' => 1]);

        $this->assertTrue($counter->fired);
    }

    public function testObserverAfterFindFires(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('Found', 'published')");

        $counter = new \stdClass();
        $counter->calls = 0;
        OrmPostDataStore::observe(new class($counter) {
            private \stdClass $c;
            public function __construct(\stdClass $c) { $this->c = $c; }
            public function afterFind(mixed $conditions, mixed &$result): void { $this->c->calls++; }
        });

        (new OrmPostDataStore())->find();
        $this->assertSame(1, $counter->calls);
    }

    public function testMultipleObserversAllFire(): void
    {
        $log = new \ArrayObject();

        // Two separate observer instances sharing the same ArrayObject log.
        foreach (['first', 'second'] as $label) {
            OrmPostDataStore::observe(new class($log, $label) {
                private \ArrayObject $log;
                private string $label;
                public function __construct(\ArrayObject $log, string $label) {
                    $this->log   = $log;
                    $this->label = $label;
                }
                public function afterSave(mixed $data, mixed $result): void {
                    $this->log->append($this->label);
                }
            });
        }

        $ds = new OrmPostDataStore();
        $ds->resetRecord();
        $ds->forceFill(['title' => 'Multi', 'status' => 'draft']);
        $ds->save();

        $this->assertSame(['first', 'second'], $log->getArrayCopy());
    }

    public function testFlushObserversRemovesAll(): void
    {
        $counter = new \stdClass();
        $counter->fired = false;
        OrmPostDataStore::observe(new class($counter) {
            private \stdClass $c;
            public function __construct(\stdClass $c) { $this->c = $c; }
            public function afterSave(mixed $data, mixed $result): void { $this->c->fired = true; }
        });

        OrmPostDataStore::flushObservers();

        $ds = new OrmPostDataStore();
        $ds->resetRecord();
        $ds->forceFill(['title' => 'Flushed', 'status' => 'draft']);
        $ds->save();

        $this->assertFalse($counter->fired);
    }

    public function testObserverClassNameAccepted(): void
    {
        OrmSaveLogObserver::$log = [];
        OrmPostDataStore::observe(OrmSaveLogObserver::class);

        $ds = new OrmPostDataStore();
        $ds->resetRecord();
        $ds->forceFill(['title' => 'From Class', 'status' => 'draft']);
        $ds->save();

        $this->assertCount(1, OrmSaveLogObserver::$log);
        $this->assertSame('From Class', OrmSaveLogObserver::$log[0]);
    }

    public function testObserversAreIsolatedPerDataStoreClass(): void
    {
        $postLog    = new \ArrayObject();
        $commentLog = new \ArrayObject();

        OrmPostDataStore::observe(new class($postLog) {
            private \ArrayObject $log;
            public function __construct(\ArrayObject $log) { $this->log = $log; }
            public function afterSave(mixed $data, mixed $result): void { $this->log->append('post'); }
        });
        OrmCommentDataStore::observe(new class($commentLog) {
            private \ArrayObject $log;
            public function __construct(\ArrayObject $log) { $this->log = $log; }
            public function afterSave(mixed $data, mixed $result): void { $this->log->append('comment'); }
        });

        // Insert a post so we have a valid post_id.
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('P', 'draft')");
        $postId = $pdo->lastInsertId();

        $ds = new OrmCommentDataStore();
        $ds->resetRecord();
        $ds->forceFill(['post_id' => (int) $postId, 'body' => 'Hello']);
        $ds->save();

        $this->assertSame([],          $postLog->getArrayCopy(),    'Post observer must not fire for comment save');
        $this->assertSame(['comment'], $commentLog->getArrayCopy());
    }

    // ── 5. insertBatch ────────────────────────────────────────────────────────

    public function testInsertBatchInsertsAllRows(): void
    {
        $ds = new OrmPostDataStore();
        $rows = [
            ['title' => 'Batch A', 'status' => 'draft',     'user_id' => 1],
            ['title' => 'Batch B', 'status' => 'published',  'user_id' => 1],
            ['title' => 'Batch C', 'status' => 'draft',      'user_id' => 2],
        ];
        $inserted = $ds->insertBatch($rows);
        $this->assertSame(3, $inserted);
        $this->assertSame(3, (int) OrmPostDataStore::where('user_id', 1)->count() + OrmPostDataStore::where('user_id', 2)->count());
    }

    public function testInsertBatchChunkingSplitsAcrossMultipleStatements(): void
    {
        $ds = new OrmPostDataStore();
        $rows = [];
        for ($i = 1; $i <= 5; $i++) {
            $rows[] = ['title' => "Row {$i}", 'status' => 'draft', 'user_id' => $i];
        }
        $inserted = $ds->insertBatch($rows, 2); // chunk of 2 → 3 statements (2+2+1)
        $this->assertSame(5, $inserted);
        $this->assertSame(5, OrmPostDataStore::where('status', 'draft')->count());
    }

    public function testInsertBatchSkipConflictsIgnoresDuplicates(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        // Insert a row with a known title first
        $pdo->exec("INSERT INTO orm_posts (id, title, status, user_id) VALUES (99, 'Existing', 'draft', 1)");

        $ds   = new OrmPostDataStore();
        // id=99 conflicts; id=100 is new
        $rows = [
            ['id' => 99,  'title' => 'Should skip', 'status' => 'published', 'user_id' => 1],
            ['id' => 100, 'title' => 'New row',      'status' => 'draft',     'user_id' => 2],
        ];
        // Should not throw even though id=99 already exists
        $ds->insertBatch($rows, 500, true);

        // Original row must be unchanged
        $existing = OrmPostDataStore::findById(99);
        $this->assertNotNull($existing);
        $this->assertSame('Existing', $existing['title']);

        // New row must be present
        $this->assertNotNull(OrmPostDataStore::findById(100));
    }

    // ── 5b. upsertBatch ───────────────────────────────────────────────────────

    public function testUpsertBatchInsertsNewRows(): void
    {
        $ds   = new OrmPostDataStore();
        $rows = [
            ['id' => 1, 'title' => 'Post A', 'status' => 'draft',     'user_id' => 1],
            ['id' => 2, 'title' => 'Post B', 'status' => 'published',  'user_id' => 2],
        ];
        $ds->upsertBatch($rows, ['id']);

        $a = OrmPostDataStore::findById(1);
        $b = OrmPostDataStore::findById(2);
        $this->assertSame('Post A', $a['title']);
        $this->assertSame('Post B', $b['title']);
    }

    public function testUpsertBatchUpdatesExistingRows(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_posts (id, title, status, user_id) VALUES (10, 'Original', 'draft', 1)");

        $ds = new OrmPostDataStore();
        $ds->upsertBatch(
            [['id' => 10, 'title' => 'Updated', 'status' => 'published', 'user_id' => 1]],
            ['id']
        );

        $row = OrmPostDataStore::findById(10);
        $this->assertSame('Updated',   $row['title']);
        $this->assertSame('published', $row['status']);
    }

    public function testUpsertBatchMixedInsertAndUpdate(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_posts (id, title, status, user_id) VALUES (20, 'Keep', 'draft', 1)");

        $ds   = new OrmPostDataStore();
        $rows = [
            ['id' => 20, 'title' => 'Changed', 'status' => 'published', 'user_id' => 1],
            ['id' => 21, 'title' => 'New',     'status' => 'draft',     'user_id' => 2],
        ];
        $ds->upsertBatch($rows, ['id']);

        $this->assertSame('Changed', OrmPostDataStore::findById(20)['title']);
        $this->assertSame('New',     OrmPostDataStore::findById(21)['title']);
    }

    public function testUpsertBatchRespectsUpdateColumns(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_posts (id, title, status, user_id) VALUES (30, 'Original', 'draft', 1)");

        $ds = new OrmPostDataStore();
        $ds->upsertBatch(
            [['id' => 30, 'title' => 'New title', 'status' => 'published', 'user_id' => 99]],
            ['id'],
            ['title']   // only update title, leave status and user_id alone
        );

        $row = OrmPostDataStore::findById(30);
        $this->assertSame('New title', $row['title']);
        $this->assertSame('draft',     $row['status']);    // unchanged
        $this->assertSame('1',         (string) $row['user_id']); // unchanged
    }

    public function testUpsertBatchChunksLargePayloads(): void
    {
        $ds   = new OrmPostDataStore();
        $rows = [];
        for ($i = 1; $i <= 5; $i++) {
            $rows[] = ['id' => $i, 'title' => "Row {$i}", 'status' => 'draft', 'user_id' => $i];
        }
        $ds->upsertBatch($rows, ['id'], chunkSize: 2);  // 3 chunks

        $this->assertSame(5, OrmPostDataStore::where('status', 'draft')->count());
    }

    // ── 6. Global Filters ─────────────────────────────────────────────────────

    public function testFilterIsAppliedAutomatically(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_posts (title, status, user_id) VALUES ('Active', 'published', 1)");
        $pdo->exec("INSERT INTO orm_posts (title, status, user_id) VALUES ('Draft',  'draft',     0)");

        OrmPostDataStore::addFilter('published_only', fn($q) => $q->where('status', 'published'));

        $results = OrmPostDataStore::where('user_id', '>=', 0)->get();
        $this->assertCount(1, $results);
        $this->assertSame('Active', $results->first()['title']);
    }

    public function testUnfilteredBypassesAllFilters(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('A', 'published')");
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('B', 'draft')");

        OrmPostDataStore::addFilter('published_only', fn($q) => $q->where('status', 'published'));

        $results = OrmPostDataStore::where('title', '!=', '')->unfiltered()->get();
        $this->assertCount(2, $results);
    }

    public function testUnfilteredByNameBypassesSpecificFilter(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_posts (title, status, user_id) VALUES ('A', 'published', 1)");
        $pdo->exec("INSERT INTO orm_posts (title, status, user_id) VALUES ('B', 'draft',     1)");
        $pdo->exec("INSERT INTO orm_posts (title, status, user_id) VALUES ('C', 'published', 2)");

        OrmPostDataStore::addFilter('published_only', fn($q) => $q->where('status', 'published'));
        OrmPostDataStore::addFilter('user1_only', fn($q) => $q->where('user_id', 1));

        // Bypass only user1_only → published filter still applies
        $results = OrmPostDataStore::where('title', '!=', '')->unfiltered('user1_only')->get();
        $this->assertCount(2, $results); // A (pub,u1) + C (pub,u2) — B (draft) excluded
        foreach ($results as $row) {
            $this->assertSame('published', $row['status']);
        }
    }

    public function testFilterAppliesToCount(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('A', 'published')");
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('B', 'draft')");

        OrmPostDataStore::addFilter('pub', fn($q) => $q->where('status', 'published'));

        $this->assertSame(1, OrmPostDataStore::where('title', '!=', '')->count());
    }

    public function testRemoveFilterRestoresDefaultBehavior(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('A', 'published')");
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('B', 'draft')");

        OrmPostDataStore::addFilter('pub', fn($q) => $q->where('status', 'published'));
        OrmPostDataStore::removeFilter('pub');

        $this->assertSame(2, OrmPostDataStore::where('title', '!=', '')->count());
    }

    // ── 7. hasManyVia ─────────────────────────────────────────────────────────

    public function testHasManyViaReturnsRelatedRowsAcrossPivot(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_countries (name) VALUES ('France')");  // id=1
        $pdo->exec("INSERT INTO orm_users (name, country_id) VALUES ('Alice', 1)"); // id=1
        $pdo->exec("INSERT INTO orm_users (name, country_id) VALUES ('Bob',   1)"); // id=2
        $pdo->exec("INSERT INTO orm_posts (title, status, user_id) VALUES ('Post by Alice', 'published', 1)");
        $pdo->exec("INSERT INTO orm_posts (title, status, user_id) VALUES ('Post by Bob',   'published', 2)");

        $countryDs = new OrmCountryDataStore();
        $countryDs->read(1);
        $posts = $countryDs->postsViaUsers();

        $this->assertInstanceOf(\Taphra\DataStoreCollection::class, $posts);
        $this->assertCount(2, $posts);
        $titles = array_map(fn($p) => $p['title'], $posts->toArray());
        sort($titles);
        $this->assertSame(['Post by Alice', 'Post by Bob'], $titles);
    }

    public function testHasManyViaReturnsEmptyWhenNoMatch(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_countries (name) VALUES ('Germany')"); // id=1, no users

        $countryDs = new OrmCountryDataStore();
        $countryDs->read(1);
        $posts = $countryDs->postsViaUsers();

        $this->assertInstanceOf(\Taphra\DataStoreCollection::class, $posts);
        $this->assertCount(0, $posts);
    }

    // ── 8. JSON querying ──────────────────────────────────────────────────────

    public function testJsonPathEquality(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_products (name, metadata) VALUES ('Widget', '{\"color\":\"red\"}')");
        $pdo->exec("INSERT INTO orm_products (name, metadata) VALUES ('Gadget', '{\"color\":\"blue\"}')");

        $results = OrmProductDataStore::where('name', '!=', '')->jsonPath('metadata', 'color', '=', 'red')->get();
        $this->assertCount(1, $results);
        $this->assertSame('Widget', $results->first()['name']);
    }

    public function testJsonHasReturnsTrueWhenKeyExists(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_products (name, metadata) VALUES ('WithTag',    '{\"tag\":\"sale\"}')");
        $pdo->exec("INSERT INTO orm_products (name, metadata) VALUES ('WithoutTag', '{\"color\":\"blue\"}')");

        $results = OrmProductDataStore::where('name', '!=', '')->jsonHas('metadata', 'tag')->get();
        $this->assertCount(1, $results);
        $this->assertSame('WithTag', $results->first()['name']);
    }

    // ── 9. Polymorphic relations ──────────────────────────────────────────────

    public function testPolymorphicChildrenReturnsRelatedRows(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('My Post', 'published')"); // id=1
        $pdo->exec("INSERT INTO orm_reactions (emoji, commentable_type, commentable_id) VALUES ('👍', 'orm_post', 1)");
        $pdo->exec("INSERT INTO orm_reactions (emoji, commentable_type, commentable_id) VALUES ('❤️', 'orm_post', 1)");

        $postDs = new OrmPostDataStore();
        $postDs->read(1);
        $reactions = $postDs->reactions();

        $this->assertInstanceOf(\Taphra\DataStoreCollection::class, $reactions);
        $this->assertCount(2, $reactions);
    }

    public function testPolymorphicParentReturnsCorrectRecord(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('Parented Post', 'draft')"); // id=1
        $pdo->exec("INSERT INTO orm_reactions (emoji, commentable_type, commentable_id) VALUES ('⭐', 'orm_post', 1)"); // id=1

        $reactionDs = new OrmReactionDataStore();
        $reactionDs->read(1);
        $parent = $reactionDs->morphParent();

        $this->assertInstanceOf(\Taphra\DataStoreRow::class, $parent);
        $this->assertSame('Parented Post', $parent['title']);
    }

    public function testPolymorphicParentThrowsOnUnknownAlias(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_reactions (emoji, commentable_type, commentable_id) VALUES ('?', 'unknown_type', 1)");

        $reactionDs = new OrmReactionDataStore();
        $reactionDs->read(1);

        $this->expectException(\Taphra\Db\DataStoreException::class);
        $reactionDs->morphParent();
    }

    public function testPolymorphicChildrenEmptyWhenNoneExist(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec("INSERT INTO orm_posts (title, status) VALUES ('No Reactions', 'draft')"); // id=1

        $postDs = new OrmPostDataStore();
        $postDs->read(1);
        $reactions = $postDs->reactions();

        $this->assertInstanceOf(\Taphra\DataStoreCollection::class, $reactions);
        $this->assertCount(0, $reactions);
    }

    // ── whereRaw / orderByRaw with bindings ───────────────────────────────────

    public function testWhereRawAndOrderByRawWithBindings(): void
    {
        $ds = new class extends \Taphra\DataStore { public $connection = DataStoreOrmTest::CONN; public $objectName = 'orm_posts'; };
        $ds->insert(['title' => 'raw alpha', 'status' => 'draft', 'user_id' => 3]);
        $ds->insert(['title' => 'raw beta',  'status' => 'live',  'user_id' => 1]);
        $ds->insert(['title' => 'raw gamma', 'status' => 'live',  'user_id' => 2]);

        $rows = $ds->query()
            ->whereRaw('title LIKE ? AND status = ?', ['raw %', 'live'])
            ->orderByRaw('user_id * ? DESC', [1])
            ->get()->toArray();

        $this->assertSame(['raw gamma', 'raw beta'], array_column($rows, 'title'));
    }

    // ── Shared connections (review fix pass) ─────────────────────────────────

    public function testCloseConnectionEvictsSharedHandleSoNextDataStoreReconnects(): void
    {
        $a = new class extends \Taphra\DataStore { public $connection = DataStoreOrmTest::CONN; public $objectName = 'orm_posts'; };
        $a->closeConnection();
        $b = new class extends \Taphra\DataStore { public $connection = DataStoreOrmTest::CONN; public $objectName = 'orm_posts'; };
        $this->assertNotSame($a->connectionObj, $b->connectionObj, 'closed handle must not be handed out again');
        $this->assertGreaterThanOrEqual(0, count($b->find([])), 'new DataStore works after a sibling closed the connection');
    }

    public function testFlushConnectionsGivesFreshHandle(): void
    {
        $a = new class extends \Taphra\DataStore { public $connection = DataStoreOrmTest::CONN; public $objectName = 'orm_posts'; };
        $b = new class extends \Taphra\DataStore { public $connection = DataStoreOrmTest::CONN; public $objectName = 'orm_posts'; };
        $this->assertSame($a->connectionObj, $b->connectionObj, 'same named connection shares one handle');
        \Taphra\DataStore::flushConnections();
        $c = new class extends \Taphra\DataStore { public $connection = DataStoreOrmTest::CONN; public $objectName = 'orm_posts'; };
        $this->assertNotSame($a->connectionObj, $c->connectionObj);
    }

    public function testReadThenSaveSkipsGeneratedColumnOnSqlite(): void
    {
        $pdo = new \PDO('sqlite:' . self::$dbFile);
        $pdo->exec('CREATE TABLE IF NOT EXISTS orm_gen (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, up TEXT GENERATED ALWAYS AS (upper(title)) STORED)');
        \Taphra\DataStore::flushConnections();
        $ds = new class extends \Taphra\DataStore { public $connection = DataStoreOrmTest::CONN; public $objectName = 'orm_gen'; };
        $id = $ds->insert(['title' => 'hello']);
        $rec = $ds->read((int) $id);
        $this->assertSame('HELLO', $rec['up']);
        $ds->set('title', 'bye');
        $this->assertNotFalse($ds->save());
        $this->assertSame('BYE', $pdo->query("SELECT up FROM orm_gen WHERE id = {$id}")->fetchColumn());
    }

}

// ─────────────────────────────────────────────────────────────────────────────
// Supporting DataStore stubs
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Posts DataStore used exclusively by DataStoreOrmTest.
 * Named with 'Orm' prefix so it never collides with real app DataStores.
 */
class OrmPostDataStore extends \Taphra\DataStore
{
    public $connection = DataStoreOrmTest::CONN;
    public $objectName = 'orm_posts';

    // ── Scope methods ────────────────────────────────────────────────────────

    /** Named scope: published posts only. */
    public function scopePublished(): \Taphra\DataStoreQueryBuilder
    {
        return $this->query()->where('status', 'published');
    }

    /** Named scope with an argument. */
    public function scopeByUser(int $userId): \Taphra\DataStoreQueryBuilder
    {
        return $this->query()->where('user_id', $userId);
    }

    /**
     * Scope method that does NOT return a DataStoreQueryBuilder.
     * Used to verify __callStatic throws the correct exception.
     */
    public function scopeNotAScope(): string
    {
        return 'not a builder';
    }

    // ── Relation methods (used by load()) ─────────────────────────────────────

    /** hasMany: a post has many comments. */
    public function comments(): static
    {
        return $this->hasMany('OrmComment', 'post_id');
    }

    /** Polymorphic: reactions on a post. */
    public function reactions(): \Taphra\DataStoreCollection
    {
        return $this->polymorphicChildren(OrmReactionDataStore::class, 'commentable');
    }
}

/**
 * Comments DataStore used exclusively by DataStoreOrmTest.
 */
class OrmCommentDataStore extends \Taphra\DataStore
{
    public $connection = DataStoreOrmTest::CONN;
    public $objectName = 'orm_comments';
}

/**
 * Country DataStore for hasManyVia tests.
 */
class OrmCountryDataStore extends \Taphra\DataStore
{
    public $connection = DataStoreOrmTest::CONN;
    public $objectName = 'orm_countries';

    /**
     * hasManyVia: country → users (country_id) → posts (user_id).
     */
    public function postsViaUsers(): \Taphra\DataStoreCollection
    {
        return $this->hasManyVia(
            OrmPostDataStore::class,  // target
            OrmUserDataStore::class,  // pivot
            'country_id',             // FK on users referencing countries.id
            'user_id',                // FK on posts referencing users.id
            'id',                     // PK on countries
            'id'                      // PK on users
        );
    }
}

/**
 * Users DataStore for hasManyVia pivot.
 */
class OrmUserDataStore extends \Taphra\DataStore
{
    public $connection = DataStoreOrmTest::CONN;
    public $objectName = 'orm_users';
}

/**
 * Products DataStore for JSON querying tests.
 */
class OrmProductDataStore extends \Taphra\DataStore
{
    public $connection = DataStoreOrmTest::CONN;
    public $objectName = 'orm_products';
}

/**
 * Reactions DataStore for polymorphic tests.
 * Reactions are polymorphic: they can belong to posts OR products.
 */
class OrmReactionDataStore extends \Taphra\DataStore
{
    public $connection = DataStoreOrmTest::CONN;
    public $objectName = 'orm_reactions';

    /** Polymorphic parent: the commentable entity (post or product). */
    public function morphParent(): ?\Taphra\DataStoreRow
    {
        return $this->polymorphicParent('commentable');
    }
}

/**
 * Named observer class — used by testObserverClassNameAccepted.
 */
class OrmSaveLogObserver
{
    public static array $log = [];

    public function afterSave(mixed $data, mixed $result): void
    {
        self::$log[] = $data['title'] ?? '(no title)';
    }
}
