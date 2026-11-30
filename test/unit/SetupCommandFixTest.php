<?php

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Yaml\Yaml;
use Taphra\Console\Commands\SetupCommand;

/**
 * The setup wizard:
 *  - replaced the value of every "method:" key in app.yml (logging, session,
 *    lock) with the cache backend, and never wrote the Redis host and port it
 *    asked for;
 *  - wrote databases.yml unquoted (a password with # or ": " broke the file)
 *    and with keys (driver, dbname) the database connections do not read;
 *  - after a failed migration closed one output buffer too many and still
 *    printed "Migrations complete".
 */
class SetupCommandFixTest extends TestCase
{
    private const APP_YML = <<<'YAML'
app_name: skeleton

all:
  caching:
    method: file

  logging:
    method: file
    # log_requests: true

  session:
    method: file

  lock:
    method: database

YAML;

    private static function call(string $method, mixed ...$args): mixed
    {
        return (new ReflectionMethod(SetupCommand::class, $method))->invoke(null, ...$args);
    }

    public function testTheCacheBackendChangesOnlyCachingMethodAndWritesTheRedisServer(): void
    {
        $yaml = (string) self::call('appYaml', self::APP_YML, 'shop', 'redis', '10.0.0.5', 6380);
        $all  = Yaml::parse($yaml)['all'];

        $this->assertSame('redis', $all['caching']['method']);
        $this->assertSame(['main' => ['host' => '10.0.0.5', 'port' => 6380]], $all['caching']['servers']);
        $this->assertSame('file', $all['logging']['method']);
        $this->assertSame('file', $all['session']['method']);
        $this->assertSame('database', $all['lock']['method']);
        $this->assertSame('shop', Yaml::parse($yaml)['app_name']);
        $this->assertStringContainsString('# log_requests: true', $yaml, 'comments are kept');
    }

    public function testAFileCacheLeavesTheOtherKeysAlone(): void
    {
        $yaml = (string) self::call('appYaml', self::APP_YML, 'skeleton', 'file', 'unused', 6379);
        $all  = Yaml::parse($yaml)['all'];

        $this->assertSame(['method' => 'file'], $all['caching']);
        $this->assertSame('database', $all['lock']['method']);
    }

    public function testAMissingCachingBlockGoesInTheAllSection(): void
    {
        $parsed = Yaml::parse((string) self::call('appYaml', '', 'My: App #1', 'redis', 'redis.local', 6379));

        $this->assertSame('My: App #1', $parsed['app_name']);
        $this->assertSame('redis', $parsed['all']['caching']['method']);
        $this->assertSame('redis.local', $parsed['all']['caching']['servers']['main']['host']);
    }

    public function testDatabasesYamlKeepsSpecialValuesAndUsesTheConnectionKeys(): void
    {
        $password = "p#ss: 'x\" y";
        $parsed   = Yaml::parse((string) self::call('databasesYaml', 'db.local', 3306, 'shop', 'app', $password));

        $this->assertSame([
            'type'     => 'mysql',
            'host'     => 'db.local',
            'port'     => 3306,
            'name'     => 'shop',
            'user'     => 'app',
            'password' => $password,
            'charset'  => 'utf8mb4',
        ], $parsed['all']['app_master']);
    }

    private function migrateWith(callable $migrations): array
    {
        $command = new class($migrations) extends SetupCommand {
            /** @var callable */
            private $migrations;

            public function __construct(callable $migrations)
            {
                $this->migrations = $migrations;
                parent::__construct();
            }

            protected function runMigrations(): void
            {
                ($this->migrations)();
            }
        };

        $output = new BufferedOutput();
        ob_start();
        $level = ob_get_level();
        try {
            $ok    = (new ReflectionMethod(SetupCommand::class, 'migrateStep'))->invoke($command, $output);
            $after = ob_get_level();
        } finally {
            while (ob_get_level() >= $level) {
                ob_end_clean();
            }
        }
        return [$ok, $output->fetch(), $level, $after];
    }

    public function testAFailedMigrationIsReportedAndOnlyItsOwnBuffersAreClosed(): void
    {
        [$ok, $display, $level, $after] = $this->migrateWith(static function (): void {
            echo "Migrating 20260101000000\n";
            ob_start(); // a buffer the migration leaves open
            throw new RuntimeException('no database');
        });

        $this->assertFalse($ok);
        $this->assertSame($level, $after, 'the caller\'s buffer is still open');
        $this->assertStringContainsString('Migrating 20260101000000', $display);
        $this->assertStringContainsString('Migrations skipped: no database', $display);
        $this->assertStringNotContainsString('Migrations complete', $display);
    }

    public function testASuccessfulMigrationSaysSo(): void
    {
        [$ok, $display, $level, $after] = $this->migrateWith(static function (): void {
            echo "Nothing to migrate.\n";
        });

        $this->assertTrue($ok);
        $this->assertSame($level, $after);
        $this->assertStringContainsString("Nothing to migrate.\n", $display);
        $this->assertStringContainsString('Migrations complete', $display);
    }
}
