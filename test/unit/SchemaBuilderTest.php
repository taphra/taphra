<?php

use PHPUnit\Framework\TestCase;
use Taphra\TableBlueprint;
use Taphra\ColumnDefinition;
use Taphra\SchemaBuilder;
use Taphra\DatabaseConnection;
use Taphra\SqlDatabaseConnection;

/**
 * Unit tests for SchemaBuilder, TableBlueprint, and ColumnDefinition.
 *
 * Tests exercise DDL generation for all four drivers without requiring a live
 * database connection. SchemaBuilder tests use an anonymous stub connection
 * that records execute() calls.
 */
class SchemaBuilderTest extends TestCase
{
    // ── Constants ─────────────────────────────────────────────────────────────

    const MYSQL   = DatabaseConnection::CONNTYPE_MYSQL;
    const PG      = DatabaseConnection::CONNTYPE_POSTGRES;
    const MSSQL   = DatabaseConnection::CONNTYPE_MSSQL;
    const SQLITE  = DatabaseConnection::CONNTYPE_SQLITE;

    // ── Stub connection ───────────────────────────────────────────────────────

    /**
     * Return a [SchemaBuilder, $conn] pair.
     * $conn->log records every SQL string passed to execute().
     */
    private function schema(int $typeId): array
    {
        $conn = new class($typeId) extends SqlDatabaseConnection {
            public int $tid;
            public array $log = [];
            public function __construct(int $tid) { $this->tid = $tid; }
            public function getTypeId(): int { return $this->tid; }
            public function execute($sql, $params = null) { $this->log[] = $sql; return true; }
            public function getSchema($table): array { return []; }
        };
        return [new SchemaBuilder($conn), $conn];
    }

    // ── tsvector + generated columns ─────────────────────────────────────────

    public function testTsvectorTypePerDriver(): void
    {
        $col = new ColumnDefinition('search', 'TSVECTOR');
        $this->assertStringContainsString('"search" TSVECTOR', $col->toSQL(self::PG));
        $this->assertStringContainsString('TEXT', $col->toSQL(self::SQLITE));
        $this->assertStringContainsString('TEXT', $col->toSQL(self::MYSQL));
        $this->assertStringContainsString('NVARCHAR(MAX)', $col->toSQL(self::MSSQL));
    }

    public function testGeneratedColumnRendering(): void
    {
        $expr = "to_tsvector('english', coalesce(title,''))";
        $col  = (new ColumnDefinition('search', 'TSVECTOR'))->generatedAs($expr);
        $this->assertSame("\"search\" TSVECTOR GENERATED ALWAYS AS ({$expr}) STORED", $col->toSQL(self::PG));
        $this->assertSame("`search` TEXT GENERATED ALWAYS AS ({$expr}) STORED", $col->toSQL(self::MYSQL));
        $this->assertSame("\"search\" TEXT GENERATED ALWAYS AS ({$expr}) STORED", $col->toSQL(self::SQLITE));
        $this->assertSame("[search] AS ({$expr}) PERSISTED", $col->toSQL(self::MSSQL));
        $this->assertTrue($col->isGenerated());
    }

    public function testGeneratedColumnNeverEmitsNullabilityOrDefault(): void
    {
        $col = (new ColumnDefinition('s', 'TEXT'))->generatedAs('upper(name)')->nullable()->default('x');
        $sql = $col->toSQL(self::PG);
        $this->assertStringNotContainsString('NULL', $sql);
        $this->assertStringNotContainsString('DEFAULT', $sql);
    }

    public function testModifyGeneratedColumnThrows(): void
    {
        [$schema] = $this->schema(self::PG);
        $this->expectException(\InvalidArgumentException::class);
        $schema->modifyColumn('posts', fn($t) => $t->tsvector('search')->generatedAs('to_tsvector(title)'));
    }

    public function testBlueprintTsvectorHelperAndCreateTable(): void
    {
        [$schema, $conn] = $this->schema(self::PG);
        $schema->create('posts', function (TableBlueprint $t) {
            $t->id();
            $t->string('title');
            $t->tsvector('search')->generatedAs("to_tsvector('english', title)");
        });
        $this->assertStringContainsString('"search" TSVECTOR GENERATED ALWAYS AS (to_tsvector(\'english\', title)) STORED', $conn->log[0]);
    }

