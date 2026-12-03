<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Taphra\DatabaseConnection;
use Taphra\TableBlueprint;

/**
 * TableBlueprint::foreign() (#9): a foreign key declared inside create() is
 * written into the CREATE TABLE statement of each driver.
 */
#[Group('unit')]
class TableBlueprintForeignKeyTest extends TestCase
{
    /** The projects table of the examples: id, client_id and its foreign key. */
    private function projects(callable $foreign): TableBlueprint
    {
        $t = new TableBlueprint('projects');
        $t->id();
        $t->integer('client_id');
        $foreign($t);
        return $t;
    }

    public function testSqlite(): void
    {
        $t = $this->projects(fn (TableBlueprint $t) => $t->foreign('client_id', 'clients', 'id', 'cascade'));
        $this->assertSame(
            "CREATE TABLE \"projects\" (\n"
            . "  \"id\" INTEGER PRIMARY KEY AUTOINCREMENT,\n"
            . "  \"client_id\" INT NOT NULL,\n"
            . "  CONSTRAINT \"fk_projects_client_id\" FOREIGN KEY (\"client_id\") REFERENCES \"clients\" (\"id\") ON DELETE CASCADE ON UPDATE RESTRICT\n"
            . ")",
            $t->toCreateDDL(DatabaseConnection::CONNTYPE_SQLITE)
        );
    }

    public function testMysql(): void
    {
        $t = $this->projects(fn (TableBlueprint $t) => $t->foreign('client_id', 'clients', 'id', 'SET NULL', 'no  action'));
        $this->assertStringEndsWith(
            ",\n  CONSTRAINT `fk_projects_client_id` FOREIGN KEY (`client_id`) REFERENCES `clients` (`id`) ON DELETE SET NULL ON UPDATE NO ACTION\n)",
            $t->toCreateDDL(DatabaseConnection::CONNTYPE_MYSQL)
        );
    }

    public function testPostgres(): void
    {
        $t = $this->projects(fn (TableBlueprint $t) => $t->foreign('client_id', 'clients'));
        $this->assertStringEndsWith(
            ",\n  CONSTRAINT \"fk_projects_client_id\" FOREIGN KEY (\"client_id\") REFERENCES \"clients\" (\"id\") ON DELETE RESTRICT ON UPDATE RESTRICT\n)",
            $t->toCreateDDL(DatabaseConnection::CONNTYPE_POSTGRES)
        );
    }

    public function testSqlServerWritesRestrictAsNoAction(): void
    {
        $t = $this->projects(fn (TableBlueprint $t) => $t->foreign('client_id', 'clients'));
        $this->assertStringEndsWith(
            ",\n  CONSTRAINT [fk_projects_client_id] FOREIGN KEY ([client_id]) REFERENCES [clients] ([id]) ON DELETE NO ACTION ON UPDATE NO ACTION\n)",
            $t->toCreateDDL(DatabaseConnection::CONNTYPE_MSSQL)
        );
        $t = $this->projects(fn (TableBlueprint $t) => $t->foreign('client_id', 'clients', 'id', 'CASCADE', 'SET DEFAULT'));
        $this->assertStringContainsString('ON DELETE CASCADE ON UPDATE SET DEFAULT', $t->toCreateDDL(DatabaseConnection::CONNTYPE_MSSQL));
    }

    public function testMysqlRefusesSetDefault(): void
    {
        foreach ([['SET DEFAULT', 'RESTRICT'], ['CASCADE', 'set default']] as [$onDelete, $onUpdate]) {
            $t = $this->projects(fn (TableBlueprint $t) => $t->foreign('client_id', 'clients', 'id', $onDelete, $onUpdate));
            try {
                $t->toCreateDDL(DatabaseConnection::CONNTYPE_MYSQL);
                $this->fail('MySQL rejects SET DEFAULT');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('MySQL does not accept SET DEFAULT', $e->getMessage());
                $this->assertStringContainsString('fk_projects_client_id on projects', $e->getMessage());
            }
            // The other drivers accept it.
            foreach ([DatabaseConnection::CONNTYPE_SQLITE, DatabaseConnection::CONNTYPE_POSTGRES, DatabaseConnection::CONNTYPE_MSSQL] as $typeId) {
                $this->assertStringContainsString('SET DEFAULT', $t->toCreateDDL($typeId));
            }
        }
    }

