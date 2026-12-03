<?php
namespace Taphra;

/**
 * Fluent column definition builder for SchemaBuilder.
 *
 * Each column method returns a ColumnDefinition so you can chain
 * ->nullable(), ->default($val), ->unique(), ->index(), ->unsigned(), ->comment().
 *
 * foreign() declares a foreign key, written into the CREATE TABLE statement,
 * which every driver (SQLite included) accepts:
 *
 *   $schema->create('projects', function (TableBlueprint $t) {
 *       $t->id();
 *       $t->integer('client_id');
 *       $t->foreign('client_id', 'clients', 'id', 'CASCADE');
 *   });
 *
 * DDL generation methods:
 *   toCreateDDL($typeId)           — CREATE TABLE statement
 *   toCreateIndexDDL($typeId)      — standalone CREATE INDEX statements (non-MySQL)
 *   toAlterAddDDL($typeId)         — ALTER TABLE … ADD COLUMN statements
 *   toAlterModifyDDL($typeId)      — ALTER TABLE … MODIFY/ALTER COLUMN statements
 */
class TableBlueprint
{
    /** @var string */
    protected $table;

    /** @var ColumnDefinition[] */
    protected $columns = [];

    /** @var array<string, mixed> extra table options */
    protected $options = [];

    /**
     * Foreign keys declared with foreign(), in order.
     *
     * @var list<array{columns: list<string>, table: string, refColumns: list<string>, onDelete: string, onUpdate: string, name: string}>
     */
    protected $foreignKeys = [];

    /** The referential actions foreign() accepts, in their SQL spelling. */
    private const FOREIGN_KEY_ACTIONS = ['CASCADE', 'RESTRICT', 'SET NULL', 'SET DEFAULT', 'NO ACTION'];

    /** Start the column list for $table. */
    public function __construct($table)
    {
        $this->table = $table;
    }

    // ── Column type methods ──────────────────────────────────────────────────

    /** Auto-increment primary key named 'id' */
    public function id($name = 'id')
    {
        return $this->addColumn($name, 'AUTOINCREMENT_PK');
    }

    /** VARCHAR column of up to $length characters (MSSQL: NVARCHAR). */
    public function string($name, $length = 255)
    {
        return $this->addColumn($name, 'VARCHAR', ['length' => $length]);
    }

    /** Fixed-length CHAR column. */
    public function char($name, $length = 1)
    {
        return $this->addColumn($name, 'CHAR', ['length' => $length]);
    }

    /** TEXT column (MSSQL: NVARCHAR(MAX)). */
    public function text($name)
    {
        return $this->addColumn($name, 'TEXT');
    }

    /** Medium-length text (MySQL: MEDIUMTEXT; others: TEXT). */
    public function mediumText($name)
    {
        return $this->addColumn($name, 'MEDIUMTEXT');
    }

    /** Long text (MySQL: LONGTEXT; MSSQL: NVARCHAR(MAX); others: TEXT). */
    public function longText($name)
    {
        return $this->addColumn($name, 'LONGTEXT');
    }

    /** INT column (PostgreSQL: INTEGER). */
    public function integer($name)
    {
        return $this->addColumn($name, 'INTEGER');
    }

    /** BIGINT column. */
    public function bigInteger($name)
    {
        return $this->addColumn($name, 'BIGINT');
    }

    /** Small integer (MySQL/MSSQL: TINYINT; PostgreSQL: SMALLINT; SQLite: INTEGER). */
    public function tinyInteger($name)
    {
        return $this->addColumn($name, 'TINYINT');
    }

    /** Boolean column (MySQL: TINYINT(1); PostgreSQL: BOOLEAN; SQLite: INTEGER; MSSQL: BIT). */
    public function boolean($name)
    {
        return $this->addColumn($name, 'BOOLEAN');
    }

    /** FLOAT column. */
    public function float($name)
    {
        return $this->addColumn($name, 'FLOAT');
    }

