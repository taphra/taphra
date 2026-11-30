<?php

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Taphra\Ai\AI;
use Taphra\Ai\AiConfig;
use Taphra\Ai\Builder\BuildReceipt;
use Taphra\Console\Commands\AiBuildCommand;
use Taphra\Console\Commands\AiFixCommand;
use Taphra\Console\Commands\AiRollbackCommand;

require_once __DIR__ . '/BuilderTestSupport.php';

/**
 * ai:build, ai:fix and ai:rollback end to end with a scripted provider
 * (no network): --model, confirmations, --dontaskforpermissions and
 * rollback from the command line.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('ai-builder')]
class AiBuilderConsoleTest extends TestCase
{
    private BuilderFixture $fx;
    private array $aiConfig;

    protected function setUp(): void
    {
        $this->aiConfig = AiConfig::snapshot();
        $this->fx = new BuilderFixture();
        file_put_contents($this->fx->root . '/app/Config/ai.yml', "default_provider: builderfake\n");
        AI::reset();
        BuilderfakeProvider::$shared = new ScriptedProvider();
    }

    protected function tearDown(): void
    {
        AiConfig::restore($this->aiConfig);
        AI::reset();
        BuilderfakeProvider::$shared = null;
        $this->fx->cleanup();
    }

    private function script(array $responses): ScriptedProvider
    {
        return BuilderfakeProvider::$shared = new ScriptedProvider($responses);
    }

    private function tester(Command $command): CommandTester
    {
        $app = new Application();
        $app->add($command);
        return new CommandTester($app->find($command->getName()));
    }

    private function build(array $inputs, array $args = []): CommandTester
    {
        $tester = $this->tester(new AiBuildCommand($this->fx->root));
        $tester->setInputs($inputs);
        $tester->execute(array_merge(['description' => 'a posts page', '--provider' => 'builderfake'], $args), ['interactive' => true]);
        return $tester;
    }

    private static function create(string $path, string $content = "<?php\n"): array
    {
        return ['create_file', ['path' => $path, 'content' => $content]];
    }

    // ── ai:build ──────────────────────────────────────────────────────────────

    public function testBuildPassesModelToEveryCall(): void
    {
        $provider = $this->script([
            ScriptedProvider::plan(),
            ScriptedProvider::toolCalls([self::create('app/Controllers/PostController.class.php')]),
            ScriptedProvider::text('Built.'),
        ]);

        $tester = $this->build(['yes', 'y', ''], ['--model' => 'my-model']);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertCount(3, $provider->calls);
        foreach ($provider->calls as $call) {
            $this->assertSame('my-model', $call['options']['model'] ?? null);
        }
    }

    public function testBuildAsksBeforeWritingAndNoMeansNo(): void
    {
        $this->script([
            ScriptedProvider::plan(),
            ScriptedProvider::toolCalls([self::create('app/Controllers/PostController.class.php', "<?php\nclass PostController {}\n")]),
            ScriptedProvider::text('Built.'),
        ]);

        $tester  = $this->build(['yes', 'n', '']);
        $display = $tester->getDisplay();

        $this->assertStringContainsString('Confirm: Create app/Controllers/PostController.class.php', $display);
        $this->assertStringContainsString('+ class PostController {}', $display);
        $this->assertFileDoesNotExist($this->fx->root . '/app/Controllers/PostController.class.php');
    }

    public function testBuildAllAnswerApprovesTheRestOfTheSession(): void
    {
        $this->script([
            ScriptedProvider::plan(),
            ScriptedProvider::toolCalls([
                self::create('app/Controllers/AController.class.php'),
                self::create('app/Controllers/BController.class.php'),
            ]),
            ScriptedProvider::text('Built.'),
        ]);

        $tester  = $this->build(['yes', 'a', '']);
        $display = $tester->getDisplay();

        $this->assertFileExists($this->fx->root . '/app/Controllers/AController.class.php');
        $this->assertFileExists($this->fx->root . '/app/Controllers/BController.class.php');
        $this->assertSame(1, substr_count($display, 'Confirm:'));
        $this->assertStringContainsString('approved for this session: Create app/Controllers/BController.class.php', $display);
    }

    public function testDontAskForPermissionsWarnsAndKeepsBlockedCommandsBlocked(): void
    {
        $this->fx->installFakePrograms('cat', 'mytool');
        $provider = $this->script([
            ScriptedProvider::plan(),
            ScriptedProvider::toolCalls([
                self::create('app/Controllers/PostController.class.php'),
                ['run_command', ['command' => 'cat app/Config/routes.yml']],
                ['run_command', ['command' => 'mytool --do-something']],
                ['run_command', ['command' => 'sh -c id']],
            ]),
            ScriptedProvider::text('Built.'),
        ]);

        $tester  = $this->build(['yes', ''], ['--dontaskforpermissions' => true]);
        $display = $tester->getDisplay();

        $this->assertStringContainsString('WARNING: --dontaskforpermissions is on.', $display);
        $this->assertStringContainsString('WARNING running without asking (--dontaskforpermissions):', $display);
        $this->assertStringContainsString('cat app/Config/routes.yml', $display);
        $this->assertStringNotContainsString('Confirm:', $display);
        $this->assertFileExists($this->fx->root . '/app/Controllers/PostController.class.php');
        $this->assertSame(['cat app/Config/routes.yml'], $this->fx->calls(), 'unknown programs and sh -c must not run');

        // The tool results sent back to the model say why.
        $last = json_encode(end($provider->calls)['messages']);
        $this->assertStringContainsString('unknown programs never run without asking', $last);
        $this->assertStringContainsString('not allowed', $last);
    }

    public function testFailedBuildTellsHowToUndo(): void
    {
        $this->script([
            ScriptedProvider::plan(),
            ScriptedProvider::toolCalls([self::create('app/Controllers/HalfController.class.php')]),
            new \RuntimeException('connection lost'),
        ]);

        $tester  = $this->build(['yes', 'y']);
        $display = $tester->getDisplay();
        $receipt = BuildReceipt::loadLatest($this->fx->root);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertNotNull($receipt);
        $this->assertStringContainsString('php taphra ai:rollback ' . $receipt->id, $display);
    }

    // ── ai:fix ────────────────────────────────────────────────────────────────

    public function testFixPassesModelAsksBeforePatchingAndWritesAReceipt(): void
    {
        $file = $this->fx->root . '/app/Controllers/PostController.class.php';
        file_put_contents($file, "<?php\nclass PostController { public function index() { return \$post; } }\n");

        $provider = $this->script([
            ScriptedProvider::toolCalls([['update_file', [
                'path' => 'app/Controllers/PostController.class.php', 'search' => 'return $post;', 'replace' => 'return null;',
            ]]]),
            ScriptedProvider::text('Fixed the undefined variable.'),
        ]);

        $tester = $this->tester(new AiFixCommand($this->fx->root));
        $tester->setInputs(['y']);
        $tester->execute([
            'error' => 'Undefined variable $post in app/Controllers/PostController.class.php on line 2',
            '--provider' => 'builderfake',
            '--model' => 'fix-model',
        ], ['interactive' => true]);
        $display = $tester->getDisplay();

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $display);
        $this->assertStringContainsString('Confirm: Patch app/Controllers/PostController.class.php', $display);
        $this->assertStringContainsString('return null;', file_get_contents($file));
        foreach ($provider->calls as $call) {
            $this->assertSame('fix-model', $call['options']['model'] ?? null);
        }

        $receipt = BuildReceipt::loadLatest($this->fx->root);
        $this->assertSame('ai:fix', $receipt->command);
        $this->assertSame('app/Controllers/PostController.class.php', $receipt->filesPatched[0]['path']);
        $this->assertStringContainsString('ai:rollback ' . $receipt->id, $display);
    }

    public function testFixDoesNotPatchWhenRefused(): void
    {
        $file   = $this->fx->root . '/app/Controllers/PostController.class.php';
        $before = "<?php\nclass PostController {}\n";
        file_put_contents($file, $before);
        $this->script([
            ScriptedProvider::toolCalls([self::create('app/Controllers/PostController.class.php', "<?php\n// rewritten\n")]),
            ScriptedProvider::text('Done.'),
        ]);

        $tester = $this->tester(new AiFixCommand($this->fx->root));
        $tester->setInputs(['n']);
        $tester->execute(['error' => 'Some error', '--provider' => 'builderfake'], ['interactive' => true]);

        $this->assertStringEqualsFile($file, $before);
        $this->assertNull(BuildReceipt::loadLatest($this->fx->root), 'no change, no receipt');
    }

    public function testFixNeverSendsFilesOutsideTheProjectToTheModel(): void
    {
        file_put_contents($this->fx->outside . '/secret.php', "<?php // TOP-SECRET-OUTSIDE\n");
        file_put_contents($this->fx->root . '/app/Controllers/Inside.class.php', "<?php // INSIDE-FILE\n");
        symlink($this->fx->outside . '/secret.php', $this->fx->root . '/app/Controllers/Link.class.php');
        $provider = $this->script([ScriptedProvider::text('Nothing to change.')]);

        $tester = $this->tester(new AiFixCommand($this->fx->root));
        $tester->execute([
            'error' => "Error in app/../../outside/secret.php on line 1\n"
                     . "also app/Controllers/Link.class.php:1 and app/Controllers/Inside.class.php:1",
            '--provider' => 'builderfake',
        ], ['interactive' => false]);

        $sent = json_encode($provider->calls[0]['messages']);
        $this->assertStringNotContainsString('TOP-SECRET-OUTSIDE', $sent);
        $this->assertStringContainsString('INSIDE-FILE', $sent);
    }

    // ── ai.yml is honoured ────────────────────────────────────────────────────

    public function testExistingAiYamlIsLoadedWhenTheFrameworkDoesNotResolveIt(): void
    {
        file_put_contents($this->fx->root . '/app/Config/ai.yml',
            "default_provider: builderfake\nproviders:\n  builderfake:\n    model: from-yaml\n");
        // As in a fresh app: the framework wiring resolves no AI config at all.
        AiConfig::restore(['config' => [], 'resolver' => null]);

        $harness = new class {
            use \Taphra\Console\Commands\AiBootstrapTrait;
            public function run(\Symfony\Component\Console\Style\SymfonyStyle $io, string $root): bool
            {
                return $this->ensureAiConfig($io, $root);
            }
        };
        $io = new \Symfony\Component\Console\Style\SymfonyStyle(
            new \Symfony\Component\Console\Input\ArrayInput([]),
            new \Symfony\Component\Console\Output\BufferedOutput()
        );

        $this->assertTrue($harness->run($io, $this->fx->root));
        $this->assertSame('builderfake', AiConfig::defaultProvider());
        $this->assertSame('from-yaml', AiConfig::provider('builderfake')['model'] ?? null);
    }

    public function testAiYamlDoesNotOverrideAConfigThatIsAlreadyResolved(): void
    {
        AiConfig::restore(['config' => ['default_provider' => 'already'], 'resolver' => null]);
        $harness = new class {
            use \Taphra\Console\Commands\AiBootstrapTrait;
            public function run(\Symfony\Component\Console\Style\SymfonyStyle $io, string $root): bool
            {
                return $this->ensureAiConfig($io, $root);
            }
        };
        $io = new \Symfony\Component\Console\Style\SymfonyStyle(
            new \Symfony\Component\Console\Input\ArrayInput([]),
            new \Symfony\Component\Console\Output\BufferedOutput()
        );
        $harness->run($io, $this->fx->root);
        $this->assertSame('already', AiConfig::defaultProvider());
    }

    // ── ai:rollback ───────────────────────────────────────────────────────────

    public function testRollbackCommandRestoresAndRefusesToRunTwice(): void
    {
        $routes = $this->fx->root . '/app/Config/routes.yml';
        $before = file_get_contents($routes);
        $this->script([
            ScriptedProvider::plan(),
            ScriptedProvider::toolCalls([self::create('app/Config/routes.yml', "all:\n  GET posts: posts/index\n")]),
            ScriptedProvider::text('Built.'),
        ]);
        $this->build(['yes', 'y', '']);
        $this->assertNotSame($before, file_get_contents($routes));
        $id = BuildReceipt::loadLatest($this->fx->root)->id;

        $tester = $this->tester(new AiRollbackCommand($this->fx->root));
        $tester->execute(['id' => $id, '--yes' => true]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('Will restore', $tester->getDisplay());
        $this->assertStringNotContainsString('Will delete', $tester->getDisplay());
        $this->assertStringEqualsFile($routes, $before);

        $tester->execute(['id' => $id, '--yes' => true]);
        $this->assertStringContainsString('already rolled back', $tester->getDisplay());
    }

    public function testRollbackRejectsInvalidId(): void
    {
        $tester = $this->tester(new AiRollbackCommand($this->fx->root));
        $tester->execute(['id' => '../../etc/passwd', '--yes' => true]);
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('Invalid receipt ID', $tester->getDisplay());
    }
}
