<?php

use PHPUnit\Framework\TestCase;
use Taphra\Ai\Builder\TokenTracker;

/**
 * TokenTracker::formatDuration() with a duration of a minute or more that
 * has a fraction: the seconds are whole, and no deprecation is raised
 * (PHP 8.1+ deprecates the implicit float to int conversion of %).
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('ai-builder')]
class TokenTrackerFixTest extends TestCase
{
    public function testFormatDurationOfAFractionalMinuteRaisesNoDeprecation(): void
    {
        $raised = [];
        set_error_handler(static function (int $level, string $message) use (&$raised): bool {
            $raised[] = $message;
            return true;
        });
        try {
            $shown = TokenTracker::formatDuration(75.5);
        } finally {
            restore_error_handler();
        }

        $this->assertSame('1m 15s', $shown);
        $this->assertSame([], $raised);
    }

    public function testFormatDurationKeepsTheShortAndWholeForms(): void
    {
        $this->assertSame('42.3s', TokenTracker::formatDuration(42.25));
        $this->assertSame('2m 5s', TokenTracker::formatDuration(125.0));
    }
}