    /** Double precision float (PostgreSQL: DOUBLE PRECISION; SQLite: REAL; others: DOUBLE). */
    public function double($name)
    {
        return $this->addColumn($name, 'DOUBLE');
    }

    /** DECIMAL column of $precision digits in all, $scale of them after the point. */
    public function decimal($name, $precision = 10, $scale = 2)
    {
        return $this->addColumn($name, 'DECIMAL', ['precision' => $precision, 'scale' => $scale]);
    }

    /** DATETIME column, without time zone (PostgreSQL: TIMESTAMP). */
    public function dateTime($name)
    {
        return $this->addColumn($name, 'DATETIME');
    }

    /**
     * TIMESTAMP column (MySQL: TIMESTAMP; PostgreSQL: TIMESTAMPTZ; MSSQL: DATETIME2; SQLite: TEXT).
     * MySQL TIMESTAMP auto-initialises/updates for the first column if not explicitly set.
     * Use dateTime() when you want MySQL DATETIME semantics.
     */
    public function timestamp($name)
    {
        return $this->addColumn($name, 'TIMESTAMP');
    }

    /** DATE column. */
    public function date($name)
    {
        return $this->addColumn($name, 'DATE');
    }

    /** TIME column (SQLite stores as TEXT). */
    public function time($name)
    {
        return $this->addColumn($name, 'TIME');
    }

    /** JSON column (SQLite: TEXT; MSSQL: NVARCHAR(MAX)). */
    public function json($name)
    {
        return $this->addColumn($name, 'JSON');
    }

    /**
     * Binary JSON column (PostgreSQL: JSONB; others fall back to JSON/TEXT/NVARCHAR(MAX)).
     * Only PostgreSQL supports the JSONB type natively; other drivers silently degrade.
     */
    public function jsonb($name)
    {
        return $this->addColumn($name, 'JSONB');
    }

    /**
     * Full-text search vector column (PostgreSQL: TSVECTOR; others degrade to TEXT).
     * Usually combined with ->generatedAs("to_tsvector('english', ...)") and
     * SchemaBuilder::ginIndex().
     */
    public function tsvector($name)
    {
        return $this->addColumn($name, 'TSVECTOR');
    }

    /**
     * UUID / GUID column (PostgreSQL: UUID; MSSQL: UNIQUEIDENTIFIER; MySQL: CHAR(36); SQLite: TEXT).
     */
    public function uuid($name)
    {
        return $this->addColumn($name, 'UUID');
    }

    /**
     * ENUM column (MySQL: native ENUM; others: TEXT/NVARCHAR without constraint).
     * Add a CHECK constraint manually on PG/MSSQL/SQLite when value enforcement is needed.
     *
     * @param string   $name
     * @param string[] $values  Allowed values
     */
    public function enum($name, array $values)
    {
        return $this->addColumn($name, 'ENUM', ['values' => $values]);
    }

    /** Binary column (BLOB; PostgreSQL: BYTEA; MSSQL: VARBINARY(MAX)). */
    public function binary($name)
    {
        return $this->addColumn($name, 'BLOB');
    }

    /**
     * pgvector vector column (PostgreSQL only).
     *
     * Stores a fixed-dimension floating-point vector in a native pgvector
     * column.  Falls back to TEXT on non-Postgres databases so migrations
     * don't break on SQLite/MySQL (embeddings stored as JSON text).
     *
     * Requires the pgvector extension in Postgres:
     *   CREATE EXTENSION IF NOT EXISTS vector;
     *
     * @param string $name
     * @param int    $dimensions  Vector dimensionality (default 1536)
     */
    public function vector($name, $dimensions = 1536)
    {
        return $this->addColumn($name, 'VECTOR', ['dimensions' => $dimensions]);
    }

    /**
     * Adds created_at and updated_at DATETIME columns, both nullable.
     */
    public function timestamps()
    {
        $this->dateTime('created_at')->nullable();
        $this->dateTime('updated_at')->nullable();
        return $this;
    }

