<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Regression test: SchemaBuilder::addForeignKey() on SQL Server sent its
 * default action RESTRICT, which SQL Server does not accept (its actions are
 * NO ACTION, CASCADE, SET NULL and SET DEFAULT), so the call failed unless
 * both actions were given. RESTRICT is now sent as NO ACTION there (#9).
 */
#[Group('unit')]
class SchemaBuilderForeignKeyFixTest extends TestCase
{
    public function testAddForeignKeyOnSqlServerSendsNoActionForRestrict(): void
    {
        $conn = new class extends \Taphra\SqlDatabaseConnection {
            /** @var list<string> */
            public array $sent = [];
            public function getTypeId() { return \Taphra\DatabaseConnection::CONNTYPE_MSSQL; }
            public function execute($sql, array $params = []) { $this->sent[] = $sql; return true; }
        };
        $schema = new \Taphra\SchemaBuilder($conn);
        $schema->addForeignKey('projects', 'client_id', 'clients');
        $schema->addForeignKey('tasks', 'project_id', 'projects', 'id', 'CASCADE', 'restrict');
        $this->assertSame([
            'ALTER TABLE [projects] ADD CONSTRAINT [fk_projects_client_id] FOREIGN KEY ([client_id]) REFERENCES [clients] ([id]) ON DELETE NO ACTION ON UPDATE NO ACTION',
            'ALTER TABLE [tasks] ADD CONSTRAINT [fk_tasks_project_id] FOREIGN KEY ([project_id]) REFERENCES [projects] ([id]) ON DELETE CASCADE ON UPDATE NO ACTION',
        ], $conn->sent);
    }
}
