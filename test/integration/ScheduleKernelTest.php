<?php

require_once __DIR__ . '/ScratchApp.php';

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * `php taphra schedule:run` and `schedule:list` take the tasks from
 * app/Console/Kernel.php, whether it is a Kernel class with a schedule()
 * method (in the app's namespace, or global in an app without one) or a
 * plain file of Schedule:: calls.
 */
#[Group('integration')]
class ScheduleKernelTest extends TestCase
{
    private static ?ScratchApp $app = null;

    /** A due task and one that is never due (there is no 31 February). */
    private const TASKS = <<<'PHP'
        Schedule::call(function (): void { file_put_contents(APP_TMP_PATH . '/due.txt', 'ran'); })->everyMinute();
        Schedule::call(function (): void { file_put_contents(APP_TMP_PATH . '/not-due.txt', 'ran'); })->cron('0 0 31 2 *');
PHP;

    public static function setUpBeforeClass(): void
    {
        self::$app = new ScratchApp('schedule');
    }

    public static function tearDownAfterClass(): void
    {
        self::$app?->remove();
        self::$app = null;
    }

    protected function setUp(): void
    {
        foreach (['due.txt', 'not-due.txt'] as $marker) {
            @unlink(self::$app->root . '/app/tmp/' . $marker);
        }
    }

    /** Run schedule:run, check that only the due task ran, and return schedule:list's output. */
    private function runAndList(?string $namespace = null): string
    {
        $index = self::$app->read('app/Static/indexcommon.php');
        $index = preg_replace('~^<\?php\n(define\(\'APP_NAMESPACE\'[^\n]*\n)?~', '<?php' . "\n", $index, 1);
        if ($namespace !== null) {
            $index = preg_replace('~^<\?php\n~', "<?php\ndefine('APP_NAMESPACE', " . var_export($namespace, true) . ");\n", $index, 1);
        }
        self::$app->write('app/Static/indexcommon.php', $index);

        [$out, $code] = self::$app->taphra(['schedule:run']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('1 task(s) ran.', $out);
        $this->assertFileExists(self::$app->root . '/app/tmp/due.txt', $out);
        $this->assertFileDoesNotExist(self::$app->root . '/app/tmp/not-due.txt', $out);

        [$list, $code] = self::$app->taphra(['schedule:list']);
        $this->assertSame(0, $code, $list);
        return $list;
    }

    public function testAKernelClassInTheAppNamespaceDefinesTheTasks(): void
    {
        self::$app->write('app/Console/Kernel.php', "<?php\nnamespace App\\Console;\n\nuse Taphra\\Schedule;\n\n"
            . "class Kernel\n{\n    public static function schedule(): void\n    {\n" . self::TASKS . "\n    }\n}\n");

        $list = $this->runAndList();
        $this->assertStringContainsString('* * * * *', $list);
        $this->assertStringContainsString('0 0 31 2 *', $list);
        $this->assertStringNotContainsString('No scheduled tasks', $list);
    }

    public function testAKernelInAnotherAppNamespaceMayTakeTheSchedule(): void
    {
        self::$app->write('app/Console/Kernel.php', "<?php\nnamespace Acme\\Console;\n\nuse Taphra\\Schedule;\n\n"
            . "class Kernel\n{\n    protected function schedule(Schedule \$schedule): void\n    {\n" . self::TASKS . "\n    }\n}\n");

        $this->assertStringContainsString('0 0 31 2 *', $this->runAndList('Acme'));
    }

    public function testAGlobalKernelInAnAppWithoutANamespace(): void
    {
        self::$app->write('app/Console/Kernel.php', "<?php\nuse Taphra\\Schedule;\n\n"
            . "class Kernel\n{\n    public function schedule(): void\n    {\n" . self::TASKS . "\n    }\n}\n");

        $this->assertStringContainsString('0 0 31 2 *', $this->runAndList(''));
    }

    public function testAPlainFileOfScheduleCallsStillWorks(): void
    {
        self::$app->write('app/Console/Kernel.php', "<?php\nuse Taphra\\Schedule;\n\n" . self::TASKS . "\n");

        $this->assertStringContainsString('0 0 31 2 *', $this->runAndList());
    }
}