    /**
     * Adds deleted_at DATETIME nullable (soft deletes).
     */
    public function softDeletes()
    {
        $this->dateTime('deleted_at')->nullable();
        return $this;
    }

    /**
     * Declare a foreign key in the table being created: the CREATE TABLE
     * statement gets `CONSTRAINT <name> FOREIGN KEY (<columns>) REFERENCES
     * <table> (<refColumns>) ON DELETE <action> ON UPDATE <action>`. It works
     * on SQLite, which cannot add a foreign key to an existing table, as on
     * MySQL, PostgreSQL and SQL Server. Declare the columns themselves with
     * the column methods, with the type of the columns they reference
     * (integer('client_id') for a table whose key is id()).
     *
     * SQL Server has no RESTRICT: there it is written NO ACTION, which also
     * refuses the change. MySQL rejects SET DEFAULT: create() throws an
     * InvalidArgumentException for it on a MySQL connection. SQLite checks foreign keys only on a connection
     * that turns them on (PRAGMA foreign_keys = ON, `pragma.foreign_keys: ON`
     * in the connection's `extra`).
     *
     *   $t->foreign('client_id', 'clients');                                  // RESTRICT both ways
     *   $t->foreign('client_id', 'clients', 'id', 'CASCADE', 'CASCADE');
     *   $t->foreign(['org_id', 'user_id'], 'members', ['org_id', 'user_id']);
     *
     * Only create() writes foreign keys; for an existing table use
     * SchemaBuilder::addForeignKey() (not on SQLite).
     *
     * @param  string|list<string>      $columns     The column, or columns, of this table.
     * @param  string                   $refTable    The table referenced.
     * @param  string|list<string>      $refColumns  The referenced column(s), as many as $columns (default 'id').
     * @param  string                   $onDelete    CASCADE, RESTRICT, SET NULL, SET DEFAULT or NO ACTION (default RESTRICT).
     * @param  string                   $onUpdate    The same choices (default RESTRICT).
     * @param  string|null              $name        The constraint name; default fk_<table>_<columns>, shortened
     *                                               to 63 bytes with a hash when longer.
     * @return $this
     * @throws \InvalidArgumentException  When a column list is empty, the two lists differ in length,
     *                                    or an action is not one of the five above.
     */
    public function foreign($columns, $refTable, $refColumns = 'id', $onDelete = 'RESTRICT', $onUpdate = 'RESTRICT', $name = null)
    {
        $cols    = array_values(array_map('strval', (array) $columns));
        $refCols = array_values(array_map('strval', (array) $refColumns));
        if ($cols === [] || in_array('', $cols, true) || (string) $refTable === '') {
            throw new \InvalidArgumentException('foreign() needs the column(s) and the table they reference.');
        }
        if (count($cols) !== count($refCols)) {
            throw new \InvalidArgumentException(
                'foreign(): ' . count($cols) . ' column(s) cannot reference ' . count($refCols) . ' column(s) of ' . $refTable . '.'
            );
        }
        $this->foreignKeys[] = [
            'columns'    => $cols,
            'table'      => (string) $refTable,
            'refColumns' => $refCols,
            'onDelete'   => self::foreignKeyAction((string) $onDelete),
            'onUpdate'   => self::foreignKeyAction((string) $onUpdate),
            'name'       => $name !== null && $name !== '' ? (string) $name : self::defaultConstraintName('fk_' . $this->table . '_' . implode('_', $cols)),
        ];
        return $this;
    }

    /**
     * A default constraint name that fits every driver: a name longer than
     * 63 bytes (PostgreSQL's limit; MySQL's is 64 characters) keeps at most
     * its first 54 bytes, cut at a character boundary so that a UTF-8 name
     * stays valid UTF-8, then an underscore and 8 characters of its MD5
     * hash. The same name always gives the same result.
     */
    private static function defaultConstraintName(string $name): string
    {
        if (strlen($name) <= 63) {
            return $name;
        }
        $cut = 54;
        // Do not split a multi-byte character: back up to its first byte.
        while ($cut > 0 && (ord($name[$cut]) & 0xC0) === 0x80) {
            $cut--;
        }
        return substr($name, 0, $cut) . '_' . substr(md5($name), 0, 8);
    }