    public function testCompositeKeyAndAName(): void
    {
        $t = new TableBlueprint('grants');
        $t->integer('org_id');
        $t->integer('user_id');
        $t->foreign(['org_id', 'user_id'], 'members', ['org_id', 'user_id'], 'CASCADE', 'CASCADE', 'grants_member');
        $t->foreign('org_id', 'orgs');
        $ddl = $t->toCreateDDL(DatabaseConnection::CONNTYPE_POSTGRES);
        $this->assertStringContainsString(
            'CONSTRAINT "grants_member" FOREIGN KEY ("org_id", "user_id") REFERENCES "members" ("org_id", "user_id") ON DELETE CASCADE ON UPDATE CASCADE,',
            $ddl
        );
        $this->assertStringContainsString('CONSTRAINT "fk_grants_org_id" FOREIGN KEY ("org_id") REFERENCES "orgs" ("id")', $ddl);
        $this->assertCount(2, $t->getForeignKeys());
    }

    public function testALongDefaultNameIsShortened(): void
    {
        $t = new TableBlueprint('project_assignment_history_entries');
        $t->integer('responsible_team_member_id');
        $t->foreign('responsible_team_member_id', 'team_members');
        $full = 'fk_project_assignment_history_entries_responsible_team_member_id';
        $name = $t->getForeignKeys()[0]['name'];
        $this->assertSame(63, strlen($name));
        $this->assertSame(substr($full, 0, 54) . '_' . substr(md5($full), 0, 8), $name);

        $t->foreign('responsible_team_member_id', 'team_members', 'id', 'RESTRICT', 'RESTRICT', $full . '_given');
        $this->assertSame($full . '_given', $t->getForeignKeys()[1]['name'], 'a name you give is used as it is');
    }

    public function testShorteningKeepsAUtf8NameValid(): void
    {
        $table = 'a' . str_repeat('界', 19);   // 58 bytes of valid UTF-8
        $t = new TableBlueprint($table);
        $t->integer('pid');
        $t->foreign('pid', 'parents');
        $name = $t->getForeignKeys()[0]['name'];
        $full = 'fk_' . $table . '_pid';
        $this->assertLessThanOrEqual(63, strlen($name));
        $this->assertTrue(mb_check_encoding($name, 'UTF-8'), 'the name is valid UTF-8');
        $this->assertTrue(mb_check_encoding($t->toCreateDDL(DatabaseConnection::CONNTYPE_POSTGRES), 'UTF-8'), 'so is the DDL');
        $this->assertStringStartsWith('fk_a' . str_repeat('界', 16), $name);
        $this->assertStringEndsWith('_' . substr(md5($full), 0, 8), $name);

        $again = new TableBlueprint($table);
        $again->foreign('pid', 'parents');
        $this->assertSame($name, $again->getForeignKeys()[0]['name'], 'the same name every time');
    }

    public function testNamesAreQuoted(): void
    {
        $t = new TableBlueprint('a"b');
        $t->integer('c"d');
        $t->foreign('c"d', 'e"f', 'g"h');
        $this->assertStringContainsString(
            'CONSTRAINT "fk_a""b_c""d" FOREIGN KEY ("c""d") REFERENCES "e""f" ("g""h")',
            $t->toCreateDDL(DatabaseConnection::CONNTYPE_SQLITE)
        );
    }

    public function testMistakesAreRefused(): void
    {
        $cases = [
            'an unknown action'    => fn (TableBlueprint $t) => $t->foreign('client_id', 'clients', 'id', 'DELETE'),
            'SQL in an action'     => fn (TableBlueprint $t) => $t->foreign('client_id', 'clients', 'id', 'CASCADE; DROP TABLE x'),
            'no column'            => fn (TableBlueprint $t) => $t->foreign([], 'clients'),
            'no table'             => fn (TableBlueprint $t) => $t->foreign('client_id', ''),
            'lists of two lengths' => fn (TableBlueprint $t) => $t->foreign(['a', 'b'], 'clients', 'id'),
        ];
        foreach ($cases as $case => $call) {
            try {
                $call(new TableBlueprint('projects'));
                $this->fail("refused: {$case}");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('foreign()', $e->getMessage(), $case);
            }
        }
    }

    public function testForeignKeysBelongToCreateOnly(): void
    {
        $t = new TableBlueprint('projects');
        $t->integer('client_id');
        $t->foreign('client_id', 'clients');
        foreach (['toAlterAddDDL', 'toAlterModifyDDL'] as $method) {
            try {
                $t->{$method}(DatabaseConnection::CONNTYPE_MYSQL);
                $this->fail($method . ' must not drop the foreign key');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('addForeignKey()', $e->getMessage());
            }
        }
    }
}
