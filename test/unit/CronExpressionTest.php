<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Taphra\CronExpression;
use Taphra\ScheduledTask;

/**
 * Cron expressions follow crontab(5): lists, ranges, steps over * and over
 * ranges, month and day names, 7 as Sunday, and the day-of-month OR
 * day-of-week rule. Malformed fields throw instead of matching silently.
 */
class CronExpressionTest extends TestCase
{
    /** expression, time (Y-m-d H:i), expected match. 2026-11-30 is a Monday. */
    public static function matchCases(): array
    {
        return [
            // steps over a range: 1, 3, 5, 7, 9
            ['1-10/2 * * * *', '2026-11-30 10:01', true],
            ['1-10/2 * * * *', '2026-11-30 10:03', true],
            ['1-10/2 * * * *', '2026-11-30 10:09', true],
            ['1-10/2 * * * *', '2026-11-30 10:02', false],
            ['1-10/2 * * * *', '2026-11-30 10:10', false],
            ['1-10/2 * * * *', '2026-11-30 10:11', false],
            // steps over *
            ['*/15 * * * *', '2026-11-30 10:00', true],
            ['*/15 * * * *', '2026-11-30 10:45', true],
            ['*/15 * * * *', '2026-11-30 10:05', false],
            // a list mixing a value and a stepped range: 5, 10, 15, 20
            ['5,10-20/5 * * * *', '2026-11-30 10:05', true],
            ['5,10-20/5 * * * *', '2026-11-30 10:15', true],
            ['5,10-20/5 * * * *', '2026-11-30 10:20', true],
            ['5,10-20/5 * * * *', '2026-11-30 10:06', false],
            ['5,10-20/5 * * * *', '2026-11-30 10:12', false],
            ['5,10-20/5 * * * *', '2026-11-30 10:25', false],
            // a step from a start value to the end of the field: 5, 20, 35, 50
            ['5/15 * * * *', '2026-11-30 10:50', true],
            ['5/15 * * * *', '2026-11-30 10:00', false],
            // single values, extra whitespace
            ['30 * * * *', '2026-11-30 10:30', true],
            ['30 * * * *', '2026-11-30 10:31', false],
            ['  */15   *  * * *  ', '2026-11-30 10:30', true],
            // hours: 9, 13, 17
            ['0 9-17/4 * * *', '2026-11-30 13:00', true],
            ['0 9-17/4 * * *', '2026-11-30 11:00', false],
            ['0 9-17/4 * * *', '2026-11-30 21:00', false],
            ['0 */6 * * *', '2026-11-30 00:00', true],
            ['0 */6 * * *', '2026-11-30 07:00', false],
            // day of month starts at 1: */15 is 1, 16, 31
            ['0 0 */15 * *', '2026-12-01 00:00', true],
            ['0 0 */15 * *', '2026-11-16 00:00', true],
            ['0 0 */15 * *', '2026-11-15 00:00', false],
            ['0 0 1,15 * *', '2026-11-15 00:00', true],
            ['0 0 1,15 * *', '2026-11-16 00:00', false],
            // month starts at 1: */3 is 1, 4, 7, 10
            ['0 0 1 */3 *', '2026-04-01 00:00', true],
            ['0 0 1 */3 *', '2026-10-01 00:00', true],
            ['0 0 1 */3 *', '2026-03-01 00:00', false],
            ['0 0 1 */3 *', '2026-12-01 00:00', false],
            ['0 0 1 JAN,jul *', '2026-07-01 00:00', true],
            ['0 0 1 JAN,jul *', '2026-06-01 00:00', false],
            ['0 0 1 FEB-APR *', '2026-03-01 00:00', true],
            // day of week: 0 and 7 are Sunday, names work in ranges and steps
            ['0 0 * * 1-5', '2026-11-30 00:00', true],
            ['0 0 * * 1-5', '2026-11-29 00:00', false],
            ['0 0 * * 7', '2026-11-29 00:00', true],
            ['0 0 * * 0', '2026-11-29 00:00', true],
            ['0 0 * * 5-7', '2026-11-29 00:00', true],
            ['0 0 * * MON-FRI/2', '2026-11-30 00:00', true],
            ['0 0 * * MON-FRI/2', '2026-12-01 00:00', false],
            // both day fields restricted: either one matches (the 13th or a Friday)
            ['0 0 13 * 5', '2026-12-13 00:00', true],
            ['0 0 13 * 5', '2026-12-04 00:00', true],
            ['0 0 13 * 5', '2026-11-30 00:00', false],
            // a day field starting with *: both must match (odd days that are Mondays)
            ['0 0 */2 * 1', '2026-11-23 00:00', true],
            ['0 0 */2 * 1', '2026-11-30 00:00', false],
            ['0 0 */2 * 1', '2026-11-29 00:00', false],
            // every field at once
            ['15 8 1 1 *', '2026-01-01 08:15', true],
            ['15 8 1 1 *', '2026-01-01 08:16', false],
        ];
    }

