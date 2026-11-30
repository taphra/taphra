<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Taphra\Config;
use Taphra\Http\ListQuery;

/**
 * The audit's MySQL/MariaDB proofs of concept against a real server.
 *
 * Skipped unless TAPHRA_MYSQL_HOST is set, e.g.:
 *   docker run -d --name taphra_mysql -e MARIADB_ROOT_PASSWORD=taphra -e MARIADB_DATABASE=taphra_test mariadb:11
 *   TAPHRA_MYSQL_HOST=… TAPHRA_MYSQL_PASSWORD=taphra phpunit -c test/phpunit.xml --testsuite mysql
 * (needs pdo_mysql).
 */
#[Group('mysql')]
#[RequiresPhpExtension('pdo_mysql')]
class MysqlSecurityRegressionTest extends TestCase
{
    public const CONN = 'mysql_dbfix';

    private static \PDO $pdo;

    public static function setUpBeforeClass(): void
    {
        if (!extension_loaded('pdo_mysql') || getenv('TAPHRA_MYSQL_HOST') === false) {
            self::markTestSkipped('Set TAPHRA_MYSQL_HOST/PORT/DB/USER/PASSWORD to run the mysql suite.');
        }
        $cfg = [
            'type' => 'mysql', 'host' => getenv('TAPHRA_MYSQL_HOST'),
            'port' => (int) (getenv('TAPHRA_MYSQL_PORT') ?: 3306), 'name' => getenv('TAPHRA_MYSQL_DB') ?: 'taphra_test',
            'user' => getenv('TAPHRA_MYSQL_USER') ?: 'root', 'password' => getenv('TAPHRA_MYSQL_PASSWORD') ?: '',
            'charset' => 'utf8mb4', 'persistent' => false, 'extra' => [],
        ];
        foreach ($cfg as $k => $v) {
            Config::set('databases.' . self::CONN . '.' . $k, $v);
        }
        $dsn = "mysql:host={$cfg['host']};port={$cfg['port']};dbname={$cfg['name']};charset=utf8mb4";
        for ($i = 0; $i < 30; $i++) {
            try {
                self::$pdo = new \PDO($dsn, $cfg['user'], $cfg['password']);
                break;
            } catch (\PDOException $e) {
                if ($i === 29) {
                    throw $e;
                }
                sleep(1);
            }
        }
        self::$pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$pdo)) {
            self::$pdo->exec('DROP TABLE IF EXISTS my_dbfix_users');
        }
    }

    protected function setUp(): void
    {
        self::$pdo->exec('DROP TABLE IF EXISTS my_dbfix_users');
        self::$pdo->exec('CREATE TABLE my_dbfix_users (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50), email VARCHAR(50),
            role VARCHAR(20) NOT NULL DEFAULT "user", meta JSON NULL)');
        self::$pdo->exec("INSERT INTO my_dbfix_users (name, email, role, meta) VALUES
            ('alice', 'a@x', 'user', '{\"color\":\"blue\",\"tags\":[\"x\",\"y\"]}'), ('bob', 'b@x', 'user', '{\"color\":\"red\",\"tags\":[]}'),
            ('root', 'r@x', 'admin', '{\"color\":\"green\",\"tags\":[]}'), ('a_b', 'ab@x', 'user', NULL), ('a%c', 'ac@x', 'user', NULL)");
        \Taphra\DataStore::flushConnections();
        $_GET = [];
        $_POST = [];
    }

    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
    }

    private function userCount(): int
    {
        return (int) self::$pdo->query('SELECT COUNT(*) FROM my_dbfix_users')->fetchColumn();
    }

    private function crud(callable $fn): mixed
    {
        set_error_handler(fn($no, $str) => str_contains($str, 'headers already sent') || str_contains($str, 'response code'), E_WARNING);
        $code = http_response_code();
        try {
            return $fn();
        } finally {
            http_response_code(is_int($code) ? $code : 200);
            restore_error_handler();
        }
    }

    // ── C4: CrudController::destroy('+1-id') used to delete every row ─────────

    public function testCrudDestroyWithExpressionIdDeletesNothing(): void
    {
        $c = new MyDbFixUserCrudController();
        foreach (['+1-id', '1||1', '1 OR 1=1'] as $id) {
            $out = json_decode($this->crud(fn() => $c->destroy($id)), true);
            $this->assertSame(404, $out['status'] ?? null, "destroy('$id')");
        }
        $this->assertSame(5, $this->userCount());

        $this->assertSame('', $this->crud(fn() => $c->destroy('2')));
        $this->assertSame(4, $this->userCount());
    }

    public function testArraySelectorDeleteIsBound(): void
    {
        // Bound, MySQL compares id = '+1-id' (cast to 1): one row at most, never all.
        (new MyDbFixUserDataStore())->delete(['id' => '+1-id']);
        $this->assertSame(4, $this->userCount());
        (new MyDbFixUserDataStore())->delete(['id' => '0 OR 1=1']);
        $this->assertSame(4, $this->userCount());
    }

    // ── C3 under NO_BACKSLASH_ESCAPES ────────────────────────────────────────

    public function testWhereValueIsSafeUnderNoBackslashEscapes(): void
    {
        $ds = new MyDbFixUserDataStore();
        $this->assertCount(0, MyDbFixUserDataStore::where('email', "x' OR 1=1 -- ")->get());
        $ds->connectionManager->getConnection()->getRawConnection()
           ->exec("SET SESSION sql_mode = CONCAT(@@sql_mode, ',NO_BACKSLASH_ESCAPES')");
        $this->assertCount(0, MyDbFixUserDataStore::where('email', "x' OR 1=1 -- ")->get());
        $this->assertCount(0, MyDbFixUserDataStore::where('email', "x\\' OR 1=1 -- ")->get());
        // toSql() literals come from PDO::quote(), which follows the session mode.
        $sql = MyDbFixUserDataStore::where('email', "x\\' OR 1=1 -- ")->toSql();
        $this->assertSame([], $ds->connectionManager->getConnection()->getRawConnection()->query($sql)->fetchAll());
    }

    // ── Re-audit: values inside CTE / sub-query / UNION bodies ──────────────

    public function testSubqueryValuesAreBoundUnderNoBackslashEscapes(): void
    {
        $conn = (new MyDbFixUserDataStore())->connectionManager->getConnection();
        $this->assertFalse((bool) $conn->getRawConnection()->getAttribute(\PDO::ATTR_EMULATE_PREPARES), 'real prepares on MySQL');
        $conn->execute("SET SESSION sql_mode = 'NO_BACKSLASH_ESCAPES'");

        // The audit's payload: a value in the CTE body, a placeholder after it.
        $b = chr(92) . "' ? ";
        $a = "OR 1=1) SELECT 1 AS id, name, email, role, meta FROM my_dbfix_users -- ";
        $q = (new \Taphra\SqlQuery($conn))
            ->with('t', (new \Taphra\SqlQuery($conn))->select('*')->from('my_dbfix_users')->where(['email' => $b]))
            ->select('*')->from('t')->where(['name' => $a]);
        $this->assertSame([], $q->fetch(true, false));

        $u = (new \Taphra\SqlQuery($conn))->select('name')->from('my_dbfix_users')->where(['email' => $b])
            ->union((new \Taphra\SqlQuery($conn))->select('name')->from('my_dbfix_users')->where(['name' => $a]));
        $this->assertSame([], $u->fetch(true, false));

        $s = (new \Taphra\SqlQuery($conn))->select('*')->from('my_dbfix_users')
            ->whereSubquery('id', 'IN', (new \Taphra\SqlQuery($conn))->select('id')->from('my_dbfix_users')->where(['email' => $b]))
            ->where(['name' => $a]);
        $this->assertSame([], $s->fetch(true, false));

        // And a legitimate sub-query still works.
        $ok = (new \Taphra\SqlQuery($conn))->with('t', (new \Taphra\SqlQuery($conn))->select('*')->from('my_dbfix_users')->where(['role' => 'admin']))
            ->select('name')->from('t')->fetch(true, false);
        $this->assertSame([['name' => 'root']], $ok);
    }

    public function testLimitAndRepeatedPlaceholdersWorkWithRealPrepares(): void
    {
        $conn = (new MyDbFixUserDataStore())->connectionManager->getConnection();
        $this->assertCount(2, $conn->query('SELECT id FROM my_dbfix_users ORDER BY id LIMIT ?', true, false, [2]));
        $this->assertCount(2, MyDbFixUserDataStore::where('role', 'user')->orderBy('id')->limit(2)->offset(1)->get());
        $this->assertSame(5, (new MyDbFixUserDataStore())->query()->count());
    }

    // ── L9 / JSON / CRUD index on MySQL ─────────────────────────────────────

    public function testSearchWildcardsAndJsonOnMysql(): void
    {
        foreach (['_' => ['a_b'], '%' => ['a%c'], '\\' => [], 'ali' => ['alice']] as $term => $expected) {
            $_GET = ['search' => $term];
            $rows = ListQuery::fromRequest()->searchable(['name'])->apply(new MyDbFixUserDataStore())->get();
            $this->assertSame($expected, array_column($rows->toArray(), 'name'), "search '$term'");
        }
        $this->assertSame(['alice'], array_column(MyDbFixUserDataStore::jsonPath('meta', 'color', '=', 'blue')->get()->toArray(), 'name'));
        $this->assertSame(['alice'], array_column(MyDbFixUserDataStore::jsonPath('meta', 'tags.1', '=', 'y')->get()->toArray(), 'name'));
        $this->assertSame(['alice'], array_column(MyDbFixUserDataStore::jsonContains('meta', 'tags', 'y')->get()->toArray(), 'name'));
        $this->assertCount(3, MyDbFixUserDataStore::jsonHas('meta', 'color')->get());
    }

    /** Final review: MariaDB read {"ROLE":"admin"} as the guarded column role. */
    public function testGuardedMatchesAnyCaseOnMysql(): void
    {
        (new MyDbFixGuardedUserDataStore())->save(['name' => 'mallory', 'email' => 'm@x', 'ROLE' => 'admin']);
        $this->assertSame('user', self::$pdo->query("SELECT role FROM my_dbfix_users WHERE name = 'mallory'")->fetchColumn());

        (new MyDbFixGuardedUserDataStore())->update(['id' => 1], ['name' => 'al', 'Role' => 'admin']);
        $this->assertSame('user', self::$pdo->query('SELECT role FROM my_dbfix_users WHERE id = 1')->fetchColumn());
        $this->assertSame('al', self::$pdo->query('SELECT name FROM my_dbfix_users WHERE id = 1')->fetchColumn());
    }

    public function testCrudIndexOnMysql(): void
    {
        $_GET = ['search' => 'a', 'sort' => 'name', 'dir' => 'desc', 'page' => '1e20'];
        $c = new MyDbFixUserCrudController();
        $c->search = ['name'];
        $c->sort = ['name'];
        $out = json_decode($this->crud(fn() => $c->index()), true);
        $this->assertSame(3, $out['meta']['total']);
        $this->assertArrayNotHasKey('items', $out['meta']);
        $_GET['page'] = '1';
        $out = json_decode($this->crud(fn() => $c->index()), true);
        // Collation decides how '_' and '%' sort; only the matches and the first row are fixed.
        $this->assertEqualsCanonicalizing(['alice', 'a_b', 'a%c'], array_column($out['data'], 'name'));
        $this->assertSame('alice', $out['data'][0]['name']);
    }
}

