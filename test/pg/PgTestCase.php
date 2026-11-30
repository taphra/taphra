<?php

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Taphra\SqlDatabaseConnection;
use Taphra\SchemaBuilder;

/**
 * Base class for the `pg` suite. Connects once per test class to the Postgres
 * server described by TAPHRA_PG_* and exposes a connection, a SchemaBuilder and
 * the raw PDO handle. Skips cleanly when the env vars are absent.
 */
#[RequiresPhpExtension('pdo_pgsql')]
abstract class PgTestCase extends TestCase
{
    protected static SqlDatabaseConnection $conn;
    protected static SchemaBuilder $schema;
    protected static \PDO $pdo;

    public static function setUpBeforeClass(): void
    {
        if (!extension_loaded('pdo_pgsql') || getenv('TAPHRA_PG_HOST') === false) {
            self::markTestSkipped('Set TAPHRA_PG_HOST/PORT/DB/USER/PASSWORD (bin/test.sh pg) to run the pg suite.');
        }
        self::$conn = new SqlDatabaseConnection();
        self::$conn->connect(
            'postgres',
            getenv('TAPHRA_PG_HOST'),
            (int) (getenv('TAPHRA_PG_PORT') ?: 5432),
            getenv('TAPHRA_PG_DB') ?: 'taphra_test',
            'UTF8',
            getenv('TAPHRA_PG_USER') ?: 'taphra',
            getenv('TAPHRA_PG_PASSWORD') ?: 'taphra',
            '',
            false
        );
        self::$pdo    = self::$conn->getRawConnection();
        self::$pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        self::$schema = new SchemaBuilder(self::$conn);
    }

    /**
     * Register a named connection so DataStore subclasses can use it.
     * Inside the framework test bootstrap, PackageWiring installs a Config-based
     * resolver on every DataStore construction, so the connection must live in
     * Config (databases.<name>) rather than go through DataStore::configure().
     */
    protected static function registerConnection(string $name): void
    {
        foreach (self::connectionConfig() as $k => $v) {
            \Taphra\Config::set('databases.' . $name . '.' . $k, $v);
        }
    }

    /** Connection config array (keys match databases.yml entries). */
    protected static function connectionConfig(): array
    {
        return [
            'type'       => 'postgres',
            'host'       => getenv('TAPHRA_PG_HOST'),
            'port'       => (int) (getenv('TAPHRA_PG_PORT') ?: 5432),
            'name'       => getenv('TAPHRA_PG_DB') ?: 'taphra_test',
            'user'       => getenv('TAPHRA_PG_USER') ?: 'taphra',
            'password'   => getenv('TAPHRA_PG_PASSWORD') ?: 'taphra',
            'charset'    => 'UTF8',
            'persistent' => false,
            'extra'      => [],
        ];
    }
}
