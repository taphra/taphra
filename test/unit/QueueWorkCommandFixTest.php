<?php

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Taphra\Console\Commands\QueueWorkCommand;

/**
 * queue:work exited with 0 when it could not connect to the queue, so a
 * process supervisor saw a clean stop and did not report or retry it. It
 * now exits with FAILURE.
 */
class QueueWorkCommandFixTest extends TestCase
{
    protected function tearDown(): void
    {
        // The worker installs SIGTERM and SIGINT handlers in this process.
        if (function_exists('pcntl_signal')) {
            pcntl_signal(SIGTERM, SIG_DFL);
            pcntl_signal(SIGINT, SIG_DFL);
        }
    }

    public function testAQueueThatCannotBeReachedFails(): void
    {
        $tester = new CommandTester(new QueueWorkCommand());
        $code   = $tester->execute(['queue' => 'emails', '--connection' => 'no_such_connection_fix']);

        $this->assertSame(Command::FAILURE, $code);
        $this->assertStringContainsString("Cannot connect to queue 'no_such_connection_fix'", $tester->getDisplay());
    }
}
