<?php

require_once __DIR__ . '/PgTestCase.php';

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Taphra\TableBlueprint;

/**
 * A foreign key declared inside create() with TableBlueprint::foreign() (#9)
 * on a real PostgreSQL server: the constraint exists and is enforced.
 */
#[Group('pg')]
#[RequiresPhpExtension('pdo_pgsql')]
class PgForeignKeyTest extends PgTestCase
{
    /** Create pg_fk_clients and pg_fk_projects (client_id → clients.id, ON DELETE CASCADE). */
    protected function setUp(): void
    {
        self::$pdo->exec('DROP TABLE IF EXISTS pg_fk_projects');
        self::$pdo->exec('DROP TABLE IF EXISTS pg_fk_clients');
        self::$schema->create('pg_fk_clients', function (TableBlueprint $t) {
            $t->id();
            $t->string('name');
        });
        self::$schema->create('pg_fk_projects', function (TableBlueprint $t) {
            $t->id();
            $t->integer('client_id');
            $t->foreign('client_id', 'pg_fk_clients', 'id', 'CASCADE');
        });
        self::$pdo->exec("INSERT INTO pg_fk_clients (id, name) VALUES (1, 'Ada')");
        self::$pdo->exec('INSERT INTO pg_fk_projects (client_id) VALUES (1)');
    }

    /** Drop the tables. */
    public static function tearDownAfterClass(): void
    {
        if (isset(self::$pdo)) {
            self::$pdo->exec('DROP TABLE IF EXISTS pg_fk_projects');
            self::$pdo->exec('DROP TABLE IF EXISTS pg_fk_clients');
        }
    }

    public function testTheConstraintIsCreatedWithItsName(): void
    {
        $row = self::$pdo->query("SELECT confdeltype, confupdtype FROM pg_constraint WHERE conname = 'fk_pg_fk_projects_client_id'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(['confdeltype' => 'c', 'confupdtype' => 'r'], $row, 'CASCADE on delete, RESTRICT on update');
    }

    public function testAMissingParentIsRefused(): void
    {
        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('violates foreign key constraint');
        self::$pdo->exec('INSERT INTO pg_fk_projects (client_id) VALUES (99)');
    }

    public function testDeletingTheParentCascades(): void
    {
        self::$pdo->exec('DELETE FROM pg_fk_clients WHERE id = 1');
        $this->assertSame(0, (int) self::$pdo->query('SELECT COUNT(*) FROM pg_fk_projects')->fetchColumn());
    }
}
