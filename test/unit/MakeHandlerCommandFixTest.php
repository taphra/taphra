<?php

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Taphra\Bus\CommandBus;
use Taphra\Bus\QueryBus;
use Taphra\Console\Commands\MakeHandlerCommand;

/**
 * `make:handler GetUser --query` wrote App\QueryHandlers\GetUserHandler, but
 * QueryBus looks for App\QueryHandlers\GetUserQueryHandler (its documented
 * convention), so the generated handler was never found. make:handler
 * --query now writes <Name>QueryHandler.
 */
class MakeHandlerCommandFixTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/tphr-handler-fix-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*/*.php') ?: [] as $file) {
            unlink($file);
        }
        foreach (glob($this->dir . '/*', GLOB_ONLYDIR) ?: [] as $sub) {
            rmdir($sub);
        }
        rmdir($this->dir);
    }

    private static function ns(): string
    {
        return defined('APP_NAMESPACE') ? (string) APP_NAMESPACE : '';
    }

    /** Declare $class (fully qualified) as an empty class. */
    private static function declareClass(string $class): void
    {
        $pos = strrpos($class, '\\');
        eval($pos === false
            ? "class {$class} {}"
            : 'namespace ' . substr($class, 0, $pos) . '; class ' . substr($class, $pos + 1) . ' {}');
    }

    public function testAQueryHandlerIsFoundByQueryBus(): void
    {
        $name   = 'FixProbe' . bin2hex(random_bytes(3));
        $tester = new CommandTester(new MakeHandlerCommand($this->dir));

        $this->assertSame(Command::SUCCESS, $tester->execute(['name' => $name, '--query' => true]), $tester->getDisplay());
        $file = $this->dir . "/QueryHandlers/{$name}QueryHandler.php";
        $this->assertFileExists($file);

        $ns    = self::ns();
        $query = ($ns !== '' ? $ns . '\\Queries\\' : '') . $name . 'Query';
        self::declareClass($query);
        require $file;

        $bus = new QueryBus();
        $bus->setHandlerNamespace($ns !== '' ? $ns . '\\QueryHandlers' : '');
        $this->assertNull($bus->query(new $query()), 'the generated handler ran');
    }

    public function testACommandHandlerKeepsItsName(): void
    {
        $name   = 'FixProbe' . bin2hex(random_bytes(3));
        $tester = new CommandTester(new MakeHandlerCommand($this->dir));

        $this->assertSame(Command::SUCCESS, $tester->execute(['name' => $name]), $tester->getDisplay());
        $file = $this->dir . "/Handlers/{$name}Handler.php";
        $this->assertFileExists($file);

        $ns      = self::ns();
        $command = ($ns !== '' ? $ns . '\\Commands\\' : '') . $name . 'Command';
        self::declareClass($command);
        require $file;

        $bus = new CommandBus();
        $bus->setHandlerNamespace($ns !== '' ? $ns . '\\Handlers' : '');
        $this->assertNull($bus->dispatch(new $command()));
    }
}