    #[DataProvider('matchCases')]
    public function testMatches(string $expression, string $at, bool $expected): void
    {
        $time = new DateTime($at);
        $this->assertSame($expected, (new CronExpression($expression))->matches($time), "$expression at $at");
    }

    public static function malformedCases(): array
    {
        return [
            'empty'               => [''],
            'four fields'         => ['* * * *'],
            'six fields'          => ['* * * * * *'],
            'macro'               => ['@daily'],
            'minute too high'     => ['60 * * * *'],
            'hour too high'       => ['* 24 * * *'],
            'day of month zero'   => ['* * 0 * *'],
            'day of month 32'     => ['* * 32 * *'],
            'month zero'          => ['* * * 0 *'],
            'month 13'            => ['* * * 13 *'],
            'day of week 8'       => ['* * * * 8'],
            'zero step'           => ['*/0 * * * *'],
            'empty step'          => ['*/ * * * *'],
            'two steps'           => ['*/2/3 * * * *'],
            'reversed range'      => ['10-5 * * * *'],
            'three-part range'    => ['1-2-3 * * * *'],
            'empty list item'     => ['1,,2 * * * *'],
            'trailing comma'      => ['1, * * * *'],
            'negative'            => ['-1 * * * *'],
            'decimal'             => ['1.5 * * * *'],
            'letters'             => ['a * * * *'],
            'question mark'       => ['? * * * *'],
            'month name minute'   => ['JAN * * * *'],
            'unknown month name'  => ['* * * FOO *'],
            'long day name'       => ['* * * * MONDAY'],
            'step over star-step' => ['*/5-10 * * * *'],
        ];
    }

    #[DataProvider('malformedCases')]
    public function testMalformedExpressionsThrow(string $expression): void
    {
        $this->expectException(InvalidArgumentException::class);
        new CronExpression($expression);
    }

    public function testTheErrorNamesTheFieldAndTheProblem(): void
    {
        try {
            new CronExpression('0 0 1-10/0 * *');
            $this->fail('a zero step should throw');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('day of month', $e->getMessage());
            $this->assertStringContainsString('1-10/0', $e->getMessage());
        }
    }

    public function testScheduledTaskUsesCronSemantics(): void
    {
        $task = (new ScheduledTask('report', null))->cron('1-10/2 * * * *');
        $this->assertTrue($task->isDue(new DateTime('2026-11-30 10:03')));
        $this->assertFalse($task->isDue(new DateTime('2026-11-30 10:02')));
    }

    public function testScheduledTaskRejectsAMalformedExpressionWhenItIsSet(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ScheduledTask('report', null))->cron('*/0 * * * *');
    }

    public function testAtSetsTheTimeAndRejectsAnInvalidOne(): void
    {
        $task = (new ScheduledTask('report', null))->daily()->at('08:30');
        $this->assertSame('30 8 * * *', $task->toArray()['expression']);
        $this->assertTrue($task->isDue(new DateTime('2026-11-30 08:30')));

        $this->expectException(InvalidArgumentException::class);
        (new ScheduledTask('report', null))->daily()->at('25:00');
    }
}