    /**
     * A referential action in its SQL spelling: upper case, single spaces.
     *
     * @throws \InvalidArgumentException  When it is not CASCADE, RESTRICT, SET NULL, SET DEFAULT or NO ACTION.
     */
    private static function foreignKeyAction(string $action): string
    {
        $normal = strtoupper((string) preg_replace('/\s+/', ' ', trim($action)));
        if (!in_array($normal, self::FOREIGN_KEY_ACTIONS, true)) {
            throw new \InvalidArgumentException(
                "foreign(): '{$action}' is not a referential action. Use " . implode(', ', self::FOREIGN_KEY_ACTIONS) . '.'
            );
        }
        return $normal;
    }

    /**
     * The foreign keys declared with foreign().
     *
     * @return list<array{columns: list<string>, table: string, refColumns: list<string>, onDelete: string, onUpdate: string, name: string}>
     */
    public function getForeignKeys()
    {
        return $this->foreignKeys;
    }

    /**
     * Append a column with an internal type token (see ColumnDefinition) and
     * return it for chaining. An unknown token is used as the SQL type as is.
     */
    protected function addColumn($name, $type, array $attrs = [])
    {
        $col = new ColumnDefinition($name, $type, $attrs);
        $this->columns[] = $col;
        return $col;
    }

    /** @return ColumnDefinition[] */
    public function getColumns()
    {
        return $this->columns;
    }

    /** The table name. */
    public function getTable()
    {
        return $this->table;
    }

    // ── DDL generators ───────────────────────────────────────────────────────

    /**
     * Generate CREATE TABLE DDL for a given connection type.
     * @param int $typeId DatabaseConnection::CONNTYPE_*
     * @return string
     */
    public function toCreateDDL($typeId)
    {
        $cols  = [];
        $extra = [];

        foreach ($this->columns as $col) {
            $cols[] = $col->toSQL($typeId);
            if ($col->isUnique()) {
                $extra[] = "UNIQUE (" . $this->_q($col->getName(), $typeId) . ")";
            }
            // MySQL supports inline INDEX inside CREATE TABLE; other drivers need separate statements.
            if ($col->isIndexed() && $typeId === DatabaseConnection::CONNTYPE_MYSQL) {
                $extra[] = "INDEX " . $this->_q('idx_' . $col->getName(), $typeId) . " (" . $this->_q($col->getName(), $typeId) . ")";
            }
        }

        foreach ($this->foreignKeys as $fk) {
            $extra[] = $this->foreignKeySQL($fk, $typeId);
        }

        $allDefs = array_merge($cols, $extra);
        $qt = $this->_quoteTable($typeId);

        return "CREATE TABLE {$qt} (\n  " . implode(",\n  ", $allDefs) . "\n)";
    }

