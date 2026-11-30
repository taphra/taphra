<?php

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Taphra\Ai\AI;
use Taphra\Ai\AiConfig;
use Taphra\Console\Commands\AiBuildCommand;

require_once __DIR__ . '/BuilderTestSupport.php';

/**
 * In ai:build, the answer typed after /receipt was only checked for /exit:
 * /rollback and exit were sent to the agent as a new request. /receipt now
 * asks again and the answer is read like any other.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('ai-builder')]
class AiBuildCommandFixTest extends TestCase
{
    private BuilderFixture $fx;
    private array $aiConfig;
    private ScriptedProvider $provider;

    protected function setUp(): void
    {
        $this->aiConfig = AiConfig::snapshot();
        $this->fx = new BuilderFixture();
        file_put_contents($this->fx->root . '/app/Config/ai.yml', "default_provider: builderfake\n");
        AI::reset();
        $this->provider = BuilderfakeProvider::$shared = new ScriptedProvider([
            ScriptedProvider::plan(),
            ScriptedProvider::toolCalls([['create_file', ['path' => 'app/Controllers/PostController.class.php', 'content' => "<?php\n"]]]),
            ScriptedProvider::text('Built.'),
        ]);
    }

    protected function tearDown(): void
    {
        AiConfig::restore($this->aiConfig);
        AI::reset();
        BuilderfakeProvider::$shared = null;
        $this->fx->cleanup();
    }

    /** @param list<string> $inputs  plan answer, write approval, then the session prompts */
    private function build(array $inputs): CommandTester
    {
        $app = new Application();
        $app->add(new AiBuildCommand($this->fx->root));
        $tester = new CommandTester($app->find('ai:build'));
        $tester->setInputs($inputs);
        $tester->execute(['description' => 'a posts page', '--provider' => 'builderfake'], ['interactive' => true]);
        return $tester;
    }

    public function testRollbackAfterReceiptRollsBack(): void
    {
        $tester = $this->build(['yes', 'y', '/receipt', '/rollback', 'y']);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('Session receipt:', $tester->getDisplay());
        $this->assertStringContainsString('Rollback complete.', $tester->getDisplay());
        $this->assertFileDoesNotExist($this->fx->root . '/app/Controllers/PostController.class.php');
        $this->assertCount(3, $this->provider->calls, '/rollback was not sent to the agent');
    }

    public function testExitAfterReceiptEndsTheSession(): void
    {
        $tester = $this->build(['yes', 'y', '/receipt', 'exit']);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('Done!', $tester->getDisplay());
        $this->assertFileExists($this->fx->root . '/app/Controllers/PostController.class.php');
        $this->assertCount(3, $this->provider->calls, 'exit was not sent to the agent');
    }

    public function testReceiptCanBeAskedTwice(): void
    {
        $tester = $this->build(['yes', 'y', '/receipt', '/receipt', '/exit']);

        $this->assertSame(2, substr_count($tester->getDisplay(), 'Session receipt:'));
        $this->assertCount(3, $this->provider->calls);
    }
}
