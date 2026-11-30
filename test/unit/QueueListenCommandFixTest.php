<?php

use PHPUnit\Framework\TestCase;
use Taphra\Console\Commands\QueueListenCommand;

/**
 * queue:listen restarted after a file change by starting
 * `php taphra queue:listen ... > /dev/null 2>&1 &` and exiting: the new
 * listener ran detached with its output thrown away, and Ctrl+C no longer
 * stopped it. It is now started in the foreground (pcntl_exec() replaces the
 * process, or it runs as a child) with these arguments, nothing that sends
 * it to the background or discards its output.
 */
class QueueListenCommandFixTest extends TestCase
{
    public function testTheRestartedListenerGetsTheSameQueueAndSleepAndStaysInTheForeground(): void
    {
        $args = QueueListenCommand::restartArguments('/srv/app/taphra', 'emails', 2);

        $this->assertSame(['/srv/app/taphra', 'queue:listen', 'emails', '--sleep=2'], $args);
        foreach ($args as $arg) {
            $this->assertStringNotContainsString('&', $arg);
            $this->assertStringNotContainsString('/dev/null', $arg);
        }
    }
}