    /**
     * One foreign key of foreign() as a table constraint of CREATE TABLE.
     * On SQL Server, which has no RESTRICT, RESTRICT is written NO ACTION.
     * MySQL rejects SET DEFAULT, so a foreign key with it is refused there
     * (no other action is put in its place).
     *
     * @param  array{columns: list<string>, table: string, refColumns: list<string>, onDelete: string, onUpdate: string, name: string} $fk
     * @param  int $typeId DatabaseConnection::CONNTYPE_*
     * @return string
     * @throws \InvalidArgumentException  For SET DEFAULT on MySQL.
     */
    private function foreignKeySQL(array $fk, $typeId)
    {
        if ($typeId === DatabaseConnection::CONNTYPE_MYSQL && in_array('SET DEFAULT', [$fk['onDelete'], $fk['onUpdate']], true)) {
            throw new \InvalidArgumentException(
                "foreign(): MySQL does not accept SET DEFAULT (InnoDB rejects the table); the foreign key {$fk['name']} "
                . 'on ' . $this->table . ' needs CASCADE, RESTRICT, SET NULL or NO ACTION there.'
            );
        }
        $cols    = implode(', ', array_map(fn ($c) => $this->_q($c, $typeId), $fk['columns']));
        $refCols = implode(', ', array_map(fn ($c) => $this->_q($c, $typeId), $fk['refColumns']));
        $action  = static function (string $a) use ($typeId): string {
            return ($a === 'RESTRICT' && $typeId === DatabaseConnection::CONNTYPE_MSSQL) ? 'NO ACTION' : $a;
        };
        return 'CONSTRAINT ' . $this->_q($fk['name'], $typeId)
            . " FOREIGN KEY ({$cols}) REFERENCES " . $this->_quoteName($fk['table'], $typeId) . " ({$refCols})"
            . ' ON DELETE ' . $action($fk['onDelete']) . ' ON UPDATE ' . $action($fk['onUpdate']);
    }

    /**
     * Generate standalone CREATE INDEX statements for columns marked ->index()
     * on drivers that do not support inline INDEX inside CREATE TABLE (i.e. every
     * driver except MySQL).  Returns an empty array for MySQL since the indexes
     * are already emitted inline by toCreateDDL().
     *
     * @param int $typeId DatabaseConnection::CONNTYPE_*
     * @return string[]
     */
    public function toCreateIndexDDL($typeId)
    {
        if ($typeId === DatabaseConnection::CONNTYPE_MYSQL) {
            return []; // handled inline in toCreateDDL()
        }

        $stmts = [];
        $qt    = $this->_quoteTable($typeId);

        foreach ($this->columns as $col) {
            if (!$col->isIndexed()) {
                continue;
            }
            $name = 'idx_' . $this->table . '_' . $col->getName();
            $qc   = $this->_q($col->getName(), $typeId);

            if ($typeId === DatabaseConnection::CONNTYPE_MSSQL) {
                // MSSQL does not support IF NOT EXISTS for CREATE INDEX
                $stmts[] = "CREATE INDEX {$this->_q($name, $typeId)} ON {$qt} ({$qc})";
            } else {
                // PostgreSQL and SQLite both support IF NOT EXISTS
                $qn      = '"' . str_replace('"', '""', (string) $name) . '"';
                $stmts[] = "CREATE INDEX IF NOT EXISTS {$qn} ON {$qt} ({$qc})";
            }
        }

        return $stmts;
    }

    /**
     * Generate ALTER TABLE ... ADD COLUMN DDL statements (one per column).
     * @param int $typeId
     * @return string[]
     */
    public function toAlterAddDDL($typeId)
    {
        $this->refuseForeignKeys('addColumn()');
        $stmts = [];
        $qt = $this->_quoteTable($typeId);
        foreach ($this->columns as $col) {
            $stmts[] = "ALTER TABLE {$qt} ADD COLUMN " . $col->toSQL($typeId);
        }
        return $stmts;
    }

