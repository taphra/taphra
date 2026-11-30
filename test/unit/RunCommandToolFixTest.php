<?php

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Taphra\Ai\Builder\AppBuilder;
use Taphra\Ai\Builder\CommandPolicy;
use Taphra\Ai\Builder\ConsoleApprover;
use Taphra\Ai\Builder\ProjectSandbox;
use Taphra\Ai\Builder\TokenTracker;
use Taphra\Ai\Builder\Tools\RunCommandTool;

require_once __DIR__ . '/BuilderTestSupport.php';

/**
 * run_command and make:* generators: a generator creates files, so it runs
 * only after the same approval as a file write. A refused approval runs
 * nothing (so nothing is written), a non-interactive session refuses it
 * unless --dontaskforpermissions is given, and an approved run lists the
 * files the generator created. Generators used to be allow-listed and ran
 * without any approval.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('ai-builder')]
class RunCommandToolFixTest extends TestCase
{
    private BuilderFixture $fx;

    protected function setUp(): void
    {
        $this->fx = new BuilderFixture();
        $this->fx->installFakeCli();
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    private function controllerFile(): string
    {
        return $this->fx->root . '/app/Controllers/PostController.class.php';
    }

    private function io(string $answers = '', ?BufferedOutput $output = null): SymfonyStyle
    {
        $input = new ArrayInput([]);
        $input->setStream(fopen('data://text/plain,' . rawurlencode($answers), 'r'));
        return new SymfonyStyle($input, $output ?? new BufferedOutput());
    }

    public function testAGeneratorAsksLikeAFileWriteAndARefusalWritesNothing(): void
    {
        $asked = [];
        $tool  = new RunCommandTool($this->fx->root, function (string $message) use (&$asked): bool {
            $asked[] = $message;
            return false;
        });

        $result = $tool->execute(['command' => 'make:controller Post']);

        $this->assertStringContainsString('was not approved', $result['error'] ?? '', json_encode($result));
        $this->assertCount(1, $asked);
        $this->assertStringStartsWith('Create files with a Taphra generator: ', $asked[0]);
        $this->assertStringContainsString('make:controller Post', $asked[0]);
        $this->assertSame([], $this->fx->calls(), 'the generator did not run');
        $this->assertFileDoesNotExist($this->controllerFile());
    }

    public function testAGeneratorUsesTheFileWriteApprovalNotTheCommandApproval(): void
    {
        $commandAsked = 0;
        $writeAsked   = 0;
        $tool = new RunCommandTool(
            $this->fx->root,
            function () use (&$commandAsked): bool { $commandAsked++; return true; },
            [],
            [],
            30,
            function () use (&$writeAsked): bool { $writeAsked++; return false; }
        );

        $result = $tool->execute(['command' => 'php taphra make:controller Post']);

        $this->assertArrayHasKey('error', $result);
        $this->assertSame(0, $commandAsked, 'an allow-listed generator needs no command approval');
        $this->assertSame(1, $writeAsked);
        $this->assertFileDoesNotExist($this->controllerFile());
    }

    public function testAnApprovedGeneratorRunsAndListsTheFilesItCreated(): void
    {
        $tool = new RunCommandTool($this->fx->root, fn(): bool => true);

        $result = $tool->execute(['command' => 'make:controller Post']);

        $this->assertSame(0, $result['exit_code'] ?? null, json_encode($result));
        $this->assertSame(['app/Controllers/PostController.class.php'], $result['files_created'] ?? null);
        $this->assertFileExists($this->controllerFile());
    }

    public function testANonInteractiveSessionRunsNoGeneratorUnlessPermissionsAreSkipped(): void
    {
        $noInteraction = new ConsoleApprover($this->io(), false, false);
        $result = (new RunCommandTool($this->fx->root, $noInteraction->forCommands()))->execute(['command' => 'make:controller Post']);
        $this->assertStringContainsString('was not approved', $result['error'] ?? '', json_encode($result));
        $this->assertSame([], $this->fx->calls());
        $this->assertFileDoesNotExist($this->controllerFile());

        $dontAsk = new ConsoleApprover($this->io(), true, false);
        $result  = (new RunCommandTool($this->fx->root, $dontAsk->forCommands()))->execute(['command' => 'make:controller Post']);
        $this->assertSame(0, $result['exit_code'] ?? null, json_encode($result));
        $this->assertFileExists($this->controllerFile());
    }

    public function testYesToAllFileChangesCoversGeneratorsButNotOtherCommands(): void
    {
        $this->fx->installFakePrograms('mytool');
        $output   = new BufferedOutput();
        $approver = new ConsoleApprover($this->io("a\n", $output), false, true);
        $this->assertTrue(($approver->forWrites())('Create app/Controllers/Other.class.php'));

        $tool = new RunCommandTool($this->fx->root, $approver->forCommands());
        $generator = $tool->execute(['command' => 'make:controller Post']);
        $other     = $tool->execute(['command' => 'mytool']);

        $this->assertSame(0, $generator['exit_code'] ?? null, json_encode($generator));
        $this->assertFileExists($this->controllerFile());
        $this->assertStringContainsString('approved for this session: Create files with a Taphra generator', $output->fetch());
        $this->assertStringContainsString('was not approved', $other['error'] ?? '', json_encode($other));
    }

    public function testABuilderWithoutAFileWriteApprovalRunsNoGenerator(): void
    {
        $commandAsked = 0;
        $provider = new ScriptedProvider([
            ScriptedProvider::toolCalls([['run_command', ['command' => 'make:controller Post']]]),
            ScriptedProvider::text('Done.'),
        ]);
        $builder = new AppBuilder($provider, new TokenTracker(), $this->fx->root, null, [], [], [],
            function () use (&$commandAsked): bool { $commandAsked++; return true; });

        $builder->iterate('add posts');

        $this->assertSame(0, $commandAsked);
        $this->assertSame([], $this->fx->calls());
        $this->assertFileDoesNotExist($this->controllerFile());
    }

    public function testEveryMakeCommandIsMarkedAsWritingFiles(): void
    {
        $policy = new CommandPolicy(new ProjectSandbox($this->fx->root), ['php taphra make:controller']);

        $this->assertTrue($policy->classify('make:controller Post')['writes']);
        $this->assertTrue($policy->classify('php taphra make:test Post')['writes']);
        $this->assertFalse($policy->classify('migrate')['writes']);
        $this->assertFalse($policy->classify('ls app')['writes']);
    }
}