    // ── Indexes: partial, GIN/opclass, extensions ────────────────────────────

    public function testPartialUniqueIndexPostgres(): void
    {
        [$schema, $conn] = $this->schema(self::PG);
        $schema->addIndex('users', 'email', 'uq_users_email_live', true, 'deleted_at IS NULL');
        $this->assertSame('CREATE UNIQUE INDEX IF NOT EXISTS "uq_users_email_live" ON "users" ("email") WHERE deleted_at IS NULL', $conn->log[0]);
    }

    public function testPartialIndexThrowsOnMysql(): void
    {
        [$schema] = $this->schema(self::MYSQL);
        $this->expectException(\Taphra\Db\DbException::class);
        $schema->addIndex('users', 'email', null, true, 'deleted_at IS NULL');
    }

    public function testGinIndexWithOpclassPostgres(): void
    {
        [$schema, $conn] = $this->schema(self::PG);
        $schema->ginIndex('posts', 'search');
        $schema->ginIndex('posts', 'title', null, 'gin_trgm_ops');
        $this->assertSame('CREATE INDEX IF NOT EXISTS "idx_posts_search_gin" ON "posts" USING gin ("search")', $conn->log[0]);
        $this->assertSame('CREATE INDEX IF NOT EXISTS "idx_posts_title_gin" ON "posts" USING gin ("title" gin_trgm_ops)', $conn->log[1]);
    }

    public function testGinIndexDegradesToPlainIndexElsewhere(): void
    {
        [$schema, $conn] = $this->schema(self::SQLITE);
        $schema->ginIndex('posts', 'title', null, 'gin_trgm_ops');
        $this->assertSame('CREATE INDEX IF NOT EXISTS "idx_posts_title_gin" ON "posts" ("title")', $conn->log[0]);
    }

    public function testCreateExtensionPostgresOnlyAndNoOpElsewhere(): void
    {
        [$schema, $conn] = $this->schema(self::PG);
        $schema->createExtension('pg_trgm');
        $this->assertSame('CREATE EXTENSION IF NOT EXISTS "pg_trgm"', $conn->log[0]);

        [$schema, $conn] = $this->schema(self::MYSQL);
        $schema->createExtension('pg_trgm');
        $this->assertSame([], $conn->log);
    }

    // ── Defaults ─────────────────────────────────────────────────────────────

    public function testBooleanDefaultRendersTrueFalseOnPostgresAndIntegersElsewhere(): void
    {
        $col = (new ColumnDefinition('active', 'BOOLEAN'))->default(true);
        $this->assertStringContainsString('DEFAULT TRUE', $col->toSQL(self::PG));
        $this->assertStringContainsString('DEFAULT 1', $col->toSQL(self::MYSQL));
        $this->assertStringContainsString('DEFAULT 1', $col->toSQL(self::SQLITE));
        $this->assertStringContainsString('DEFAULT 1', $col->toSQL(self::MSSQL));

        $off = (new ColumnDefinition('active', 'BOOLEAN'))->default(false);
        $this->assertStringContainsString('DEFAULT FALSE', $off->toSQL(self::PG));
        $this->assertSame('FALSE', $off->getDefaultSQL(self::PG));
    }

    // ── ColumnDefinition — new types ─────────────────────────────────────────

    public function testEnumMysql(): void
    {
        $col = new ColumnDefinition('status', 'ENUM', ['values' => ['active', 'inactive']]);
        $sql = $col->toSQL(self::MYSQL);
        $this->assertStringContainsString("ENUM('active', 'inactive')", $sql);
    }

    public function testEnumPostgresDegradestoText(): void
    {
        $col = new ColumnDefinition('status', 'ENUM', ['values' => ['a', 'b']]);
        $this->assertStringContainsString('TEXT', $col->toSQL(self::PG));
    }

    public function testEnumMssqlDegradestoNvarchar(): void
    {
        $col = new ColumnDefinition('status', 'ENUM', ['values' => ['a', 'b']]);
        $this->assertStringContainsString('NVARCHAR', $col->toSQL(self::MSSQL));
    }

