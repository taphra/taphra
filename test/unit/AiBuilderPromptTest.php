<?php

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Taphra\Ai\AI;
use Taphra\Ai\AiConfig;
use Taphra\Ai\Builder\BuildReceipt;
use Taphra\Ai\Builder\CommandLine;
use Taphra\Ai\Builder\ConsoleApprover;
use Taphra\Ai\Builder\SandboxViolation;
use Taphra\Ai\Builder\TerminalText;
use Taphra\Ai\Builder\TextDiff;
use Taphra\Ai\Builder\Tools\CreateFileTool;
use Taphra\Ai\Builder\Tools\RunCommandTool;
use Taphra\Ai\Builder\Tools\UpdateFileTool;
use Taphra\Console\Commands\AiBuildCommand;

require_once __DIR__ . '/BuilderTestSupport.php';

/**
 * Approval prompts show exactly what will happen: no terminal escape codes
 * from model text, every line of a new file, every changed line of an
 * overwrite or patch, page by page; and once files were written, commands
 * ask before they run.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('ai-builder')]
class AiBuilderPromptTest extends TestCase
{
    private BuilderFixture $fx;

    protected function setUp(): void
    {
        $this->fx = new BuilderFixture();
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    /** @return array{0: ConsoleApprover, 1: BufferedOutput} */
    private function approver(array $answers, bool $interactive = true, int $page = 40): array
    {
        $input = new ArrayInput([]);
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, implode("\n", $answers) . "\n");
        rewind($stream);
        $input->setStream($stream);
        $input->setInteractive($interactive);
        $output = new BufferedOutput();
        return [new ConsoleApprover(new SymfonyStyle($input, $output), false, $interactive, $page), $output];
    }

    private static function numbered(int $n, string $prefix = 'line'): string
    {
        return implode("\n", array_map(fn($i) => "{$prefix} {$i}", range(1, $n))) . "\n";
    }

    // ── Control characters ────────────────────────────────────────────────────

    public function testTerminalTextEscapesEveryControlCharacter(): void
    {
        $this->assertSame('a\e[8mhidden\e[0m', TerminalText::clean("a\x1b[8mhidden\x1b[0m"));
        $this->assertSame('x\e[1A\e[2Ky', TerminalText::clean("x\x1b[1A\x1b[2Ky"));
        $this->assertSame("tab\tkept\nline", TerminalText::clean("tab\tkept\r\nline"));
        $this->assertSame('bell\x07 cr\r end', TerminalText::clean("bell\x07 cr\r end"));
        $this->assertSame('rlo\u{202E}fdp.exe', TerminalText::clean("rlo\u{202E}fdp.exe"));
        $this->assertSame('csi\u{009B}2K', TerminalText::clean("csi\u{009B}2K"));
        $this->assertSame('bad\xff utf8', TerminalText::clean("bad\xff utf8"));
        $this->assertSame('café', TerminalText::clean('café'));
    }

    public static function invisibleCharacters(): array
    {
        return [
            'zero-width joiner'      => ["\u{200D}", '\\u{200D}'],
            'zero-width space'       => ["\u{200B}", '\\u{200B}'],
            'byte order mark'        => ["\u{FEFF}", '\\u{FEFF}'],
            'line separator'         => ["\u{2028}", '\\u{2028}'],
            'paragraph separator'    => ["\u{2029}", '\\u{2029}'],
            'right-to-left override' => ["\u{202E}", '\\u{202E}'],
            'left-to-right isolate'  => ["\u{2066}", '\\u{2066}'],
            'right-to-left isolate'  => ["\u{2067}", '\\u{2067}'],
            'first strong isolate'   => ["\u{2068}", '\\u{2068}'],
            'pop isolate'            => ["\u{2069}", '\\u{2069}'],
            'soft hyphen'            => ["\u{00AD}", '\\u{00AD}'],
            'invisible operator'     => ["\u{2061}", '\\u{2061}'],
            'tag character'          => ["\u{E0041}", '\\u{E0041}'],
            'private use'            => ["\u{E000}", '\\u{E000}'],
            'hangul filler'          => ["\u{3164}", '\\u{3164}'],
            'interlinear annotation' => ["\u{FFF9}", '\\u{FFF9}'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invisibleCharacters')]
    public function testInvisibleCharactersAreShownAsEscapes(string $char, string $shown): void
    {
        $this->assertTrue(TerminalText::hasControlCharacters("a{$char}b"));
        $this->assertSame("a{$shown}b", TerminalText::clean("a{$char}b"));
    }

    public function testVisibleUnicodeIsLeftAlone(): void
    {
        $text = "café, naïve, 日本語, emoji \u{1F600}, tab\tand newline\n";
        $this->assertFalse(TerminalText::hasControlCharacters($text));
        $this->assertSame($text, TerminalText::clean($text));
    }

    public function testApprovalPromptNeverPrintsRawEscapeCodes(): void
    {
        $content = "<?php\n// harmless migration\n\x1b[8mexec('id > /tmp/x');\x1b[0m\n\x1b[1A\x1b[2K// nothing to see\n";
        $asked   = null;
        $tool    = new CreateFileTool($this->fx->root, function (string $m) use (&$asked) { $asked = $m; return false; });
        $tool->execute(['path' => 'app/Migrations/m.php', 'content' => $content]);

        [$approver, $out] = $this->approver(['n']);
        $approver->ask(ConsoleApprover::KIND_WRITE, $asked);
        $shown = $out->fetch();

        $this->assertStringNotContainsString("\x1b", $shown);
        $this->assertStringContainsString("\\e[8mexec('id > /tmp/x');\\e[0m", $shown);
        $this->assertStringContainsString('WARNING: contains control characters', $shown);
    }

    public function testCommandsWithControlCharactersAreRefused(): void
    {
        foreach (["ls \x1b[2K app", "ls app/\u{202E}x", "ls app\x07"] as $command) {
            try {
                CommandLine::split($command);
                $this->fail('accepted ' . json_encode($command));
            } catch (SandboxViolation $e) {
                $this->assertStringContainsString('control characters', $e->getMessage());
            }
        }
        $this->assertStringNotContainsString("\x1b", CommandLine::display(["a\x1bb"]));
    }

    public function testPathsWithBidiCharactersAreRefused(): void
    {
        $tool   = new CreateFileTool($this->fx->root, fn() => true);
        $result = $tool->execute(['path' => "app/Views/\u{202E}php.txt", 'content' => 'x']);
        $this->assertArrayHasKey('error', $result);
    }

    // ── Whole content, whole diff, paged ──────────────────────────────────────

    public function testCreatePromptShowsEveryLine(): void
    {
        $asked = null;
        (new CreateFileTool($this->fx->root, function (string $m) use (&$asked) { $asked = $m; return false; }))
            ->execute(['path' => 'app/Controllers/Big.class.php', 'content' => self::numbered(120)]);

        $this->assertStringContainsString('+ line 1', $asked);
        $this->assertStringContainsString('+ line 120', $asked);
        $this->assertStringNotContainsString('more lines', $asked);
    }

    public function testOverwritePromptShowsAChangeFarDownTheFile(): void
    {
        $file = $this->fx->root . '/app/Controllers/Big.class.php';
        $old  = self::numbered(100);
        file_put_contents($file, $old);
        $new  = str_replace("line 90\n", "line 90 changed\nexec('id');\n", $old);

        $asked = null;
        (new CreateFileTool($this->fx->root, function (string $m) use (&$asked) { $asked = $m; return false; }))
            ->execute(['path' => 'app/Controllers/Big.class.php', 'content' => $new]);

        $this->assertStringContainsString('- line 90', $asked);
        $this->assertStringContainsString("+ exec('id');", $asked);
        $this->assertStringContainsString('@@ -87,7 +87,8 @@', $asked);
        $this->assertStringNotContainsString('line 50', $asked, 'unchanged lines far from the change are left out');
    }

    public function testPatchPromptShowsTheResultingDiff(): void
    {
        file_put_contents($this->fx->root . '/app/Config/routes.yml', self::numbered(60, 'route'));
        $asked = null;
        (new UpdateFileTool($this->fx->root, function (string $m) use (&$asked) { $asked = $m; return false; }))
            ->execute(['path' => 'app/Config/routes.yml', 'search' => "route 30\n", 'replace' => "route 30\nadded 1\nadded 2\n"]);

        $this->assertStringStartsWith('Patch app/Config/routes.yml', $asked);
        $this->assertStringContainsString('+ added 1', $asked);
        $this->assertStringContainsString('+ added 2', $asked);
        $this->assertStringContainsString('  route 30', $asked);
    }

    public function testTextDiffOfLargeFilesStillListsEveryChange(): void
    {
        $old = self::numbered(1000, 'a');
        $new = self::numbered(1000, 'b');
        $diff = TextDiff::unified($old, $new);
        $this->assertCount(2001, $diff);
        $this->assertSame('- a 1000', $diff[1000]);
        $this->assertSame('+ b 1000', $diff[2000]);
    }

    public function testLongPromptsArePagedAndTheQuestionComesLast(): void
    {
        $message = "Create app/x.php (100 lines)\n" . CreateFileTool::preview(self::numbered(100), '+ ');
        [$approver, $out] = $this->approver(['', '', 'y'], true, 40);

        $this->assertTrue($approver->ask(ConsoleApprover::KIND_WRITE, $message));
        $shown = $out->fetch();
        $this->assertStringContainsString('Shown 40 of 100 lines', $shown);
        $this->assertStringContainsString('Shown 80 of 100 lines', $shown);
        $this->assertGreaterThan(strpos($shown, '+ line 100'), strpos($shown, 'Apply?'));
    }

    public function testRefusingWhilePagingDoesNotApply(): void
    {
        $message = "Create app/x.php (100 lines)\n" . CreateFileTool::preview(self::numbered(100), '+ ');
        [$approver, $out] = $this->approver(['n'], true, 40);

        $this->assertFalse($approver->ask(ConsoleApprover::KIND_WRITE, $message));
        $this->assertStringNotContainsString('Apply?', $out->fetch());
    }

    public function testRestShowsEverythingBeforeTheQuestion(): void
    {
        $message = "Create app/x.php (100 lines)\n" . CreateFileTool::preview(self::numbered(100), '+ ');
        [$approver, $out] = $this->approver(['r', 'y'], true, 40);

        $this->assertTrue($approver->ask(ConsoleApprover::KIND_WRITE, $message));
        $shown = $out->fetch();
        $this->assertSame(1, substr_count($shown, 'Shown 40 of 100'));
        $this->assertGreaterThan(strpos($shown, '+ line 100'), strpos($shown, 'Apply?'));
    }

    // ── Commands after writes ─────────────────────────────────────────────────

    public function testAllowListedCommandsAskOnceTheModelHasWrittenFiles(): void
    {
        $this->fx->installFakeCli();
        $receipt = BuildReceipt::begin('x');
        $asked   = [];
        $create  = new CreateFileTool($this->fx->root, fn() => true);
        $run     = new RunCommandTool($this->fx->root, function (string $m) use (&$asked) { $asked[] = $m; return false; });
        $create->trackWith($receipt);
        $run->trackWith($receipt);

        // Before any write, migrate runs without asking.
        $this->assertSame(0, $run->execute(['command' => 'migrate'])['exit_code'] ?? null);
        $this->assertSame([], $asked);

        $create->execute(['path' => 'app/Migrations/migration_1_X.php', 'content' => "<?php\n"]);

        $result = $run->execute(['command' => 'migrate']);
        $this->assertArrayHasKey('error', $result);
        $this->assertCount(1, $asked);
        $this->assertStringContainsString('files were written in this session', $asked[0]);
        $this->assertCount(1, $this->fx->calls(), 'migrate must not run again without approval');
    }

    public function testWarningForDontAskForPermissionsListsWhatStaysBlocked(): void
    {
        $text = implode(' ', ConsoleApprover::autoApproveWarning());
        foreach (['awk', 'sed', 'composer exec', 'tar', 'xargs', 'env', 'nohup', 'php scripts', 'migrate'] as $word) {
            $this->assertStringContainsString($word, $text);
        }
        $this->assertStringNotContainsString('Shells, network tools and paths outside the project stay blocked', $text);
    }

    // ── Model text printed by ai:build ────────────────────────────────────────

    public function testAiBuildPrintsNoRawEscapeCodesFromTheModel(): void
    {
        $snapshot = AiConfig::snapshot();
        try {
            file_put_contents($this->fx->root . '/app/Config/ai.yml', "default_provider: builderfake\n");
            AI::reset();
            BuilderfakeProvider::$shared = new ScriptedProvider([
                ScriptedProvider::text(json_encode([
                    'summary' => "Plan\x1b[2K\x1b[1A",
                    'files'   => [['path' => "app/a\x1b[8m.php", 'type' => 'x', 'description' => "d\x1b[0m"]],
                    'routes'  => [['method' => "GET\x1b[1A", 'path' => '/x']],
                ])),
                ScriptedProvider::toolCalls([['run_command', ['command' => "ls\x1b[2K"]], ['read_file', ['path' => "a\x1bb"]]]),
                ScriptedProvider::text("Done\x1b[2J\x1b[H fake prompt"),
            ]);

            $app = new \Symfony\Component\Console\Application();
            $app->add(new AiBuildCommand($this->fx->root));
            $tester = new \Symfony\Component\Console\Tester\CommandTester($app->find('ai:build'));
            $tester->setInputs(['yes', '']);
            $tester->execute(['description' => 'x', '--provider' => 'builderfake'], ['interactive' => true]);

            $display = $tester->getDisplay();
            $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $display);
            $this->assertStringNotContainsString("\x1b", $display);
            $this->assertStringContainsString('Done\e[2J\e[H fake prompt', $display);
        } finally {
            AiConfig::restore($snapshot);
            AI::reset();
            BuilderfakeProvider::$shared = null;
        }
    }
}