class MyDbFixUserDataStore extends \Taphra\DataStore
{
    public $connection = MysqlSecurityRegressionTest::CONN;
    public $objectName = 'my_dbfix_users';
    protected $fillable = ['name', 'email'];
}

class MyDbFixGuardedUserDataStore extends \Taphra\DataStore
{
    public $connection = MysqlSecurityRegressionTest::CONN;
    public $objectName = 'my_dbfix_users';
    protected $guarded = ['id', 'role'];
}

class MyDbFixUserResource extends \Taphra\ApiResource
{
    public function transform(array $row): array
    {
        return ['id' => isset($row['id']) ? (int) $row['id'] : null, 'name' => $row['name'] ?? null];
    }
}

class MyDbFixUserFormRequest extends \Taphra\FormRequest
{
    public function rules(): array { return ['name' => 'required', 'email' => 'required']; }
}

class MyDbFixUserCrudController extends \Taphra\CrudController
{
    public array $sort = [];
    public array $search = [];

    protected function datastoreClass(): string   { return MyDbFixUserDataStore::class; }
    protected function formRequestClass(): string { return MyDbFixUserFormRequest::class; }
    protected function resourceClass(): string    { return MyDbFixUserResource::class; }
    protected function sortable(): array          { return $this->sort; }
    protected function searchable(): array        { return $this->search; }
    protected function header(string $name, string $value): void {}
}