    public function testUuidMysql(): void
    {
        $col = new ColumnDefinition('id', 'UUID');
        $this->assertStringContainsString('CHAR(36)', $col->toSQL(self::MYSQL));
    }

    public function testUuidPostgres(): void
    {
        $col = new ColumnDefinition('id', 'UUID');
        $this->assertStringContainsString('UUID', $col->toSQL(self::PG));
    }

    public function testUuidMssql(): void
    {
        $col = new ColumnDefinition('id', 'UUID');
        $this->assertStringContainsString('UNIQUEIDENTIFIER', $col->toSQL(self::MSSQL));
    }

    public function testUuidSqlite(): void
    {
        $col = new ColumnDefinition('id', 'UUID');
        $this->assertStringContainsString('TEXT', $col->toSQL(self::SQLITE));
    }

    public function testCharMysql(): void
    {
        $col = new ColumnDefinition('code', 'CHAR', ['length' => 3]);
        $this->assertStringContainsString('CHAR(3)', $col->toSQL(self::MYSQL));
    }

    public function testCharMssqlUsesNchar(): void
    {
        $col = new ColumnDefinition('code', 'CHAR', ['length' => 3]);
        $this->assertStringContainsString('NCHAR(3)', $col->toSQL(self::MSSQL));
    }

    public function testTinyIntegerMysql(): void
    {
        $col = new ColumnDefinition('flag', 'TINYINT');
        $this->assertStringContainsString('TINYINT', $col->toSQL(self::MYSQL));
    }

    public function testTinyIntegerPostgresUsesSmallint(): void
    {
        $col = new ColumnDefinition('flag', 'TINYINT');
        $this->assertStringContainsString('SMALLINT', $col->toSQL(self::PG));
    }

    public function testMediumTextMysql(): void
    {
        $col = new ColumnDefinition('body', 'MEDIUMTEXT');
        $this->assertStringContainsString('MEDIUMTEXT', $col->toSQL(self::MYSQL));
    }

    public function testMediumTextPostgresDegradestoText(): void
    {
        $col = new ColumnDefinition('body', 'MEDIUMTEXT');
        $this->assertStringContainsString('TEXT', $col->toSQL(self::PG));
    }

    public function testLongTextMysql(): void
    {
        $col = new ColumnDefinition('body', 'LONGTEXT');
        $this->assertStringContainsString('LONGTEXT', $col->toSQL(self::MYSQL));
    }

    public function testLongTextMssqlUsesNvarcharMax(): void
    {
        $col = new ColumnDefinition('body', 'LONGTEXT');
        $this->assertStringContainsString('NVARCHAR(MAX)', $col->toSQL(self::MSSQL));
    }

    public function testTimestampMysql(): void
    {
        $col = new ColumnDefinition('ts', 'TIMESTAMP');
        $this->assertStringContainsString('TIMESTAMP', $col->toSQL(self::MYSQL));
    }

    public function testTimestampPostgresUsesTz(): void
    {
        $col = new ColumnDefinition('ts', 'TIMESTAMP');
        $this->assertStringContainsString('TIMESTAMPTZ', $col->toSQL(self::PG));
    }

    public function testTimestampMssqlUsesDatetime2(): void
    {
        $col = new ColumnDefinition('ts', 'TIMESTAMP');
        $this->assertStringContainsString('DATETIME2', $col->toSQL(self::MSSQL));
    }

    public function testTimestampSqliteDegradestoText(): void
    {
        $col = new ColumnDefinition('ts', 'TIMESTAMP');
        $this->assertStringContainsString('TEXT', $col->toSQL(self::SQLITE));
    }

    public function testTimeMysql(): void
    {
        $col = new ColumnDefinition('duration', 'TIME');
        $this->assertStringContainsString('TIME', $col->toSQL(self::MYSQL));
    }

    public function testTimeSqliteDegradestoText(): void
    {
        $col = new ColumnDefinition('duration', 'TIME');
        $this->assertStringContainsString('TEXT', $col->toSQL(self::SQLITE));
    }