    /**
     * Generate ALTER TABLE statements to modify existing columns.
     *
     * Driver differences:
     *   MySQL:  ALTER TABLE … MODIFY COLUMN (single statement per column)
     *   MSSQL:  ALTER TABLE … ALTER COLUMN (single statement; cannot change DEFAULT inline)
     *   PG:     Three statements per column: ALTER COLUMN TYPE … USING, SET/DROP NOT NULL,
     *           SET/DROP DEFAULT
     *   SQLite: Not supported; throws InvalidArgumentException
     *
     * @param int $typeId DatabaseConnection::CONNTYPE_*
     * @return string[]
     * @throws \InvalidArgumentException  On SQLite, or for a generated column (drop and re-add it).
     */
    public function toAlterModifyDDL($typeId)
    {
        $this->refuseForeignKeys('modifyColumn()');
        $stmts  = [];
        $qt     = $this->_quoteTable($typeId);
        $pg     = ($typeId === DatabaseConnection::CONNTYPE_POSTGRES);
        $mssql  = ($typeId === DatabaseConnection::CONNTYPE_MSSQL);
        $sqlite = ($typeId === DatabaseConnection::CONNTYPE_SQLITE);

        foreach ($this->columns as $col) {
            if ($col->isGenerated()) {
                throw new \InvalidArgumentException(
                    'Generated columns cannot be modified in place. Drop and re-add the column.'
                );
            }
            if ($sqlite) {
                throw new \InvalidArgumentException(
                    'SQLite does not support ALTER TABLE MODIFY/ALTER COLUMN. ' .
                    'Recreate the table with the new schema.'
                );
            }

            $qc = $this->_q($col->getName(), $typeId);

            if ($pg) {
                // PostgreSQL requires separate statements for type, nullability, and default.
                $sqlType = $col->toTypeSQL($typeId);
                $stmts[] = "ALTER TABLE {$qt} ALTER COLUMN {$qc} TYPE {$sqlType} USING {$qc}::{$sqlType}";
                $stmts[] = $col->isNullable()
                    ? "ALTER TABLE {$qt} ALTER COLUMN {$qc} DROP NOT NULL"
                    : "ALTER TABLE {$qt} ALTER COLUMN {$qc} SET NOT NULL";
                $defaultSql = $col->getDefaultSQL($typeId);
                $stmts[] = $defaultSql !== null
                    ? "ALTER TABLE {$qt} ALTER COLUMN {$qc} SET DEFAULT {$defaultSql}"
                    : "ALTER TABLE {$qt} ALTER COLUMN {$qc} DROP DEFAULT";
            } elseif ($mssql) {
                $stmts[] = "ALTER TABLE {$qt} ALTER COLUMN " . $col->toSQL($typeId);
            } else {
                // MySQL
                $stmts[] = "ALTER TABLE {$qt} MODIFY COLUMN " . $col->toSQL($typeId);
            }
        }

        return $stmts;
    }

    /**
     * Refuse a blueprint with foreign keys outside create(): only CREATE
     * TABLE writes them, and dropping one silently would leave the table
     * without the check the code asked for.
     *
     * @param  string $method  The SchemaBuilder method, for the message.
     * @throws \InvalidArgumentException  When foreign() was called on this blueprint.
     */
    private function refuseForeignKeys(string $method): void
    {
        if ($this->foreignKeys !== []) {
            throw new \InvalidArgumentException(
                "foreign() works inside create() only, not {$method}. For an existing table use "
                . 'SchemaBuilder::addForeignKey() (SQLite cannot add one: recreate the table).'
            );
        }
    }

    // ── Quoting helpers ──────────────────────────────────────────────────────

    private function _quoteTable($typeId)
    {
        return $this->_quoteName($this->table, $typeId);
    }

    /** Quote a table name for the driver, doubling any quote character in it. */
    private function _quoteName($name, $typeId)
    {
        if ($typeId === DatabaseConnection::CONNTYPE_POSTGRES || $typeId === DatabaseConnection::CONNTYPE_SQLITE) {
            return '"' . str_replace('"', '""', (string) $name) . '"';
        }
        if ($typeId === DatabaseConnection::CONNTYPE_MSSQL) {
            return '[' . str_replace(']', ']]', (string) $name) . ']';
        }
        return '`' . str_replace('`', '``', (string) $name) . '`';
    }

    /** Quote a column name for the driver, doubling any quote character in it. */
    private function _q($name, $typeId)
    {
        if ($typeId === DatabaseConnection::CONNTYPE_POSTGRES || $typeId === DatabaseConnection::CONNTYPE_SQLITE) {
            return '"' . str_replace('"', '""', (string) $name) . '"';
        }
        if ($typeId === DatabaseConnection::CONNTYPE_MSSQL) {
            return '[' . str_replace(']', ']]', $name) . ']';
        }
        return '`' . str_replace('`', '``', (string) $name) . '`';
    }
}
