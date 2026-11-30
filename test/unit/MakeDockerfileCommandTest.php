<?php

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Yaml\Yaml;
use Taphra\Console\Commands\MakeDockerfileCommand;

/**
 * Final review: make:dockerfile published MySQL (3306) and the app (8080) on
 * every interface, with the password "secret". The app is published on
 * 127.0.0.1 only, the database and Redis not at all, and the database
 * password is a random DB_PASSWORD kept in .env.
 */
class MakeDockerfileCommandTest extends TestCase
{
    private function call(string $method, mixed ...$args): mixed
    {
        return (new ReflectionMethod(MakeDockerfileCommand::class, $method))->invoke(new MakeDockerfileCommand(), ...$args);
    }

    public function testComposePublishesTheAppOnLoopbackOnlyAndNeitherDatabaseNorRedis(): void
    {
        $yaml    = (string) $this->call('buildCompose', 'shop', true, true, false);
        $compose = Yaml::parse($yaml);

        $this->assertSame(['127.0.0.1:8080:8080'], $compose['services']['app']['ports']);
        $this->assertArrayNotHasKey('ports', $compose['services']['db']);
        $this->assertArrayNotHasKey('ports', $compose['services']['redis']);
        $this->assertStringNotContainsString('secret', $yaml);
        $this->assertArrayNotHasKey('MYSQL_ROOT_PASSWORD', $compose['services']['db']['environment']);
        $this->assertSame('${DB_PASSWORD:?set DB_PASSWORD in .env}', $compose['services']['db']['environment']['MYSQL_PASSWORD']);
        $this->assertSame(['db', 'redis'], array_keys($compose['services']['app']['depends_on']));
    }

    public function testDatabasePasswordIsRandomAndKeptInDotEnv(): void
    {
        $dir = sys_get_temp_dir() . '/tphr-dockerfile-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $env = $dir . '/.env';
        try {
            file_put_contents($env, "APP_SECRET_KEY=abc\nDB_PASSWORD=\n");
            $this->assertTrue($this->call('ensureDatabasePassword', $env, new BufferedOutput()));
            $this->assertMatchesRegularExpression('~\AAPP_SECRET_KEY=abc\nDB_PASSWORD=[0-9a-f]{32}\n\z~', (string) file_get_contents($env));
            $first = (string) file_get_contents($env);

            // A second run keeps it.
            $this->assertTrue($this->call('ensureDatabasePassword', $env, new BufferedOutput()));
            $this->assertSame($first, (string) file_get_contents($env));

            // No .env yet: one is created.
            unlink($env);
            $this->assertTrue($this->call('ensureDatabasePassword', $env, new BufferedOutput()));
            $this->assertMatchesRegularExpression('~\ADB_PASSWORD=[0-9a-f]{32}\n\z~', (string) file_get_contents($env));
            $this->assertNotSame(substr($first, -33), substr((string) file_get_contents($env), -33), 'a new random value');
        } finally {
            @unlink($env);
            rmdir($dir);
        }
    }
}