    public function testJsonbPostgres(): void
    {
        $col = new ColumnDefinition('meta', 'JSONB');
        $this->assertStringContainsString('JSONB', $col->toSQL(self::PG));
    }

    public function testJsonbMysqlDegradestoJson(): void
    {
        $col = new ColumnDefinition('meta', 'JSONB');
        $this->assertStringContainsString('JSON', $col->toSQL(self::MYSQL));
    }

    public function testDoublePostgresUsesDoublePrecision(): void
    {
        $col = new ColumnDefinition('score', 'DOUBLE');
        $this->assertStringContainsString('DOUBLE PRECISION', $col->toSQL(self::PG));
    }

    public function testDoubleSqliteUsesReal(): void
    {
        $col = new ColumnDefinition('score', 'DOUBLE');
        $this->assertStringContainsString('REAL', $col->toSQL(self::SQLITE));
    }

    // ── ColumnDefinition — unsigned modifier ─────────────────────────────────

    public function testUnsignedMysqlAppendsKeyword(): void
    {
        $col = (new ColumnDefinition('age', 'INTEGER'))->unsigned();
        $sql = $col->toSQL(self::MYSQL);
        $this->assertStringContainsString('UNSIGNED', $sql);
        // Ensure order: type UNSIGNED NOT NULL
        $this->assertMatchesRegularExpression('/INT UNSIGNED NOT NULL/', $sql);
    }

    public function testUnsignedIgnoredOnPostgres(): void
    {
        $col = (new ColumnDefinition('age', 'INTEGER'))->unsigned();
        $this->assertStringNotContainsString('UNSIGNED', $col->toSQL(self::PG));
    }

    public function testUnsignedIgnoredOnMssql(): void
    {
        $col = (new ColumnDefinition('age', 'INTEGER'))->unsigned();
        $this->assertStringNotContainsString('UNSIGNED', $col->toSQL(self::MSSQL));
    }

    // ── ColumnDefinition — comment modifier ──────────────────────────────────

    public function testCommentMysqlInline(): void
    {
        $col = (new ColumnDefinition('name', 'VARCHAR', ['length' => 255]))->comment('User full name');
        $sql = $col->toSQL(self::MYSQL);
        $this->assertStringContainsString("COMMENT 'User full name'", $sql);
    }

    public function testCommentIgnoredOnPostgres(): void
    {
        $col = (new ColumnDefinition('name', 'VARCHAR', ['length' => 255]))->comment('User full name');
        $this->assertStringNotContainsString('COMMENT', $col->toSQL(self::PG));
    }

    public function testCommentSingleQuoteEscaped(): void
    {
        $col = (new ColumnDefinition('note', 'TEXT'))->comment("It's a note");
        $sql = $col->toSQL(self::MYSQL);
        $this->assertStringContainsString("COMMENT 'It''s a note'", $sql);
    }

    // ── ColumnDefinition — getters for modifyColumn ──────────────────────────

    public function testGettersReflectModifiers(): void
    {
        $col = (new ColumnDefinition('x', 'INTEGER'))->nullable()->default(42);
        $this->assertTrue($col->isNullable());
        $this->assertTrue($col->hasDefaultValue());
        $this->assertSame(42, $col->getDefaultValue());
        $this->assertSame('42', $col->getDefaultSQL());
    }

    public function testToTypeSQLReturnsTypeOnly(): void
    {
        $col = (new ColumnDefinition('age', 'INTEGER'))->nullable()->default(0);
        $this->assertSame('INT', $col->toTypeSQL(self::MYSQL));
        $this->assertSame('INTEGER', $col->toTypeSQL(self::PG));
    }

    // ── TableBlueprint — new column methods ──────────────────────────────────

    public function testBlueprintEnumInCreateDDL(): void
    {
        $bp = new TableBlueprint('items');
        $bp->id();
        $bp->enum('status', ['draft', 'published']);
        $ddl = $bp->toCreateDDL(self::MYSQL);
        $this->assertStringContainsString("ENUM('draft', 'published')", $ddl);
    }

    public function testBlueprintUuidInCreateDDL(): void
    {
        $bp = new TableBlueprint('sessions');
        $bp->uuid('id')->primary();
        $ddl = $bp->toCreateDDL(self::PG);
        $this->assertStringContainsString('UUID', $ddl);
    }

