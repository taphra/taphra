<?php

use PHPUnit\Framework\TestCase;
use Taphra\DatabaseConnection;
use Taphra\TableBlueprint;

/**
 * Regression tests for TableBlueprint: the inline MySQL index name is quoted
 * like every other identifier.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
class TableBlueprintFixTest extends TestCase
{
    public function testInlineMysqlIndexNameIsQuoted(): void
    {
        $bp = new TableBlueprint('posts');
        $bp->string('status')->index();

        $ddl = $bp->toCreateDDL(DatabaseConnection::CONNTYPE_MYSQL);

        $this->assertStringContainsString('INDEX `idx_status` (`status`)', $ddl);
    }

    public function testIndexNameWithAQuoteCharacterStaysOneIdentifier(): void
    {
        $bp = new TableBlueprint('posts');
        $bp->string('odd`name')->index();

        $ddl = $bp->toCreateDDL(DatabaseConnection::CONNTYPE_MYSQL);

        $this->assertStringContainsString('INDEX `idx_odd``name` (`odd``name`)', $ddl);
    }

    public function testModifyOnSqliteThrowsInvalidArgumentException(): void
    {
        $bp = new TableBlueprint('posts');
        $bp->string('status');

        $this->expectException(\InvalidArgumentException::class);
        $bp->toAlterModifyDDL(DatabaseConnection::CONNTYPE_SQLITE);
    }
}
