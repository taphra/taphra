<?php

use PHPUnit\Framework\TestCase;
use Taphra\SqlDatabaseConnection;

/** Pure mapping of pg_catalog rows to Taphra's schema shape; no server needed. */
class PostgresSchemaMappingTest extends TestCase
{
    private function conn(): SqlDatabaseConnection
    {
        return new class extends SqlDatabaseConnection { public function __construct() {} };
    }

    public function testMapsFormattedTypeNullabilityPrimaryDefaultAndGenerated(): void
    {
        $rows = [
            ['field' => 'id',     'type' => 'integer',                'is_null' => false, 'default_value' => "nextval('posts_id_seq'::regclass)", 'is_primary' => true,  'is_generated' => false],
            ['field' => 'meta',   'type' => 'jsonb',                  'is_null' => true,  'default_value' => null,  'is_primary' => false, 'is_generated' => false],
            ['field' => 'search', 'type' => 'tsvector',               'is_null' => true,  'default_value' => null,  'is_primary' => false, 'is_generated' => true],
            ['field' => 'title',  'type' => 'character varying(255)', 'is_null' => false, 'default_value' => null,  'is_primary' => false, 'is_generated' => false],
        ];
        $schema = $this->conn()->mapPostgresSchemaRows($rows);

        $this->assertSame(['id', 'meta', 'search', 'title'], array_keys($schema));
        $this->assertSame('integer', $schema['id']['type']);
        $this->assertTrue($schema['id']['isPrimary']);
        $this->assertFalse($schema['id']['isNull']);
        $this->assertSame("nextval('posts_id_seq'::regclass)", $schema['id']['Default']);
        $this->assertFalse($schema['id']['isGenerated']);
        $this->assertSame('jsonb', $schema['meta']['type']);
        $this->assertTrue($schema['meta']['isNull']);
        $this->assertTrue($schema['search']['isGenerated']);
        $this->assertFalse($schema['title']['isPrimary']);
    }

    public function testAcceptsTextualBooleansFromDriversWithoutNativeBool(): void
    {
        $rows = [['field' => 'x', 'type' => 'boolean', 'is_null' => 't', 'default_value' => 'true', 'is_primary' => 'f', 'is_generated' => 'f']];
        $schema = $this->conn()->mapPostgresSchemaRows($rows);
        $this->assertTrue($schema['x']['isNull']);
        $this->assertFalse($schema['x']['isPrimary']);
    }

    // ── MySQL DESCRIBE "Extra" → isGenerated (Critical review finding) ──────

    public function testMysqlExtraOnlyFlagsRealGeneratedColumns(): void
    {
        $this->assertTrue(SqlDatabaseConnection::isMysqlGeneratedExtra('STORED GENERATED'));
        $this->assertTrue(SqlDatabaseConnection::isMysqlGeneratedExtra('VIRTUAL GENERATED'));
        // MySQL 8.0.13+ expression defaults (DEFAULT CURRENT_TIMESTAMP, DEFAULT (uuid())) are NOT generated columns
        $this->assertFalse(SqlDatabaseConnection::isMysqlGeneratedExtra('DEFAULT_GENERATED'));
        $this->assertFalse(SqlDatabaseConnection::isMysqlGeneratedExtra('DEFAULT_GENERATED on update CURRENT_TIMESTAMP'));
        $this->assertFalse(SqlDatabaseConnection::isMysqlGeneratedExtra('auto_increment'));
        $this->assertFalse(SqlDatabaseConnection::isMysqlGeneratedExtra(''));
    }
}
