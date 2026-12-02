<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Taphra\Db\DbException;
use Taphra\SchemaBuilder;
use Taphra\SqlDatabaseConnection;
use Taphra\TableBlueprint;

/**
 * Foreign keys on SQLite (#9): declared inside create() with foreign(), on a
 * real SQLite database. SQLite enforces them only on a connection that turns
 * them on; Taphra leaves them off unless the connection's extra settings say
 * `pragma.foreign_keys: ON`. addForeignKey() still refuses, pointing to foreign().
 */
#[Group('integration')]
#[RequiresPhpExtension('pdo_sqlite')]
class SqliteForeignKeyTest extends TestCase
{
    /** An in-memory database with clients and projects (client_id → clients.id, ON DELETE CASCADE). */
    private function database(array $extra): SqlDatabaseConnection
    {
        $conn   = new SqlDatabaseConnection('sqlite', '', '', ':memory:', 'utf8', '', '', '', false, $extra);
        $schema = new SchemaBuilder($conn);
        $schema->create('clients', function (TableBlueprint $t) {
            $t->id();
            $t->string('name');
        });
        $schema->create('projects', function (TableBlueprint $t) {
            $t->id();
            $t->integer('client_id');
            $t->string('title');
            $t->foreign('client_id', 'clients', 'id', 'CASCADE');
        });
        $conn->execute("INSERT INTO clients (id, name) VALUES (1, 'Ada')");
        $conn->execute("INSERT INTO projects (client_id, title) VALUES (1, 'Engine')");
        return $conn;
    }

    /** One value of a single-row query. */
    private function value(SqlDatabaseConnection $conn, string $sql): mixed
    {
        $row = $conn->query($sql, false, false);
        return is_array($row) ? reset($row) : null;
    }

    public function testTheForeignKeyIsPartOfTheTable(): void
    {
        $conn = $this->database([]);
        $fks  = $conn->query('PRAGMA foreign_key_list(projects)', true, false);
        $this->assertCount(1, $fks);
        $this->assertSame(['clients', 'client_id', 'id', 'CASCADE', 'RESTRICT'], [$fks[0]['table'], $fks[0]['from'], $fks[0]['to'], $fks[0]['on_delete'], $fks[0]['on_update']]);
    }

    public function testWithForeignKeysOnSqliteEnforcesThem(): void
    {
        $conn = $this->database(['pragma.foreign_keys' => 'ON']);
        $this->assertSame(1, (int) $this->value($conn, 'PRAGMA foreign_keys'));

        try {
            $conn->execute("INSERT INTO projects (client_id, title) VALUES (99, 'Orphan')");
            $this->fail('a project of a missing client must be refused');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('FOREIGN KEY constraint failed', $e->getMessage());
        }

        $conn->execute('DELETE FROM clients WHERE id = 1');
        $this->assertSame(0, (int) $this->value($conn, 'SELECT COUNT(*) FROM projects'), 'ON DELETE CASCADE');
    }

    public function testTaphraLeavesSqlitesDefaultOff(): void
    {
        $conn = $this->database([]);
        $this->assertSame(0, (int) $this->value($conn, 'PRAGMA foreign_keys'));
        $conn->execute("INSERT INTO projects (client_id, title) VALUES (99, 'Orphan')");
        $this->assertSame(2, (int) $this->value($conn, 'SELECT COUNT(*) FROM projects'));
    }

    public function testPragmaValues(): void
    {
        $conn = new SqlDatabaseConnection('sqlite', '', '', ':memory:', 'utf8', '', '', '', false, ['pragma.foreign_keys' => true]);
        $this->assertSame(1, (int) $this->value($conn, 'PRAGMA foreign_keys'));

        foreach ([['pragma.foreign_keys' => 'ON; DROP TABLE x'], ['pragma.foreign keys' => 'ON'], ['pragma.foreign_keys' => ['ON']]] as $extra) {
            try {
                new SqlDatabaseConnection('sqlite', '', '', ':memory:', 'utf8', '', '', '', false, $extra);
                $this->fail('refused: ' . json_encode($extra));
            } catch (DbException $e) {
                $this->assertStringContainsString('pragma.', $e->getMessage());
            }
        }
    }

    public function testAddForeignKeyPointsToForeign(): void
    {
        $conn = $this->database([]);
        try {
            (new SchemaBuilder($conn))->addForeignKey('projects', 'client_id', 'clients');
            $this->fail('SQLite cannot add a foreign key to an existing table');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('SQLite does not support adding foreign keys via ALTER TABLE', $e->getMessage());
            $this->assertStringContainsString("\$t->foreign('client_id', 'clients', 'id') inside create()", $e->getMessage());
        }
    }
}