    public function testBlueprintTimestampInCreateDDL(): void
    {
        $bp = new TableBlueprint('events');
        $bp->timestamp('occurred_at');
        $this->assertStringContainsString('TIMESTAMPTZ', $bp->toCreateDDL(self::PG));
        $this->assertStringContainsString('TIMESTAMP', $bp->toCreateDDL(self::MYSQL));
        $this->assertStringContainsString('DATETIME2', $bp->toCreateDDL(self::MSSQL));
    }

    public function testBlueprintDoubleMethod(): void
    {
        $bp = new TableBlueprint('metrics');
        $bp->double('score');
        $this->assertStringContainsString('DOUBLE PRECISION', $bp->toCreateDDL(self::PG));
        $this->assertStringContainsString('DOUBLE', $bp->toCreateDDL(self::MYSQL));
    }

    public function testBlueprintMediumTextAndLongText(): void
    {
        $bp = new TableBlueprint('articles');
        $bp->mediumText('summary');
        $bp->longText('body');
        $mysql = $bp->toCreateDDL(self::MYSQL);
        $this->assertStringContainsString('MEDIUMTEXT', $mysql);
        $this->assertStringContainsString('LONGTEXT', $mysql);
        $pg = $bp->toCreateDDL(self::PG);
        // Both degrade to TEXT on PG
        $this->assertStringNotContainsString('MEDIUMTEXT', $pg);
        $this->assertStringNotContainsString('LONGTEXT', $pg);
    }

    public function testBlueprintJsonbMethod(): void
    {
        $bp = new TableBlueprint('docs');
        $bp->jsonb('meta');
        $this->assertStringContainsString('JSONB', $bp->toCreateDDL(self::PG));
        $this->assertStringContainsString('JSON', $bp->toCreateDDL(self::MYSQL));
    }

    public function testBlueprintCharMethod(): void
    {
        $bp = new TableBlueprint('codes');
        $bp->char('iso', 3);
        $this->assertStringContainsString('CHAR(3)', $bp->toCreateDDL(self::MYSQL));
        $this->assertStringContainsString('NCHAR(3)', $bp->toCreateDDL(self::MSSQL));
    }

    public function testBlueprintTinyIntegerMethod(): void
    {
        $bp = new TableBlueprint('flags');
        $bp->tinyInteger('level');
        $this->assertStringContainsString('TINYINT', $bp->toCreateDDL(self::MYSQL));
        $this->assertStringContainsString('SMALLINT', $bp->toCreateDDL(self::PG));
    }

    // ── TableBlueprint — toAlterModifyDDL ────────────────────────────────────

    public function testAlterModifyMysqlEmitsModifyColumn(): void
    {
        $bp = new TableBlueprint('users');
        $bp->string('name', 150);
        $stmts = $bp->toAlterModifyDDL(self::MYSQL);
        $this->assertCount(1, $stmts);
        $this->assertStringContainsString('MODIFY COLUMN', $stmts[0]);
        $this->assertStringContainsString('VARCHAR(150)', $stmts[0]);
    }

    public function testAlterModifyMssqlEmitsAlterColumn(): void
    {
        $bp = new TableBlueprint('users');
        $bp->string('name', 150);
        $stmts = $bp->toAlterModifyDDL(self::MSSQL);
        $this->assertCount(1, $stmts);
        $this->assertStringContainsString('ALTER COLUMN', $stmts[0]);
    }

    public function testAlterModifyPostgresEmitsThreeStatements(): void
    {
        $bp = new TableBlueprint('users');
        $bp->string('name', 150)->nullable()->default('anon');
        $stmts = $bp->toAlterModifyDDL(self::PG);
        $this->assertCount(3, $stmts);
        $this->assertStringContainsString('TYPE', $stmts[0]);
        $this->assertStringContainsString('USING', $stmts[0]);
        $this->assertStringContainsString('DROP NOT NULL', $stmts[1]);
        $this->assertStringContainsString('SET DEFAULT', $stmts[2]);
    }

