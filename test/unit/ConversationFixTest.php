<?php

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Conversation history trimming when only system messages are left over the
 * token budget: they are kept and trimming stops. It used to loop forever,
 * so the scenario runs in a child process with a timeout.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
class ConversationFixTest extends TestCase
{
    public function testTrimmingStopsWhenOnlySystemMessagesRemain(): void
    {
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        $code = 'require ' . var_export($autoload, true) . ';'
            . '$c = new Taphra\Ai\Conversation("conversation-fix-test", "memory", 10);'
            . '$c->addSystemMessage(str_repeat("a", 100));'
            . '$c->addMessage("system", "a second system message");'
            . '$c->addUserMessage("hello");'
            . 'echo json_encode(array_column($c->getMessages(), "role"));';

        $process = new Process([PHP_BINARY, '-r', $code], null, null, null, 20);
        try {
            $process->run();
        } catch (ProcessTimedOutException $e) {
            $this->fail('Trimming the history never ended.');
        }

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame('["system","system"]', trim($process->getOutput()));
    }
}
