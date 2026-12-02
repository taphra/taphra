<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Taphra\Schedule;

/** A module that defines its tasks the way the scheduler guide shows. */
class ScheduleResetFixGoalsModule
{
    /** Two tasks, added with the static Schedule:: calls. */
    public static function schedule(Schedule $schedule): void
    {
        Schedule::command('goals:sync')->hourly();
        Schedule::call(static fn () => null)->daily()->at('06:00');
    }
}

/**
 * Regression tests for #22: Schedule::command() and Schedule::call() always
 * add to the process-wide schedule (Schedule::getInstance()), so a test of a
 * module's schedule() method could not start from an empty schedule or keep
 * its tasks from leaking into the next test, short of reflection.
 * Schedule::reset() (public API from 1.1.0) forgets that schedule.
 */
#[Group('unit')]
class ScheduleResetFixTest extends TestCase
{
    private ReflectionProperty $instance;
    private mixed $saved;

    /** Keep the process-wide schedule of the other tests aside. */
    protected function setUp(): void
    {
        $this->instance = new ReflectionProperty(Schedule::class, 'instance');
        $this->saved    = $this->instance->getValue();
    }

    /** Put it back. */
    protected function tearDown(): void
    {
        $this->instance->setValue(null, $this->saved);
    }

    public function testResetStartsAnEmptySchedule(): void
    {
        Schedule::command('cache:clear')->daily();
        $before = Schedule::getInstance();
        $this->assertNotSame([], $before->getTasks());

        Schedule::reset();

        $this->assertNotSame($before, Schedule::getInstance());
        $this->assertSame([], Schedule::getInstance()->getTasks());
        $this->assertSame([], Schedule::getInstance()->getFailures());
    }

    public function testAModulesScheduleCanBeTestedAgainstAFreshSchedule(): void
    {
        Schedule::command('left:over')->everyMinute();   // from an earlier test

        Schedule::reset();
        ScheduleResetFixGoalsModule::schedule(Schedule::getInstance());

        $tasks = Schedule::getInstance()->getTasks();
        $this->assertCount(2, $tasks);
        $this->assertSame(['0 * * * *', '0 6 * * *'], array_column($tasks, 'expression'));

        // And nothing is left behind for the next test.
        Schedule::reset();
        $this->assertSame([], Schedule::getInstance()->getTasks());
    }

    public function testTasksOfAResetScheduleNoLongerRun(): void
    {
        $ran = false;
        Schedule::call(function () use (&$ran): void { $ran = true; })->everyMinute();

        Schedule::reset();
        $count = Schedule::getInstance()->runDue();

        $this->assertFalse($ran);
        $this->assertSame(0, $count);
    }
}
