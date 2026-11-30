<?php

require_once __DIR__ . '/PgTestCase.php';

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Taphra\Criteria;
use Taphra\Db\DbException;
use Taphra\Db\DataStoreException;
use Taphra\Http\ListQuery;

/**
 * The database security audit's proofs of concept, replayed against a real
 * PostgreSQL server. PostgreSQL (standard_conforming_strings = on) ignores the
 * backslash escaping the query builder used to apply, so each of these was a
 * working injection or a broken query before the fix.
 */
#[Group('pg')]
#[RequiresPhpExtension('pdo_pgsql')]
class PgSecurityRegressionTest extends PgTestCase
{
    public const CONN = 'pg_dbfix';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::registerConnection(self::CONN);
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$pdo)) {
            self::$pdo->exec('DROP TABLE IF EXISTS pg_dbfix_users');
            self::$pdo->exec('DROP TABLE IF EXISTS pg_dbfix_pages');
        }
    }

    protected function setUp(): void
    {
        self::$pdo->exec('DROP TABLE IF EXISTS pg_dbfix_users');
        self::$pdo->exec("CREATE TABLE pg_dbfix_users (
            id SERIAL PRIMARY KEY, name TEXT NOT NULL, email TEXT, role TEXT NOT NULL DEFAULT 'user',
            is_admin BOOLEAN NOT NULL DEFAULT FALSE, secret TEXT, meta JSONB)");
        self::$pdo->exec("INSERT INTO pg_dbfix_users (name, email, role, is_admin, secret, meta) VALUES
            ('alice', 'a@x', 'user',  false, 'alice-secret', '{\"color\":\"blue\",\"size\":{\"w\":3},\"tags\":[\"x\",\"y\"]}'),
            ('bob',   'b@x', 'user',  false, 'bob-secret',   '{\"color\":\"red\",\"size\":{\"w\":5},\"tags\":[\"z\"]}'),
            ('root',  'r@x', 'admin', true,  'ROOT-SECRET',  '{\"color\":\"green\",\"size\":{\"w\":9},\"tags\":[]}'),
            ('a_b',   'ab@x', 'user', false, 's4', '{}'),
            ('a%c',   'ac@x', 'user', false, 's5', '{}')");
        self::$pdo->exec('DROP TABLE IF EXISTS pg_dbfix_pages');
        self::$pdo->exec('CREATE TABLE pg_dbfix_pages (slug TEXT PRIMARY KEY, title TEXT, owner INT)');
        self::$pdo->exec("INSERT INTO pg_dbfix_pages VALUES ('a', 'A', 1), ('b', 'B', 2), ('c', 'C', 3)");
        \Taphra\DataStore::flushConnections();
        $_GET = [];
        $_POST = [];
    }

    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
    }

    private function roles(): array
    {
        return self::$pdo->query('SELECT id, role FROM pg_dbfix_users ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    private function userCount(): int
    {
        return (int) self::$pdo->query('SELECT COUNT(*) FROM pg_dbfix_users')->fetchColumn();
    }

    // ── C3 ───────────────────────────────────────────────────────────────────

    public function testQuotePayloadInWhereReturnsNoRows(): void
    {
        $this->assertCount(0, PgDbFixUserDataStore::where('email', "nobody' OR 1=1 --")->get());
        $this->assertNull(PgDbFixUserDataStore::where('email', "nobody' OR 1=1 --")->first());
        $this->assertSame(0, PgDbFixUserDataStore::where('email', "nobody' OR 1=1 --")->count());
    }

    public function testUnionPayloadDoesNotLeakSecrets(): void
    {
        $payload = 'x\' UNION SELECT id,name,email,role,is_admin,secret,meta FROM pg_dbfix_users WHERE role=$$admin$$ --';
        $this->assertCount(0, PgDbFixUserDataStore::where('email', $payload)->get());
    }

    public function testWhereInAndListQueryPayloadsReturnNoRows(): void
    {
        $this->assertCount(0, (new PgDbFixUserDataStore())->query()->whereIn('email', ["x') OR 1=1 --"])->get());
        $rows = ListQuery::fromRequest()->where('name', "zz' OR 1=1 --")->apply(new PgDbFixUserDataStore())->get();
        $this->assertCount(0, $rows);
    }

    public function testToSqlEmbedsAPostgresSafeLiteral(): void
    {
        $sql = PgDbFixUserDataStore::where('email', "nobody' OR 1=1 --")->toSql();
        $this->assertStringContainsString("'nobody'' OR 1=1 --'", $sql);
        // The literal is inert when run as-is.
        $this->assertSame([], self::$pdo->query($sql)->fetchAll());
    }

    public function testSubqueryCteAndUnionValuesAreBound(): void
    {
        $conn = (new PgDbFixUserDataStore())->connectionManager->getConnection();
        $b    = chr(92) . "' ? ";
        $a    = "OR 1=1) SELECT * FROM pg_dbfix_users -- ";
        $q    = (new \Taphra\SqlQuery($conn))
            ->with('t', (new \Taphra\SqlQuery($conn))->select('*')->from('pg_dbfix_users')->where(['email' => $b]))
            ->select('*')->from('t')->where(['name' => $a])
            ->union((new \Taphra\SqlQuery($conn))->select('*')->from('pg_dbfix_users')->where(['email' => "x' OR '1'='1"]));
        $st = $q->toString();
        $this->assertStringNotContainsString("'1'='1", $st['sqlWithParams']);
        $this->assertSame([], $q->fetch(true, false));
        $ok = (new \Taphra\SqlQuery($conn))->select('*')
            ->from((new \Taphra\SqlQuery($conn))->select(['id', 'name'])->from('pg_dbfix_users')->where(['role' => 'admin']), 'a')
            ->fetch(true, false);
        $this->assertSame('root', $ok[0]['name']);
    }

    // ── C4 / H6 ──────────────────────────────────────────────────────────────

    public function testArraySelectorDeleteIsBound(): void
    {
        (new PgDbFixUserDataStore())->delete(['id' => '2']);
        $this->assertSame(4, $this->userCount());
        try {
            (new PgDbFixUserDataStore())->delete(['id' => '1 OR 1=1']);
        } catch (DbException $e) {
            // invalid input syntax for type integer: the value stayed a value
        }
        $this->assertSame(4, $this->userCount());
    }

    public function testRowSaveWithTamperedKeyUpdatesOneRow(): void
    {
        $row = PgDbFixUserDataStore::findById(1);
        $row->id   = '1 OR 1=1';
        $row->role = 'admin';
        $row->save();
        $this->assertSame([1 => 'admin', 2 => 'user', 3 => 'admin', 4 => 'user', 5 => 'user'], $this->roles());
    }

    public function testLegacyEqualsSelectorIsBound(): void
    {
        try {
            (new PgDbFixOpenUserDataStore())->update(['id' => '=' . '1 OR 1=1'], ['role' => 'admin']);
        } catch (DbException $e) {
            // invalid input syntax for type integer
        }
        $this->assertSame([1 => 'user', 2 => 'user', 3 => 'admin', 4 => 'user', 5 => 'user'], $this->roles());
    }

    public function testSaveOnStringKeyedTableUsesABoundKey(): void
    {
        $ds = new PgDbFixPageDataStore();
        $ds->save(['slug' => 'b', 'title' => 'Bee']);
        $ds->save(['slug' => "'a' AND 1=CAST((SELECT secret FROM pg_dbfix_users WHERE role=\$\$admin\$\$) AS int) --", 'title' => 't']);
        $this->assertSame(
            ['a' => 'A', 'b' => 'Bee', 'c' => 'C'],
            self::$pdo->query('SELECT slug, title FROM pg_dbfix_pages ORDER BY slug')->fetchAll(\PDO::FETCH_KEY_PAIR)
        );
    }

    // ── H8 ───────────────────────────────────────────────────────────────────

    public function testArrayIdsAndExpressionKeysAreRejected(): void
    {
        foreach ([
            fn() => PgDbFixUserDataStore::findById(['1=1 ORDER BY is_admin DESC --']),
            fn() => PgDbFixUserDataStore::findById(['role=$$admin$$ OR id' => '1']),
            fn() => (new PgDbFixUserDataStore())->read(['1=1 ORDER BY id DESC --']),
        ] as $i => $fn) {
            try {
                $fn();
                $this->fail("case $i should throw");
            } catch (DataStoreException $e) {
                $this->assertStringContainsString('Invalid id', $e->getMessage());
            }
        }
        $this->expectException(DbException::class);
        (new PgDbFixUserDataStore())->find(['is_admin=true OR name' => 'x']);
    }

    // ── M7 ───────────────────────────────────────────────────────────────────

    public function testInjectedJsonPathsAreRejected(): void
    {
        foreach ([
            fn() => PgDbFixUserDataStore::jsonPath('meta', "color' = 'x' OR 1=1 --", '=', 'blue')->get(),
            fn() => PgDbFixUserDataStore::jsonHas('meta', "color' OR 1=1 --")->get(),
            fn() => PgDbFixUserDataStore::orderByJson('meta', "color', (SELECT 1/0)) --", 'asc')->get(),
        ] as $i => $fn) {
            try {
                $fn();
                $this->fail("case $i should throw");
            } catch (DataStoreException $e) {
                $this->assertStringContainsString('Invalid JSON path', $e->getMessage());
            }
        }
    }

    public function testJsonQueriesWorkOnJsonb(): void
    {
        $names = fn($q) => array_column($q->get()->toArray(), 'name');
        $this->assertSame(['alice'], $names(PgDbFixUserDataStore::jsonPath('meta', 'color', '=', 'blue')));
        $this->assertSame(['root'], $names(PgDbFixUserDataStore::jsonPath('meta', 'size.w', '>', 6)));
        $this->assertSame(['alice'], $names(PgDbFixUserDataStore::jsonPath('meta', 'tags.1', '=', 'y')));
        $this->assertCount(3, PgDbFixUserDataStore::jsonHas('meta', 'color')->get());
        $this->assertCount(3, PgDbFixUserDataStore::jsonHas('meta', 'size.w')->get());
        $this->assertSame(['root', 'bob', 'alice'], $names(PgDbFixUserDataStore::jsonHas('meta', 'size')->orderByJson('meta', 'size.w', 'desc')));
    }

    // ── M8 ───────────────────────────────────────────────────────────────────

    public function testOrderByOperatorLimitAndGroupByCannotCarrySql(): void
    {
        $ds = new PgDbFixUserDataStore();
        $cases = [
            fn() => $ds->query()->orderBy('(SELECT CASE WHEN substr(secret,1,1)=$$R$$ THEN 1 ELSE 1/(SELECT 0) END FROM pg_dbfix_users WHERE id=3)')->get(),
            fn() => $ds->find(new Criteria('name', "= 'x' OR 1=1 OR name =", 'alice')),
            fn() => $ds->query()->where('name', "= 'x' OR 1=1 OR name =", 'alice')->get(),
            fn() => $ds->query()->selectRaw('count(*) c')->groupBy('role) UNION SELECT count(*) FROM pg_dbfix_users --')->get(),
        ];
        foreach ($cases as $i => $fn) {
            try {
                $fn();
                $this->fail("case $i should throw");
            } catch (DbException | DataStoreException $e) {
                $this->assertMatchesRegularExpression('/invalid|not allowed/i', $e->getMessage());
            }
        }
        // LIMIT/OFFSET are cast to integers: the boolean oracle is gone.
        $this->assertCount(1, $ds->find([], "1 OFFSET (SELECT CASE WHEN substr(secret,1,1)=\$\$X\$\$ THEN 0 ELSE 1/(SELECT 0) END FROM pg_dbfix_users WHERE id=3)"));
        $rows = $ds->query()->selectRaw('role, COUNT(*) AS c')->groupBy('role')->orderBy('role')->get();
        $this->assertSame(['admin' => 1, 'user' => 4], array_column($rows->toArray(), 'c', 'role'));
    }

    // ── M9 ───────────────────────────────────────────────────────────────────

    public function testColumnKeysAreQuotedAndFillableIsHonoured(): void
    {
        try {
            (new PgDbFixOpenUserDataStore())->save(['name","role' => 'mallory', 'email' => 'admin']);
            $this->fail('a quote in a column key must be rejected');
        } catch (DbException $e) {
            $this->assertStringContainsString('Invalid column name', $e->getMessage());
        }
        (new PgDbFixUserDataStore())->save(['name' => 'eve', 'email' => 'e@x', 'role' => 'admin', 'is_admin' => true]);
        $row = self::$pdo->query("SELECT role, is_admin FROM pg_dbfix_users WHERE name = 'eve'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(['role' => 'user', 'is_admin' => false], $row);
    }

    /** Final review: firstOrCreate() and updateOrCreate() wrote $data past $fillable. */
    public function testFirstOrCreateAndUpdateOrCreateHonourFillableForTheData(): void
    {
        (new PgDbFixUserDataStore())->firstOrCreate(['email' => 'y@x'], ['name' => 'yan', 'role' => 'admin', 'is_admin' => true]);
        $row = self::$pdo->query("SELECT name, role, is_admin FROM pg_dbfix_users WHERE email = 'y@x'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(['name' => 'yan', 'role' => 'user', 'is_admin' => false], $row);

        (new PgDbFixUserDataStore())->updateOrCreate(['email' => 'z@x'], ['name' => 'zed', 'role' => 'admin', 'is_admin' => true]);
        $row = self::$pdo->query("SELECT name, role, is_admin FROM pg_dbfix_users WHERE email = 'z@x'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(['name' => 'zed', 'role' => 'user', 'is_admin' => false], $row);

        (new PgDbFixUserDataStore())->updateOrCreate(['email' => 'a@x'], ['name' => 'alice2', 'role' => 'admin']);
        $this->assertSame('user', $this->roles()[1]);

        // Conditions come from code and are written as given.
        (new PgDbFixUserDataStore())->firstOrCreate(['email' => 'op@x', 'role' => 'operator'], ['name' => 'op']);
        $this->assertSame('operator', self::$pdo->query("SELECT role FROM pg_dbfix_users WHERE email = 'op@x'")->fetchColumn());
    }

    /** $guarded in any case; a key that is not a column (Postgres: "ROLE" is not role) is dropped, not an error. */
    public function testGuardedMatchesAnyCaseAndKeysMustBeExactColumns(): void
    {
        (new PgDbFixGuardedUserDataStore())->save(['name' => 'mallory', 'email' => 'm@x', 'ROLE' => 'admin', 'role' => 'admin', 'Nickname' => 'x']);
        $this->assertSame('user', self::$pdo->query("SELECT role FROM pg_dbfix_users WHERE name = 'mallory'")->fetchColumn());
    }

    // ── L9 + CrudController on PostgreSQL ────────────────────────────────────

    private function crud(callable $fn): mixed
    {
        set_error_handler(fn($no, $str) => str_contains($str, 'headers already sent') || str_contains($str, 'response code'), E_WARNING);
        $code = http_response_code();
        try {
            return $fn();
        } finally {
            // The status code is process-wide: put it back for later tests.
            http_response_code(is_int($code) ? $code : 200);
            restore_error_handler();
        }
    }

    public function testCrudIndexWithSearchSortAndHugePage(): void
    {
        $c = new PgDbFixUserCrudController();
        $c->search = ['name', 'email'];
        $c->sort   = ['name', 'id'];

        $_GET = ['search' => 'a', 'sort' => 'name', 'dir' => 'desc'];
        $out = json_decode($this->crud(fn() => $c->index()), true);
        $this->assertSame(['alice', 'a_b', 'a%c'], array_column($out['data'], 'name'));
        $this->assertArrayNotHasKey('items', $out['meta']);
        $this->assertStringNotContainsString('secret', json_encode($out));

        $_GET = ['search' => '_'];
        $this->assertSame(['a_b'], array_column(json_decode($this->crud(fn() => $c->index()), true)['data'], 'name'));
        $_GET = ['search' => '%'];
        $this->assertSame(['a%c'], array_column(json_decode($this->crud(fn() => $c->index()), true)['data'], 'name'));

        $_GET = ['page' => '99999999999999999999'];
        $out = json_decode($this->crud(fn() => $c->index()), true);
        $this->assertSame([], $out['data']);
        $this->assertSame(5, $out['meta']['total']);
    }

    public function testCrudShowStoreUpdateDestroy(): void
    {
        $c = new PgDbFixUserCrudController();
        $this->assertSame(['id' => 3, 'name' => 'root'], json_decode($this->crud(fn() => $c->show('3')), true));

        $_POST = ['name' => 'eve', 'email' => 'e@x', 'role' => 'admin'];
        $stored = json_decode($this->crud(fn() => $c->store()), true);
        $this->assertSame(['id' => 6, 'name' => 'eve'], $stored);

        $_POST = ['name' => 'eve2', 'email' => 'e2@x'];
        $this->assertSame(['id' => 6, 'name' => 'eve2'], json_decode($this->crud(fn() => $c->update('6')), true));

        $this->assertSame('', $this->crud(fn() => $c->destroy('6')));
        $this->assertSame(5, $this->userCount());
        foreach (['+1-id', '1 OR 1=1'] as $id) {
            $this->crud(fn() => $c->destroy($id));
        }
        $this->assertSame(5, $this->userCount());
        $this->assertSame([1 => 'user', 2 => 'user', 3 => 'admin', 4 => 'user', 5 => 'user'], $this->roles());
    }

    public function testSchemaDefaultWithQuoteIsValidSql(): void
    {
        self::$schema->dropIfExists('pg_dbfix_defaults');
        self::$schema->create('pg_dbfix_defaults', function ($t) {
            $t->id();
            $t->string('s')->default("it's");
            $t->string('b')->default('a\\b');
        });
        self::$pdo->exec('INSERT INTO pg_dbfix_defaults DEFAULT VALUES');
        $row = self::$pdo->query('SELECT s, b FROM pg_dbfix_defaults')->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(['s' => "it's", 'b' => 'a\\b'], $row);
        self::$schema->drop('pg_dbfix_defaults');
    }
}

class PgDbFixUserDataStore extends \Taphra\DataStore
{
    public $connection = PgSecurityRegressionTest::CONN;
    public $objectName = 'pg_dbfix_users';
    protected $fillable = ['name', 'email'];
}

class PgDbFixOpenUserDataStore extends \Taphra\DataStore
{
    public $connection = PgSecurityRegressionTest::CONN;
    public $objectName = 'pg_dbfix_users';
}

class PgDbFixGuardedUserDataStore extends \Taphra\DataStore
{
    public $connection = PgSecurityRegressionTest::CONN;
    public $objectName = 'pg_dbfix_users';
    protected $guarded = ['id', 'role', 'is_admin', 'secret'];
}

class PgDbFixPageDataStore extends \Taphra\DataStore
{
    public $connection = PgSecurityRegressionTest::CONN;
    public $objectName = 'pg_dbfix_pages';
    protected $fillable = ['slug', 'title'];
}

class PgDbFixUserResource extends \Taphra\ApiResource
{
    public function transform(array $row): array
    {
        return ['id' => isset($row['id']) ? (int) $row['id'] : null, 'name' => $row['name'] ?? null];
    }
}

class PgDbFixUserFormRequest extends \Taphra\FormRequest
{
    public function rules(): array { return ['name' => 'required', 'email' => 'required']; }
}

class PgDbFixUserCrudController extends \Taphra\CrudController
{
    public array $sort = [];
    public array $search = [];

    protected function datastoreClass(): string   { return PgDbFixUserDataStore::class; }
    protected function formRequestClass(): string { return PgDbFixUserFormRequest::class; }
    protected function resourceClass(): string    { return PgDbFixUserResource::class; }
    protected function sortable(): array          { return $this->sort; }
    protected function searchable(): array        { return $this->search; }
    protected function header(string $name, string $value): void {}
}