    public function testAlterModifyPostgresSetNotNull(): void
    {
        $bp = new TableBlueprint('users');
        $bp->integer('age'); // not nullable
        $stmts = $bp->toAlterModifyDDL(self::PG);
        $this->assertStringContainsString('SET NOT NULL', $stmts[1]);
    }

    public function testAlterModifyPostgresDropDefault(): void
    {
        $bp = new TableBlueprint('users');
        $bp->string('name'); // no default
        $stmts = $bp->toAlterModifyDDL(self::PG);
        $this->assertStringContainsString('DROP DEFAULT', $stmts[2]);
    }

    public function testAlterModifySqliteThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $bp = new TableBlueprint('users');
        $bp->string('name');
        $bp->toAlterModifyDDL(self::SQLITE);
    }

    // ── SchemaBuilder — create / drop ────────────────────────────────────────

    public function testCreateExecutesCreateTable(): void
    {
        [$sb, $conn] = $this->schema(self::MYSQL);
        $sb->create('posts', function ($t) {
            $t->id();
            $t->string('title');
            $t->timestamps();
        });
        $this->assertGreaterThanOrEqual(1, count($conn->log));
        $this->assertStringContainsString('CREATE TABLE', $conn->log[0]);
        $this->assertStringContainsString('posts', $conn->log[0]);
    }

    public function testDropExecutesDropTable(): void
    {
        [$sb, $conn] = $this->schema(self::MYSQL);
        $sb->drop('posts');
        $this->assertSame('DROP TABLE `posts`', $conn->log[0]);
    }

    public function testDropIfExistsPostgres(): void
    {
        [$sb, $conn] = $this->schema(self::PG);
        $sb->dropIfExists('posts');
        $this->assertSame('DROP TABLE IF EXISTS "posts"', $conn->log[0]);
    }

    // ── SchemaBuilder — dropColumn ───────────────────────────────────────────

    public function testDropColumnMysql(): void
    {
        [$sb, $conn] = $this->schema(self::MYSQL);
        $sb->dropColumn('users', 'phone');
        $this->assertSame('ALTER TABLE `users` DROP COLUMN `phone`', $conn->log[0]);
    }

    public function testDropColumnPostgres(): void
    {
        [$sb, $conn] = $this->schema(self::PG);
        $sb->dropColumn('users', 'phone');
        $this->assertSame('ALTER TABLE "users" DROP COLUMN "phone"', $conn->log[0]);
    }

    public function testDropColumnMssql(): void
    {
        [$sb, $conn] = $this->schema(self::MSSQL);
        $sb->dropColumn('users', 'phone');
        $this->assertSame('ALTER TABLE [users] DROP COLUMN [phone]', $conn->log[0]);
    }

    // ── SchemaBuilder — renameColumn ─────────────────────────────────────────

    public function testRenameColumnMysql(): void
    {
        [$sb, $conn] = $this->schema(self::MYSQL);
        $sb->renameColumn('users', 'name', 'full_name');
        $this->assertSame('ALTER TABLE `users` RENAME COLUMN `name` TO `full_name`', $conn->log[0]);
    }

    public function testRenameColumnPostgres(): void
    {
        [$sb, $conn] = $this->schema(self::PG);
        $sb->renameColumn('users', 'name', 'full_name');
        $this->assertSame('ALTER TABLE "users" RENAME COLUMN "name" TO "full_name"', $conn->log[0]);
    }

    public function testRenameColumnMssqlUsesSpRename(): void
    {
        [$sb, $conn] = $this->schema(self::MSSQL);
        $sb->renameColumn('users', 'name', 'full_name');
        $this->assertStringContainsString('sp_rename', $conn->log[0]);
        $this->assertStringContainsString('users.name', $conn->log[0]);
        $this->assertStringContainsString('full_name', $conn->log[0]);
    }

    // ── SchemaBuilder — modifyColumn ─────────────────────────────────────────

    public function testModifyColumnMysql(): void
    {
        [$sb, $conn] = $this->schema(self::MYSQL);
        $sb->modifyColumn('users', fn($t) => $t->string('name', 200));
        $this->assertStringContainsString('MODIFY COLUMN', $conn->log[0]);
        $this->assertStringContainsString('VARCHAR(200)', $conn->log[0]);
    }

    // ── SchemaBuilder — addIndex ─────────────────────────────────────────────

    public function testAddIndexMysqlSingleColumn(): void
    {
        [$sb, $conn] = $this->schema(self::MYSQL);
        $sb->addIndex('users', 'email');
        $this->assertStringContainsString('CREATE INDEX', $conn->log[0]);
        $this->assertStringContainsString('`users`', $conn->log[0]);
        $this->assertStringContainsString('`email`', $conn->log[0]);
    }

    public function testAddIndexPostgresIfNotExists(): void
    {
        [$sb, $conn] = $this->schema(self::PG);
        $sb->addIndex('users', 'email');
        $this->assertStringContainsString('IF NOT EXISTS', $conn->log[0]);
        $this->assertStringContainsString('"users"', $conn->log[0]);
        $this->assertStringContainsString('"email"', $conn->log[0]);
    }

    public function testAddIndexCompositeAutoName(): void
    {
        [$sb, $conn] = $this->schema(self::MYSQL);
        $sb->addIndex('users', ['last_name', 'first_name']);
        $this->assertStringContainsString('idx_users_last_name_first_name', $conn->log[0]);
        $this->assertStringContainsString('`last_name`', $conn->log[0]);
        $this->assertStringContainsString('`first_name`', $conn->log[0]);
    }

    public function testAddUniqueIndex(): void
    {
        [$sb, $conn] = $this->schema(self::MYSQL);
        $sb->addIndex('users', 'email', null, true);
        $this->assertStringContainsString('CREATE UNIQUE INDEX', $conn->log[0]);
    }

    public function testAddIndexCustomName(): void
    {
        [$sb, $conn] = $this->schema(self::PG);
        $sb->addIndex('users', 'email', 'my_custom_idx');
        $this->assertStringContainsString('my_custom_idx', $conn->log[0]);
    }

    public function testAddIndexMssqlNoIfNotExists(): void
    {
        [$sb, $conn] = $this->schema(self::MSSQL);
        $sb->addIndex('users', 'email');
        $this->assertStringNotContainsString('IF NOT EXISTS', $conn->log[0]);
        $this->assertStringContainsString('[users]', $conn->log[0]);
    }

    // ── SchemaBuilder — dropIndex ─────────────────────────────────────────────

    public function testDropIndexMysqlUsesAlterTable(): void
    {
        [$sb, $conn] = $this->schema(self::MYSQL);
        $sb->dropIndex('users', 'idx_users_email');
        $this->assertStringContainsString('ALTER TABLE', $conn->log[0]);
        $this->assertStringContainsString('DROP INDEX', $conn->log[0]);
        $this->assertStringContainsString('`users`', $conn->log[0]);
    }

    public function testDropIndexPostgresIfExists(): void
    {
        [$sb, $conn] = $this->schema(self::PG);
        $sb->dropIndex('users', 'idx_users_email');
        $this->assertStringContainsString('DROP INDEX IF EXISTS', $conn->log[0]);
        $this->assertStringContainsString('idx_users_email', $conn->log[0]);
    }

    public function testDropIndexMssqlOnTable(): void
    {
        [$sb, $conn] = $this->schema(self::MSSQL);
        $sb->dropIndex('users', 'idx_users_email');
        $this->assertStringContainsString('DROP INDEX', $conn->log[0]);
        $this->assertStringContainsString('ON [users]', $conn->log[0]);
    }

    // ── SchemaBuilder — addForeignKey ─────────────────────────────────────────

    public function testAddForeignKeyMysql(): void
    {
        [$sb, $conn] = $this->schema(self::MYSQL);
        $sb->addForeignKey('posts', 'user_id', 'users', 'id', 'CASCADE');
        $sql = $conn->log[0];
        $this->assertStringContainsString('ADD CONSTRAINT', $sql);
        $this->assertStringContainsString('FOREIGN KEY', $sql);
        $this->assertStringContainsString('REFERENCES `users` (`id`)', $sql);
        $this->assertStringContainsString('ON DELETE CASCADE', $sql);
    }

    public function testAddForeignKeyPostgres(): void
    {
        [$sb, $conn] = $this->schema(self::PG);
        $sb->addForeignKey('comments', 'post_id', 'posts', 'id', 'CASCADE', 'CASCADE');
        $sql = $conn->log[0];
        $this->assertStringContainsString('REFERENCES "posts" ("id")', $sql);
        $this->assertStringContainsString('ON DELETE CASCADE', $sql);
        $this->assertStringContainsString('ON UPDATE CASCADE', $sql);
    }

    public function testAddForeignKeyMssql(): void
    {
        [$sb, $conn] = $this->schema(self::MSSQL);
        $sb->addForeignKey('posts', 'user_id', 'users', 'id');
        $sql = $conn->log[0];
        $this->assertStringContainsString('[posts]', $sql);
        $this->assertStringContainsString('REFERENCES [users] ([id])', $sql);
    }

    public function testAddForeignKeyAutoConstraintName(): void
    {
        [$sb, $conn] = $this->schema(self::PG);
        $sb->addForeignKey('posts', 'author_id', 'users', 'id');
        $this->assertStringContainsString('fk_posts_author_id', $conn->log[0]);
    }

    public function testAddForeignKeyCustomConstraintName(): void
    {
        [$sb, $conn] = $this->schema(self::PG);
        $sb->addForeignKey('posts', 'user_id', 'users', 'id', 'RESTRICT', 'RESTRICT', 'my_fk');
        $this->assertStringContainsString('my_fk', $conn->log[0]);
    }

    public function testAddForeignKeySqliteThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        [$sb, $conn] = $this->schema(self::SQLITE);
        $sb->addForeignKey('posts', 'user_id', 'users', 'id');
    }

    // ── SchemaBuilder — hasColumn ─────────────────────────────────────────────

    public function testHasColumnReturnsFalseWhenSchemaEmpty(): void
    {
        [$sb] = $this->schema(self::MYSQL);
        // The stub always returns empty schema, so hasColumn must be false
        $this->assertFalse($sb->hasColumn('users', 'email'));
    }

    public function testHasColumnReturnsTrueWithFieldKey(): void
    {
        $schema = [['Field' => 'email', 'Type' => 'varchar(255)']];
        $conn   = new class(self::MYSQL, $schema) extends SqlDatabaseConnection {
            private int $tid;
            private array $schema;
            public function __construct(int $tid, array $schema) {
                $this->tid    = $tid;
                $this->schema = $schema;
            }
            public function getTypeId(): int { return $this->tid; }
            public function execute($sql, $params = null) { return true; }
            public function getSchema($table): array { return $this->schema; }
        };
        $sb = new SchemaBuilder($conn);
        $this->assertTrue($sb->hasColumn('users', 'email'));
        $this->assertFalse($sb->hasColumn('users', 'phone'));
    }

    public function testHasColumnReturnsTrueWithNameKey(): void
    {
        $schema = [['name' => 'created_at']];
        $conn   = new class(self::PG, $schema) extends SqlDatabaseConnection {
            private int $tid;
            private array $schema;
            public function __construct(int $tid, array $schema) {
                $this->tid    = $tid;
                $this->schema = $schema;
            }
            public function getTypeId(): int { return $this->tid; }
            public function execute($sql, $params = null) { return true; }
            public function getSchema($table): array { return $this->schema; }
        };
        $sb = new SchemaBuilder($conn);
        $this->assertTrue($sb->hasColumn('users', 'created_at'));
        $this->assertFalse($sb->hasColumn('users', 'deleted_at'));
    }

    public function testHasColumnReturnsFalseOnException(): void
    {
        $typeId = self::MYSQL;
        $conn   = new class($typeId) extends SqlDatabaseConnection {
            private int $tid;
            public function __construct(int $tid) { $this->tid = $tid; }
            public function getTypeId(): int { return $this->tid; }
            public function execute($sql, $params = null) { return true; }
            public function getSchema($table): array { throw new \RuntimeException('no table'); }
        };
        $sb = new SchemaBuilder($conn);
        $this->assertFalse($sb->hasColumn('missing_table', 'col'));
    }
}
