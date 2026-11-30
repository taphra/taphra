<?php

require_once __DIR__ . '/PgTestCase.php';

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/**
 * Round-trip tests against a real PostgreSQL server. Each feature area from the
 * 2026-10-06 Postgres support spec adds its own test methods here.
 */
#[Group('pg')]
#[RequiresPhpExtension('pdo_pgsql')]
class PostgresIntegrationTest extends PgTestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$pdo->exec('DROP TABLE IF EXISTS pg_schema_probe');
        self::$pdo->exec(<<<'SQL'
            CREATE TABLE pg_schema_probe (
                id      SERIAL PRIMARY KEY,
                title   VARCHAR(100) NOT NULL,
                meta    JSONB,
                active  BOOLEAN NOT NULL DEFAULT TRUE,
                search  TSVECTOR GENERATED ALWAYS AS (to_tsvector('english', title)) STORED
            )
        SQL);
    }

    public static function tearDownAfterClass(): void
    {
        self::$pdo->exec('DROP TABLE IF EXISTS pg_schema_probe');
    }

    /** A DataStore bound to pg_schema_probe on the registered pg_test connection. */
    private static function probeStore(): \Taphra\DataStore
    {
        self::registerConnection('pg_test');
        return new class extends \Taphra\DataStore {
            public $connection = 'pg_test';
            public $objectName = 'pg_schema_probe';
        };
    }

    // ── Schema introspection ─────────────────────────────────────────────────

    public function testGetSchemaReadsTableDefinition(): void
    {
        $schema = self::$conn->getSchema('pg_schema_probe');

        $this->assertSame(['id', 'title', 'meta', 'active', 'search'], array_keys($schema));
        $this->assertTrue($schema['id']['isPrimary']);
        $this->assertFalse($schema['id']['isNull']);
        $this->assertSame('character varying(100)', $schema['title']['type']);
        $this->assertSame('jsonb', $schema['meta']['type']);
        $this->assertTrue($schema['meta']['isNull']);
        $this->assertSame('boolean', $schema['active']['type']);
        $this->assertSame('true', $schema['active']['Default']);
        $this->assertTrue($schema['search']['isGenerated']);
        $this->assertFalse($schema['title']['isGenerated']);
    }

    public function testGetSchemaThrowsForUnknownTable(): void
    {
        $this->expectException(\Taphra\Db\DbException::class);
        self::$conn->getSchema('no_such_table_anywhere');
    }

    public function testSchemaBuilderHasTableAndHasColumn(): void
    {
        $this->assertTrue(self::$schema->hasTable('pg_schema_probe'));
        $this->assertTrue(self::$schema->hasColumn('pg_schema_probe', 'meta'));
        $this->assertFalse(self::$schema->hasColumn('pg_schema_probe', 'nope'));
        $this->assertFalse(self::$schema->hasTable('no_such_table_anywhere'));
    }

    // ── RETURNING ────────────────────────────────────────────────────────────

    public function testInsertReturningThroughSqlQuery(): void
    {
        $rows = (new \Taphra\SqlQuery(self::$conn))
            ->insert('pg_schema_probe', ['title' => 'returning me'])
            ->returning(['id', 'title', 'active'])
            ->execute();
        $this->assertCount(1, $rows);
        $this->assertIsNumeric($rows[0]['id']);
        $this->assertSame('returning me', $rows[0]['title']);

        $upd = (new \Taphra\SqlQuery(self::$conn))
            ->update('pg_schema_probe', ['title' => 'returned twice'])
            ->where(new \Taphra\Criteria('id', '=', (int) $rows[0]['id']))
            ->returning('title')->execute();
        $this->assertSame([['title' => 'returned twice']], $upd);
    }

    public function testDataStoreInsertResolvesUuidPrimaryKeyViaReturning(): void
    {
        self::$pdo->exec('DROP TABLE IF EXISTS pg_uuid_probe');
        self::$pdo->exec('CREATE TABLE pg_uuid_probe (id UUID PRIMARY KEY DEFAULT gen_random_uuid(), name TEXT NOT NULL)');
        self::registerConnection('pg_test');
        $ds = new class extends \Taphra\DataStore {
            public $connection = 'pg_test';
            public $objectName = 'pg_uuid_probe';
        };
        $id = $ds->insert(['name' => 'uuid row']);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', (string) $id);
        $this->assertSame($id, $ds->getLastInsertId());
        self::$pdo->exec('DROP TABLE IF EXISTS pg_uuid_probe');
    }

    // ── Partial unique index + ON CONFLICT ... WHERE ─────────────────────────

    public function testUpsertAgainstPartialUniqueIndex(): void
    {
        self::$schema->dropIfExists('pg_upsert_probe');
        self::$schema->create('pg_upsert_probe', function ($t) {
            $t->id();
            $t->string('email');
            $t->string('name');
            $t->dateTime('deleted_at')->nullable();
        });
        self::$schema->addIndex('pg_upsert_probe', 'email', 'uq_pg_upsert_live', true, 'deleted_at IS NULL');

        // a soft-deleted row with the same email must not block the live upsert
        self::$pdo->exec("INSERT INTO pg_upsert_probe (email, name, deleted_at) VALUES ('a@example.com', 'old', NOW())");

        $up = fn(string $name) => (new \Taphra\SqlQuery(self::$conn))
            ->upsert('pg_upsert_probe', ['email' => 'a@example.com', 'name' => $name], ['email'], ['name'])
            ->onConflictWhere('deleted_at IS NULL')
            ->returning(['id', 'name'])
            ->execute();

        $first  = $up('first');
        $second = $up('second');
        $this->assertSame($first[0]['id'], $second[0]['id'], 'conflict path updated the live row');
        $this->assertSame('second', $second[0]['name']);
        $this->assertSame(2, (int) self::$pdo->query("SELECT COUNT(*) FROM pg_upsert_probe WHERE email = 'a@example.com'")->fetchColumn());

        $n = self::$conn->upsertBatch(
            [['email' => 'b@example.com', 'name' => 'b1'], ['email' => 'a@example.com', 'name' => 'third']],
            'pg_upsert_probe', ['email'], ['name'], 'deleted_at IS NULL'
        );
        $this->assertSame(2, $n);
        $this->assertSame('third', self::$pdo->query("SELECT name FROM pg_upsert_probe WHERE email = 'a@example.com' AND deleted_at IS NULL")->fetchColumn());

        self::$schema->dropIfExists('pg_upsert_probe');
    }

    // ── Full-text search: generated tsvector, GIN, pg_trgm, ranked raw query ─

    public function testFullTextSearchWithGeneratedTsvectorGinAndTrigram(): void
    {
        self::$schema->createExtension('pg_trgm');
        self::$schema->dropIfExists('pg_fts_posts');
        self::$schema->create('pg_fts_posts', function ($t) {
            $t->id();
            $t->string('title');
            $t->text('body')->nullable();
            $t->jsonb('meta')->nullable();
            $t->boolean('published')->default(false);
            $t->tsvector('search')->generatedAs("to_tsvector('english', coalesce(title,'') || ' ' || coalesce(body,''))");
            $t->timestamps();
        });
        self::$schema->ginIndex('pg_fts_posts', 'search');
        self::$schema->ginIndex('pg_fts_posts', 'title', null, 'gin_trgm_ops');

        $indexes = self::$pdo->query("SELECT indexdef FROM pg_indexes WHERE tablename = 'pg_fts_posts'")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertNotEmpty(array_filter($indexes, fn($d) => str_contains($d, 'USING gin (search)')));
        $this->assertNotEmpty(array_filter($indexes, fn($d) => str_contains($d, 'gin_trgm_ops')));

        $ins = fn(array $r) => (new \Taphra\SqlQuery(self::$conn))->insert('pg_fts_posts', $r)->execute();
        $ins(['title' => 'Caring for cats',        'body' => 'Cats need routine and play.',           'published' => true,  'meta' => ['tags' => ['pets']]]);
        $ins(['title' => 'Cat food comparison',    'body' => 'Which brands do cats actually eat?',    'published' => true,  'meta' => null]);
        $ins(['title' => 'Draft about cats',       'body' => 'cats cats cats',                       'published' => false, 'meta' => null]);
        $ins(['title' => 'Gardening in autumn',    'body' => 'Nothing about felines here.',          'published' => true,  'meta' => null]);

        $q    = 'cats';
        $rows = (new \Taphra\SqlQuery(self::$conn))
            ->select(['id', 'title'])
            ->from('pg_fts_posts')
            ->whereRaw("search @@ plainto_tsquery('english', ?)", [$q])
            ->whereRaw('published = ?', [true])
            ->orderByRaw("ts_rank(search, plainto_tsquery('english', ?)) DESC", [$q])
            ->limit(20)
            ->fetch(true, false);

        $this->assertSame(['Caring for cats', 'Cat food comparison'], array_column($rows, 'title'));

        // trigram similarity through the raw query API
        $fuzzy = self::$conn->query(
            'SELECT title FROM pg_fts_posts WHERE title % ? ORDER BY similarity(title, ?) DESC LIMIT 1',
            true, false, ['gardening autum', 'gardening autum']
        );
        $this->assertSame('Gardening in autumn', $fuzzy[0]['title']);

        self::$schema->dropIfExists('pg_fts_posts');
    }

    // ── Transactions ─────────────────────────────────────────────────────────

    public function testTransactionCommitsAndRollsBackOnException(): void
    {
        $ds    = self::probeStore();
        $count = fn() => (int) self::$pdo->query('SELECT COUNT(*) FROM pg_schema_probe')->fetchColumn();
        $before = $count();

        $id = $ds::transaction(function () use ($ds) {
            return $ds->insert(['title' => 'committed']);
        });
        $this->assertIsNumeric($id);
        $this->assertSame($before + 1, $count());

        try {
            $ds::transaction(function () use ($ds) {
                $ds->insert(['title' => 'rolled back 1']);
                $ds->insert(['title' => 'rolled back 2']);
                throw new \RuntimeException('abort');
            });
            $this->fail('exception should propagate');
        } catch (\RuntimeException $e) {
            $this->assertSame('abort', $e->getMessage());
        }
        $this->assertSame($before + 1, $count(), 'no partial writes after rollback');

        try {
            $ds::transaction(function () use ($ds) {
                $ds->insert(['title' => 'partial']);
                self::$conn->execute('INSERT INTO pg_schema_probe (title, active) VALUES (?, ?)', ['bad', 'not-a-bool']);
            });
            $this->fail('DbException should propagate');
        } catch (\Taphra\Db\DbException $e) {
            $this->assertStringContainsString('boolean', $e->getMessage());
        }
        $this->assertSame($before + 1, $count(), 'failed statement inside transaction leaves no rows');
    }

    // ── Typed binding / jsonb ────────────────────────────────────────────────

    public function testBooleanNullIntegerAndJsonbRoundTrip(): void
    {
        self::$schema->dropIfExists('pg_bind_probe');
        self::$schema->create('pg_bind_probe', function ($t) {
            $t->id();
            $t->boolean('flag')->default(false);
            $t->integer('n')->nullable();
            $t->jsonb('meta')->nullable();
            $t->string('label')->nullable();
        });

        $q = (new \Taphra\SqlQuery(self::$conn))
            ->insert('pg_bind_probe', ['flag' => false, 'n' => null, 'meta' => ['tags' => ['a', 'b'], 'ok' => true], 'label' => 'first']);
        $this->assertTrue($q->execute());

        $q = (new \Taphra\SqlQuery(self::$conn))
            ->insert('pg_bind_probe', ['flag' => true, 'n' => 7, 'meta' => null, 'label' => null]);
        $this->assertTrue($q->execute());

        self::$conn->enableTypeCasting('pg_bind_probe');
        $rows = (new \Taphra\SqlQuery(self::$conn))->select('*')->from('pg_bind_probe')->orderBy('id', 'ASC')->fetch(true, false);
        $rows = array_map(fn($r) => self::$conn->castRow($r, 'pg_bind_probe'), $rows);

        $this->assertFalse($rows[0]['flag']);
        $this->assertNull($rows[0]['n']);
        $this->assertEquals(['tags' => ['a', 'b'], 'ok' => true], $rows[0]['meta']); // == ignores key order (jsonb reorders keys)
        $this->assertTrue($rows[1]['flag']);
        $this->assertSame(7, $rows[1]['n']);
        $this->assertNull($rows[1]['meta']);
        $this->assertNull($rows[1]['label']);

        $hit = (new \Taphra\SqlQuery(self::$conn))->select('id')->from('pg_bind_probe')
            ->where(new \Taphra\Criteria('flag', '=', false))->fetch(true, false);
        $this->assertCount(1, $hit);

        self::$schema->dropIfExists('pg_bind_probe');
    }

    public function testSaveAfterReadSkipsGeneratedColumn(): void
    {
        $ds = self::probeStore();
        $id = $ds->insert(['title' => 'generated columns', 'active' => true]);
        $this->assertIsNumeric($id);

        $rec = $ds->read((int) $id);
        $this->assertNotEmpty($rec['search'], 'generated tsvector should be populated');

        $ds->set('title', 'generated columns edited');
        $this->assertNotFalse($ds->save());

        $row = self::$pdo->query("SELECT title, search::text AS s FROM pg_schema_probe WHERE id = {$id}")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('generated columns edited', $row['title']);
        $this->assertStringContainsString('edit', $row['s']);
    }

    public function testServerIsPostgres12OrLater(): void
    {
        $version = (int) self::$pdo->query('SHOW server_version_num')->fetchColumn();
        $this->assertGreaterThanOrEqual(120000, $version);
    }
}
