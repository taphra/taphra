<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Taphra\SchemaBuilder;
use Taphra\SqlDatabaseConnection;
use Taphra\TableBlueprint;

/**
 * A foreign key declared inside create() with TableBlueprint::foreign() (#9)
 * on a real MySQL or MariaDB server: the constraint exists and is enforced.
 *
 * Skipped unless TAPHRA_MYSQL_HOST is set (see MysqlSecurityRegressionTest).
 */
#[Group('mysql')]
#[RequiresPhpExtension('pdo_mysql')]
class MysqlForeignKeyTest extends TestCase
{
    private static SqlDatabaseConnection $conn;
    private static \PDO $pdo;

    /** Connect to the server, waiting up to 30 seconds for it to start. */
    public static function setUpBeforeClass(): void
    {
        if (!extension_loaded('pdo_mysql') || getenv('TAPHRA_MYSQL_HOST') === false) {
            self::markTestSkipped('Set TAPHRA_MYSQL_HOST/PORT/DB/USER/PASSWORD to run the mysql suite.');
        }
        for ($i = 0; $i < 30; $i++) {
            try {
                self::$conn = new SqlDatabaseConnection(
                    'mysql', getenv('TAPHRA_MYSQL_HOST'), (int) (getenv('TAPHRA_MYSQL_PORT') ?: 3306),
                    getenv('TAPHRA_MYSQL_DB') ?: 'taphra_test', 'utf8mb4',
                    getenv('TAPHRA_MYSQL_USER') ?: 'root', getenv('TAPHRA_MYSQL_PASSWORD') ?: '', '', false
                );
                break;
            } catch (\Throwable $e) {
                if ($i === 29) {
                    throw $e;
                }
                sleep(1);
            }
        }
        self::$pdo = self::$conn->getRawConnection();
        self::$pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    }

    /** Create my_fk_clients and my_fk_projects (client_id → clients.id, ON DELETE CASCADE). */
    protected function setUp(): void
    {
        self::$pdo->exec('DROP TABLE IF EXISTS my_fk_projects');
        self::$pdo->exec('DROP TABLE IF EXISTS my_fk_clients');
        $schema = new SchemaBuilder(self::$conn);
        $schema->create('my_fk_clients', function (TableBlueprint $t) {
            $t->id();
            $t->string('name');
        });
        $schema->create('my_fk_projects', function (TableBlueprint $t) {
            $t->id();
            $t->integer('client_id');
            $t->foreign('client_id', 'my_fk_clients', 'id', 'CASCADE');
        });
        self::$pdo->exec("INSERT INTO my_fk_clients (id, name) VALUES (1, 'Ada')");
        self::$pdo->exec('INSERT INTO my_fk_projects (client_id) VALUES (1)');
    }

    /** Drop the tables. */
    public static function tearDownAfterClass(): void
    {
        if (isset(self::$pdo)) {
            self::$pdo->exec('DROP TABLE IF EXISTS my_fk_projects');
            self::$pdo->exec('DROP TABLE IF EXISTS my_fk_clients');
        }
    }

    public function testTheConstraintIsCreatedWithItsName(): void
    {
        $row = self::$pdo->query("SELECT DELETE_RULE, UPDATE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_my_fk_projects_client_id'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(['DELETE_RULE' => 'CASCADE', 'UPDATE_RULE' => 'RESTRICT'], $row);
    }

    public function testAMissingParentIsRefused(): void
    {
        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('foreign key constraint fails');
        self::$pdo->exec('INSERT INTO my_fk_projects (client_id) VALUES (99)');
    }

    public function testDeletingTheParentCascades(): void
    {
        self::$pdo->exec('DELETE FROM my_fk_clients WHERE id = 1');
        $this->assertSame(0, (int) self::$pdo->query('SELECT COUNT(*) FROM my_fk_projects')->fetchColumn());
    }
}
