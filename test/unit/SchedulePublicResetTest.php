<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Taphra\Schedule;

/**
 * Schedule::reset() is public API from 1.1.0 (it was @internal in 1.0.2,
 * #22): an app's tests call it in setUp() and tearDown(), as the scheduler
 * guide shows.
 */
#[Group('unit')]
class SchedulePublicResetTest extends TestCase
{
    private ReflectionProperty $instance;
    private mixed $saved;

    /** Keep the process-wide schedule of the other tests aside, and start empty. */
    protected function setUp(): void
    {
        $this->instance = new ReflectionProperty(Schedule::class, 'instance');
        $this->saved    = $this->instance->getValue();
        Schedule::reset();
    }

    /** Leave no task behind, then put the other tests' schedule back. */
    protected function tearDown(): void
    {
        Schedule::reset();
        $this->instance->setValue(null, $this->saved);
    }

    public function testResetIsPartOfThePublicApi(): void
    {
        $method = new ReflectionMethod(Schedule::class, 'reset');
        $this->assertTrue($method->isPublic() && $method->isStatic());
        $this->assertStringNotContainsString('@internal', (string) $method->getDocComment());
    }

    public function testEachTestStartsWithAnEmptySchedule(): void
    {
        $this->assertSame([], Schedule::getInstance()->getTasks());
        Schedule::command('reports:send')->daily()->at('07:00');
        $this->assertSame([['name' => 'reports:send', 'expression' => '0 7 * * *', 'next' => '(cron: 0 7 * * *)']], Schedule::getInstance()->getTasks());
    }

    public function testTheTasksOfTheTestBeforeAreGone(): void
    {
        // Runs after the test above in this class: its task was reset away.
        $this->assertSame([], Schedule::getInstance()->getTasks());

        $ran = false;
        Schedule::call(function () use (&$ran): void { $ran = true; })->everyMinute();
        $this->assertSame(1, Schedule::getInstance()->runDue());
        $this->assertTrue($ran);
    }
}
