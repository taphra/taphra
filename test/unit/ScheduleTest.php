<?php

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Taphra\Console\Commands\ScheduleRunCommand;
use Taphra\Logger;
use Taphra\Logger\AbstractLogger;
use Taphra\Schedule;
use Taphra\ScheduledTask;
use Taphra\TaphraException;

class ScheduleTestCapturingLogger extends AbstractLogger
{
    public array $lines = [];
    public function write(string $message): bool { $this->lines[] = $message; return true; }
}

/**
 * A task that throws is logged and reported; the other due tasks still run,
 * and schedule:run exits non-zero naming the tasks that failed.
 */
class ScheduleTest extends TestCase
{
    private ReflectionProperty $scheduleInstance;
    private mixed $savedSchedule;
    private ReflectionProperty $loggerInstances;
    private mixed $savedLoggers;
    private ScheduleTestCapturingLogger $log;

    protected function setUp(): void
    {
        $this->scheduleInstance = new ReflectionProperty(Schedule::class, 'instance');
        $this->savedSchedule    = $this->scheduleInstance->getValue();
        $this->scheduleInstance->setValue(null, null);

        $this->loggerInstances = new ReflectionProperty(Logger::class, 'instance');
        $this->savedLoggers    = $this->loggerInstances->getValue();
        $this->log             = new ScheduleTestCapturingLogger();
        $this->loggerInstances->setValue(null, ['app' => $this->log]);
    }

    protected function tearDown(): void
    {
        $this->scheduleInstance->setValue(null, $this->savedSchedule);
        $this->loggerInstances->setValue(null, $this->savedLoggers);
    }

    public function testAFailingTaskDoesNotStopTheOtherDueTasks(): void
    {
        $ran = [];
        Schedule::call(function () use (&$ran) { $ran[] = 'first'; })->everyMinute();
        Schedule::call(function () { throw new RuntimeException('boom'); })->everyMinute();
        Schedule::call(function () use (&$ran) { $ran[] = 'last'; })->everyMinute();

        $output = new BufferedOutput();
        $count  = Schedule::getInstance()->runDue($output);

        $this->assertSame(3, $count);
        $this->assertSame(['first', 'last'], $ran);

        $failures = Schedule::getInstance()->getFailures();
        $this->assertCount(1, $failures);
        $this->assertStringContainsString('ScheduleTest.php:', $failures[0]['task']);
        $this->assertStringContainsString('RuntimeException: boom', $failures[0]['message']);
        $this->assertInstanceOf(RuntimeException::class, $failures[0]['exception']);
        $this->assertStringContainsString('Failed', $output->fetch());

        $this->assertCount(1, $this->log->lines);
        $line = json_decode($this->log->lines[0], true);
        $this->assertSame(Logger::TYPE_ERROR, $line['type']);
        $this->assertSame('Schedule', $line['cat']);
        $this->assertStringContainsString('boom', json_encode($line));
    }

    public function testAnErrorIsCaughtLikeAnException(): void
    {
        $ran = false;
        Schedule::call(function () { strlen(); })->everyMinute();
        Schedule::call(function () use (&$ran) { $ran = true; })->everyMinute();

        Schedule::getInstance()->runDue();

        $this->assertTrue($ran);
        $this->assertInstanceOf(ArgumentCountError::class, Schedule::getInstance()->getFailures()[0]['exception']);
    }

    public function testEachRunStartsWithNoFailures(): void
    {
        $fail = true;
        Schedule::call(function () use (&$fail) { if ($fail) { throw new RuntimeException('once'); } })->everyMinute();

        Schedule::getInstance()->runDue();
        $this->assertCount(1, Schedule::getInstance()->getFailures());

        $fail = false;
        Schedule::getInstance()->runDue();
        $this->assertSame([], Schedule::getInstance()->getFailures());
    }

    public function testScheduleRunExitsNonZeroAndNamesTheFailedTasks(): void
    {
        $ran = false;
        Schedule::call(function () { throw new RuntimeException('disk full'); })->everyMinute();
        Schedule::call(function () use (&$ran) { $ran = true; })->everyMinute();

        $tester = new CommandTester(new ScheduleRunCommand());
        $status = $tester->execute([]);
        $display = $tester->getDisplay();

        $this->assertTrue($ran);
        $this->assertSame(1, $status);
        $this->assertStringContainsString('2 task(s) ran', $display);
        $this->assertStringContainsString('1 of 2 task(s) failed', $display);
        $this->assertStringContainsString('ScheduleTest.php:', $display);
        $this->assertStringContainsString('disk full', $display);
    }

    public function testScheduleRunSucceedsWhenEveryTaskPasses(): void
    {
        Schedule::call(function () {})->everyMinute();

        $tester = new CommandTester(new ScheduleRunCommand());
        $this->assertSame(0, $tester->execute([]));
        $this->assertStringContainsString('1 task(s) ran', $tester->getDisplay());
    }

    public function testACommandThatExitsNonZeroFails(): void
    {
        $task = new class('report:daily', null) extends ScheduledTask {
            protected function commandLine(): string
            {
                return escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('exit(3);');
            }
        };

        $this->expectException(TaphraException::class);
        $this->expectExceptionMessage("'report:daily' exited with code 3");
        $task->run();
    }

    public function testTasksAreDescribedByCommandOrWhereTheCallableIsDefined(): void
    {
        $this->assertSame('cache:clear', (new ScheduledTask('cache:clear', null))->describe());
        $this->assertSame('closure in ScheduleTest.php:' . __LINE__, (new ScheduledTask('[callable]', function () {}))->describe());
        $this->assertSame(self::class . '::helper', (new ScheduledTask('[callable]', [$this, 'helper']))->describe());
        $this->assertSame('strtoupper', (new ScheduledTask('[callable]', 'strtoupper'))->describe());
    }

    public function helper(): void {}
}
