<?php

use PHPUnit\Framework\TestCase;
use Taphra\Console\Commands\MakeDockerfileCommand;

/**
 * make:dockerfile added a MySQL service to every app: detectMySQL() returned
 * true when there was no database config, and again after a loop that looked
 * for a `driver` key the databases config does not have. It now reads each
 * connection's type and adds MySQL only for a mysql connection. The unused
 * queue flag of buildCompose() is gone.
 */
class MakeDockerfileCommandFixTest extends TestCase
{
    private function detect(array $databases): bool
    {
        return (new ReflectionMethod(MakeDockerfileCommand::class, 'detectMySQL'))->invoke(new MakeDockerfileCommand(), $databases);
    }

    public function testNoDatabaseConfigMeansNoMySqlService(): void
    {
        $this->assertFalse($this->detect([]));
    }

    public function testSqliteAndPostgresAppsGetNoMySqlService(): void
    {
        $this->assertFalse($this->detect(['app_master' => ['type' => 'sqlite', 'name' => 'Database/app.sqlite']]));
        $this->assertFalse($this->detect(['app_master' => ['type' => 'postgres', 'host' => 'db']]));
        $this->assertFalse($this->detect(['cache' => ['type' => 'redis', 'host' => '127.0.0.1']]));
    }

    public function testAMySqlConnectionAddsTheService(): void
    {
        $this->assertTrue($this->detect(['app_master' => ['type' => 'sqlite'], 'reports' => ['type' => 'mysql', 'host' => 'db']]));
    }

    public function testModeSectionsAndDriverKeysAreRead(): void
    {
        $this->assertTrue($this->detect(['prod' => ['app_master' => ['driver' => 'pdo_mysql']]]));
        $this->assertFalse($this->detect(['prod' => ['app_master' => ['type' => 'sqlite']]]));
    }

    public function testComposeTakesNoUnusedQueueFlag(): void
    {
        $this->assertSame(3, (new ReflectionMethod(MakeDockerfileCommand::class, 'buildCompose'))->getNumberOfParameters());
        $this->assertFalse(method_exists(MakeDockerfileCommand::class, 'detectQueue'));
    }
}
