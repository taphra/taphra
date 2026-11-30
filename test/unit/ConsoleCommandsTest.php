<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Taphra\Console\Application;
use Taphra\Console\Commands\RouteListCommand;
use Taphra\Console\Commands\ServeCommand;

/**
 * The built-in console commands boot and do what their help says.
 */
#[Group('unit')]
class ConsoleCommandsTest extends TestCase
{
    private function app(): Application
    {
        $app = Application::boot();
        $app->setAutoExit(false);
        return $app;
    }

    public function testApplicationBootsWithTheDevPackageInstalled(): void
    {
        // A dev command without a name used to make every `php taphra`
        // call fail in a dev install.
        $this->assertTrue($this->app()->has('list'));
    }

    public function testEveryShippedCommandHasAName(): void
    {
        // Symfony Console 7 ignores the static $defaultName property, so a
        // command needs #[AsCommand] or setName() to be registered at all.
        $repo  = dirname(__DIR__, 2);
        $files = array_merge(
            glob($repo . '/taphra/src/Console/Commands/*.php') ?: [],
            glob($repo . '/packages/*/src/Console/*.php') ?: [],
            glob($repo . '/packages/*/src/Commands/*.php') ?: []
        );
        $checked = 0;
        foreach ($files as $file) {
            if (!preg_match('/^namespace\s+([^;]+);/m', (string) file_get_contents($file), $m)) {
                continue;
            }
            $class = $m[1] . '\\' . basename($file, '.php');
            if (!class_exists($class) || !is_subclass_of($class, \Symfony\Component\Console\Command\Command::class)) {
                continue;
            }
            $ref  = new ReflectionClass($class);
            $ctor = $ref->getConstructor();
            if ($ref->isAbstract() || ($ctor !== null && $ctor->getNumberOfRequiredParameters() > 0)) {
                continue;
            }
            $this->assertNotSame('', (string) $ref->newInstance()->getName(), "$class has no command name");
            $checked++;
        }
        $this->assertGreaterThan(40, $checked);
    }

    public function testCommandsWithOnlyALegacyDefaultNameStillGetIt(): void
    {
        $command = new class extends \Symfony\Component\Console\Command\Command {
            protected static $defaultName        = 'app:legacy-style';
            protected static $defaultDescription = 'Made by an older make:console';
        };

        Application::applyLegacyName($command);

        $this->assertSame('app:legacy-style', $command->getName());
        $this->assertSame('Made by an older make:console', $command->getDescription());
    }

    public function testMigrateSubCommandsAreRegistered(): void
    {
        $app = $this->app();
        foreach (['migrate', 'migrate:up', 'migrate:down', 'migrate:rollback', 'migrate:reset', 'migrate:status'] as $name) {
            $this->assertTrue($app->has($name), "$name is not registered");
        }
    }

    public function testMigrateDownRunsTheDownSubCommand(): void
    {
        $tester = new CommandTester($this->app()->find('migrate:down'));
        $tester->execute(['--dry-run' => true]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertMatchesRegularExpression(
            '/nothing to roll back|DRY RUN|No migrations to roll back/',
            $tester->getDisplay()
        );
    }

    public function testRouteListShowsRoutesNotEnvironmentSections(): void
    {
        $tester = new CommandTester($this->app()->find('route:list'));
        $tester->execute([]);
        $display = $tester->getDisplay();

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('/index/(.*)', $display);
        $this->assertStringContainsString('index.show', $display);
        foreach (['all', 'dev', 'stg', 'prod', 'names'] as $section) {
            $this->assertDoesNotMatchRegularExpression(
                '/^\|\s*' . $section . '\s*\|/m',
                $display,
                "the '$section' section is listed as a route"
            );
        }
    }

    public function testRouteRowsUnescapeThePattern(): void
    {
        $rows = RouteListCommand::routeRows(\Taphra\Router::getInstance());

        $this->assertContains(['ALL', '/index/(.*)', 'index/%1'], $rows);
    }

    public function testServeUsesTheRouterScript(): void
    {
        $router = ServeCommand::routerScript();
        $this->assertFileExists($router);

        $cmd = ServeCommand::serverCommand('127.0.0.1', 8123, '/srv/app/Static');
        $this->assertStringContainsString('-S ' . escapeshellarg('127.0.0.1') . ':8123', $cmd);
        $this->assertStringContainsString('-t ' . escapeshellarg('/srv/app/Static'), $cmd);
        $this->assertStringEndsWith(escapeshellarg($router), $cmd);
    }

    public function testPreloadScriptLoadsWithoutErrors(): void
    {
        // opcache_compile_file() on every file could not link classes whose
        // parents were not compiled yet; the script now loads classes through
        // the autoloader and leaves out those whose optional dependency is missing.
        $command = new \Taphra\Console\Commands\OptimizeCommand();
        $method  = new ReflectionMethod($command, 'generatePreloadScript');
        $method->invoke($command, new \Symfony\Component\Console\Output\BufferedOutput());
        $script = APP_TMP_PATH . DIRECTORY_SEPARATOR . 'preload.php';

        try {
            $code = (string) file_get_contents($script);
            $this->assertStringNotContainsString('opcache_compile_file', $code);
            $this->assertStringContainsString("'Taphra\\\\FrontController'", $code);

            $proc = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $out  = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($proc), $out);
            $this->assertSame('', trim((string) $out));
        } finally {
            @unlink($script);
        }
    }

    public function testNullLoggingMethodDiscardsLines(): void
    {
        $logging = \Taphra\Config::get('app.logging');
        \Taphra\Config::set('app.logging.method', null);
        try {
            $this->assertInstanceOf(\Taphra\Logger\NullLogger::class, \Taphra\Logger::getInstance('null-method-test'));
        } finally {
            \Taphra\Config::set('app.logging', $logging);
        }
    }

    public function testNoCommandRedefinesAnApplicationOption(): void
    {
        // route:openapi declared --version, which the application owns (-V),
        // so `php taphra route:openapi` stopped with "An option named
        // "version" already exists".
        $app = $this->app();
        foreach ($app->all() as $name => $command) {
            try {
                $command->mergeApplicationDefinition();
                $command->getDefinition();
            } catch (\LogicException $e) {
                $this->fail("$name: " . $e->getMessage());
            }
        }
        $this->assertTrue($app->get('route:openapi')->getDefinition()->hasOption('api-version'));
    }

    public function testRouteOpenApiRuns(): void
    {
        $out    = sys_get_temp_dir() . '/tphr-openapi-' . bin2hex(random_bytes(4)) . '.json';
        $tester = new \Symfony\Component\Console\Tester\ApplicationTester($this->app());
        try {
            $code = $tester->run(['command' => 'route:openapi', '--format' => 'json', '--output' => $out, '--api-version' => '2.1.0']);
            $this->assertSame(0, $code, $tester->getDisplay());
            if (is_file($out)) {
                $this->assertSame('2.1.0', json_decode((string) file_get_contents($out), true)['info']['version'] ?? null);
            }
        } finally {
            if (is_file($out)) {
                unlink($out);
            }
        }
    }
}
