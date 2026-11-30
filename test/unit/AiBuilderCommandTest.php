<?php

use PHPUnit\Framework\TestCase;
use Taphra\Ai\Builder\CommandLine;
use Taphra\Ai\Builder\CommandPolicy;
use Taphra\Ai\Builder\ProjectSandbox;
use Taphra\Ai\Builder\SandboxViolation;
use Taphra\Ai\Builder\Tools\RunCommandTool;

require_once __DIR__ . '/BuilderTestSupport.php';

/**
 * run_command: allow-list, confirmation, blocked commands, no shell,
 * project CLI resolution and timeouts. Fake programs stand in for git,
 * composer and the project CLI, so nothing real is run.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('ai-builder')]
class AiBuilderCommandTest extends TestCase
{
    private BuilderFixture $fx;

    /** @var string[] */
    private array $asked = [];

    protected function setUp(): void
    {
        $this->fx    = new BuilderFixture();
        $this->asked = [];
        $this->fx->installFakeCli();
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    private function tool(bool $approve, float $timeout = 30): RunCommandTool
    {
        return new RunCommandTool(
            $this->fx->root,
            function (string $message) use ($approve): bool {
                $this->asked[] = $message;
                return $approve;
            },
            [],
            [],
            $timeout
        );
    }

    // ── Reported escapes ──────────────────────────────────────────────────────

    public function testFindExecCannotRunAndWriteOutsideTheRoot(): void
    {
        $result = $this->tool(true)->execute(['command' => 'find app -maxdepth 0 -exec sh -c "id -un > ../x" ;']);

        $this->assertArrayHasKey('error', $result);
        $this->assertFileDoesNotExist($this->fx->dir . '/x');
        $this->assertFileDoesNotExist($this->fx->root . '/x');
        $this->assertSame([], $this->asked, 'a blocked command must not even be offered for approval');

        // Escaped separator, so the string itself is valid: still blocked for -exec.
        $result = $this->tool(true)->execute(['command' => 'find app -maxdepth 0 -exec sh -c "id -un > ../x" \;']);
        $this->assertArrayHasKey('error', $result);
        $this->assertFileDoesNotExist($this->fx->dir . '/x');
    }

    public function testGitPushIsBlockedEvenWhenEverythingIsApproved(): void
    {
        $this->fx->installFakePrograms('git');

        $result = $this->tool(true)->execute(['command' => 'git push origin main']);

        $this->assertStringContainsString('not allowed', $result['error'] ?? '');
        $this->assertSame([], $this->asked);
        $this->assertSame([], $this->fx->calls(), 'git push reaches the network and must never run');
    }

    public function testComposerRequireIsBlockedEvenWhenEverythingIsApproved(): void
    {
        $this->fx->installFakePrograms('composer');

        $result = $this->tool(true)->execute(['command' => 'composer require evil/package']);

        $this->assertStringContainsString('not allowed', $result['error'] ?? '');
        $this->assertSame([], $this->asked);
        $this->assertSame([], $this->fx->calls());
    }

    public function testComposerInfoAsksAndGitIsNeverRun(): void
    {
        $this->fx->installFakePrograms('git', 'composer');
        $tool = $this->tool(false);

        $git = $tool->execute(['command' => 'git status']);
        $tool->execute(['command' => 'composer show']);

        $this->assertStringContainsString('git is not run by the builder', $git['error'] ?? '');
        $this->assertCount(1, $this->asked);
        $this->assertSame([], $this->fx->calls());
    }

    public function testTinkerNeedsApproval(): void
    {
        $result = $this->tool(false)->execute(['command' => 'tinker']);

        $this->assertArrayHasKey('error', $result);
        $this->assertCount(1, $this->asked);
        $this->assertStringContainsString('tinker', $this->asked[0]);
        $this->assertSame([], $this->fx->calls());
    }

    public function testApprovedCommandRunsWithExactArguments(): void
    {
        $this->fx->installFakePrograms('mytool');

        $result = $this->tool(true)->execute(['command' => 'mytool commit -m "first draft"']);

        $this->assertSame(0, $result['exit_code'] ?? null, json_encode($result));
        $this->assertStringContainsString("mytool commit -m 'first draft'", $this->asked[0]);
        $this->assertSame(['mytool commit -m first draft'], $this->fx->calls());
    }

    // ── Project CLI ───────────────────────────────────────────────────────────

    public function testTaphraCommandsRunTheProjectCliNotTheFrameworkDirectory(): void
    {
        // The fixture has a taphra/ framework directory at the root and the CLI in app/taphra.
        $result = $this->tool(false)->execute(['command' => 'migrate']);

        $this->assertSame(0, $result['exit_code'] ?? null, json_encode($result));
        $this->assertSame([], $this->asked, 'migrate is on the allow-list');
        $calls = array_map(fn($l) => json_decode($l, true), $this->fx->calls());
        $this->assertSame([['cli' => ['migrate'], 'cwd' => $this->fx->root . '/app']], $calls);
    }

    public function testPhpTaphraPrefixIsAccepted(): void
    {
        $result = $this->tool(false)->execute(['command' => 'php taphra route:list']);
        $this->assertSame(0, $result['exit_code'] ?? null, json_encode($result));
        $this->assertSame([], $this->asked);
        $this->assertStringContainsString('"route:list"', $this->fx->calls()[0] ?? '');
    }

    public function testRootLevelCliIsPreferred(): void
    {
        @rmdir($this->fx->root . '/taphra/src');
        @rmdir($this->fx->root . '/taphra');
        copy($this->fx->root . '/app/taphra', $this->fx->root . '/taphra');

        $this->tool(false)->execute(['command' => 'migrate']);

        $call = json_decode($this->fx->calls()[0] ?? 'null', true);
        $this->assertSame($this->fx->root, $call['cwd'] ?? null);
    }

    public function testMissingCliIsReported(): void
    {
        unlink($this->fx->root . '/app/taphra');
        $result = $this->tool(true)->execute(['command' => 'migrate']);
        $this->assertStringContainsString('Could not find the project CLI', $result['error'] ?? '');
    }

    public function testGeneratorAsksLikeAFileWriteAndRejectsPathNames(): void
    {
        $result = $this->tool(true)->execute(['command' => 'make:controller Post']);
        $this->assertSame(0, $result['exit_code'] ?? null, json_encode($result));
        $this->assertCount(1, $this->asked);
        $this->assertStringStartsWith('Create files with a Taphra generator: ', $this->asked[0]);
        $this->assertFileExists($this->fx->root . '/app/Controllers/PostController.class.php');

        $result = $this->tool(true)->execute(['command' => 'make:controller ../../Evil']);
        $this->assertArrayHasKey('error', $result);
        $this->assertCount(1, $this->fx->calls());
    }

    public function testMigrateWithExtraArgumentsNeedsApproval(): void
    {
        $result = $this->tool(false)->execute(['command' => 'migrate 0']);
        $this->assertArrayHasKey('error', $result);
        $this->assertCount(1, $this->asked);
    }

    // ── Allow-listed shell commands ───────────────────────────────────────────

    public function testLsInsideProjectRunsWithoutAsking(): void
    {
        $result = $this->tool(false)->execute(['command' => 'ls -la app/Config']);
        $this->assertSame(0, $result['exit_code'] ?? null, json_encode($result));
        $this->assertStringContainsString('routes.yml', $result['output']);
        $this->assertSame([], $this->asked);
    }

    public function testLsOutsideProjectIsBlocked(): void
    {
        $tool = $this->tool(true);
        $this->assertArrayHasKey('error', $tool->execute(['command' => 'ls ../p2']));
        $this->assertArrayHasKey('error', $tool->execute(['command' => 'ls /etc']));
        $this->assertSame([], $this->asked);
    }

    public function testPhpLintOfProjectFileRunsWithoutAsking(): void
    {
        file_put_contents($this->fx->root . '/app/Controllers/A.class.php', "<?php\nclass A {}\n");
        $result = $this->tool(false)->execute(['command' => 'php -l app/Controllers/A.class.php']);
        $this->assertSame(0, $result['exit_code'] ?? null, json_encode($result));
        $this->assertSame([], $this->asked);
    }

    // ── Always blocked, even when every approval says yes ─────────────────────

    public static function blockedCommands(): array
    {
        return [
            'shell -c'          => ['sh -c id'],
            'bash'              => ['bash -c "id"'],
            'env wrapper'       => ['env sh -c id'],
            'xargs'             => ['xargs id'],
            'php -r'            => ['php -r "echo 1;"'],
            'curl'              => ['curl https://example.com'],
            'python'            => ['python3 -c "print(1)"'],
            'find -delete'      => ['find app -delete'],
            'pipe'              => ['ls app | sh'],
            'redirect'          => ['ls app > ../out.txt'],
            'and'               => ['ls app && id'],
            'substitution'      => ['ls $(id)'],
            'variable'          => ['ls $HOME'],
            'backtick'          => ['ls `id`'],
            'line break'        => ["ls app\nid"],
            'absolute path arg' => ['cat /etc/passwd'],
            'parent path arg'   => ['cat ../p2/secret'],
            'option path value' => ['make:mcp Post --output=/etc/x'],
            'git -c'            => ['git -c core.pager=id log'],
            'sudo'              => ['sudo ls'],
            'awk system'        => ["awk 'BEGIN{system(\"id\")}'"],
            'sed e command'     => ["sed -n '1e id' app/x"],
            'perl'              => ['perl -e "print 1"'],
            'node'              => ['node -e "1"'],
            'php script'        => ['php app/Controllers/X.php'],
            'composer exec'     => ['composer exec -- id'],
            'composer script'   => ['composer run-script build'],
            'make'              => ['make -f app/Makefile'],
            'npm'               => ['npm run build'],
            'tar to root'       => ['tar -C/ -xf app/a.tar'],
            'tar inside'        => ['tar -xf app/a.tar'],
            'unzip'             => ['unzip app/a.zip'],
            'nohup'             => ['nohup ls'],
            'glued short path'  => ['cp app/x -t../../..'],
            'git -C parent'     => ['git -C.. status'],
            'git pager option'  => ['git grep --open-files-in-pager=id -e x'],
            'git -O pager'      => ['git grep -Oid -e x'],
            'git fetch'         => ['git fetch'],
            'git submodule'     => ['git submodule foreach id'],
            'program in app'    => ['app/run.sh'],
            'dot program app'   => ['./app/run.sh'],
            'sqlite shell'      => ['sqlite3 app/db.sqlite'],
            'escape sequence'   => ["ls \x1b[2K app"],
            'bidi override'     => ["ls app/\u{202E}gpj.php"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('blockedCommands')]
    public function testBlockedCommandsNeverRun(string $command): void
    {
        $this->fx->installFakePrograms('git', 'cat', 'xargs');

        $result = $this->tool(true)->execute(['command' => $command]);

        $this->assertArrayHasKey('error', $result, json_encode($result));
        $this->assertStringContainsString('not allowed', $result['error']);
        $this->assertSame([], $this->asked);
        $this->assertSame([], $this->fx->calls());
    }

    // ── Timeout ───────────────────────────────────────────────────────────────

    public function testCommandsHaveATimeout(): void
    {
        $start  = microtime(true);
        $result = $this->tool(true, 1)->execute(['command' => 'php taphra sleep']);

        $this->assertLessThan(4, microtime(true) - $start);
        $this->assertStringContainsString('stopped after', $result['error'] ?? '');
    }

    // ── Parser and policy ─────────────────────────────────────────────────────

    public function testCommandLineSplitsQuotesWithoutAShell(): void
    {
        $this->assertSame(['git', 'commit', '-m', 'a "b" c'], CommandLine::split('git commit -m \'a "b" c\''));
        $this->assertSame(['echo', 'a b', 'c'], CommandLine::split('echo "a b" c'));
        $this->assertSame(['x', 'a;b'], CommandLine::split('x "a;b"'));
        $this->assertSame("git commit -m 'a b'", CommandLine::display(['git', 'commit', '-m', 'a b']));

        $this->expectException(SandboxViolation::class);
        CommandLine::split('echo "unbalanced');
    }

    // ── Final review: git, wrappers, Windows names, secrets, unattended ───────

    public static function neverRunCommands(): array
    {
        return [
            'git with model git dir' => ['git --git-dir=app/g --work-tree=. status --short'],
            'git -C'                 => ['git -C app status'],
            'plain git status'       => ['git status'],
            'git -c pager'           => ['git -c core.pager=id log'],
            'flock'                  => ["flock app/l bash -c 'id'"],
            'tmux'                   => ["tmux new-session -d 'id'"],
            'screen'                 => ['screen -dm id'],
            'setarch'                => ['setarch x86_64 id'],
            'nice'                   => ['nice id'],
            'timeout'                => ['timeout 5 id'],
            'stdbuf'                 => ['stdbuf -o0 id'],
            'chroot'                 => ['chroot . id'],
            'sudo'                   => ['sudo id'],
            'doas'                   => ['doas id'],
            'Rscript'                => ["Rscript -e 'system(1)'"],
            'php.exe -r'             => ["php.exe -r 'system(1);'"],
            'PHP.EXE -r'             => ['PHP.EXE -r 1'],
            'bash.exe'               => ['bash.exe -c id'],
            'cmd.exe'                => ['cmd.exe /c whoami'],
            'powershell.exe'         => ['powershell.exe -c whoami'],
            'batch file'             => ['build.bat'],
            'powershell script'      => ['run.ps1'],
            'secret argument'        => ['cat .env'],
            'secret in .git'         => ['head .git/config'],
            'secret copied'          => ['cp .env app/leak.txt'],
            'short name'             => ['cat ENV~1'],
            'short name dir'         => ['cat GIT~1/config'],
            'secret option value'    => ['grep --file=.env x app'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('neverRunCommands')]
    public function testCommandsThatMayRunOtherCodeNeverRunEvenWhenApproved(string $command): void
    {
        $this->fx->installFakePrograms('git', 'flock', 'tmux', 'screen', 'setarch', 'nice', 'timeout', 'stdbuf', 'cat', 'head', 'cp', 'grep');

        $result = $this->tool(true)->execute(['command' => $command]);

        $this->assertStringContainsString('not allowed', $result['error'] ?? '', json_encode($result));
        $this->assertSame([], $this->asked);
        $this->assertSame([], $this->fx->calls());
    }

    public function testUnattendedModeRefusesUnknownProgramsButRunsKnownFileTools(): void
    {
        $this->fx->installFakePrograms('mytool', 'cat');
        $tool = $this->tool(true);
        $tool->unattended();

        $unknown = $tool->execute(['command' => 'mytool --run']);
        $known   = $tool->execute(['command' => 'cat app/Config/routes.yml']);

        $this->assertStringContainsString('unknown programs never run without asking', $unknown['error'] ?? '');
        $this->assertSame(0, $known['exit_code'] ?? null, json_encode($known));
        $this->assertSame(['cat app/Config/routes.yml'], $this->fx->calls());
    }

    public function testApproverInDontAskModeMakesTheToolUnattended(): void
    {
        $this->fx->installFakePrograms('mytool');
        $io       = new \Symfony\Component\Console\Style\SymfonyStyle(new \Symfony\Component\Console\Input\ArrayInput([]), new \Symfony\Component\Console\Output\BufferedOutput());
        $approver = new \Taphra\Ai\Builder\ConsoleApprover($io, true);
        $tool     = new RunCommandTool($this->fx->root, $approver->forCommands());

        $this->assertStringContainsString('unknown programs never run without asking', $tool->execute(['command' => 'mytool'])['error'] ?? '');
        $this->assertSame([], $this->fx->calls());

        // An interactive approver still offers unknown programs for approval.
        $interactive = new \Taphra\Ai\Builder\ConsoleApprover($io, false, false);
        $result = (new RunCommandTool($this->fx->root, $interactive->forCommands()))->execute(['command' => 'mytool']);
        $this->assertStringContainsString('was not approved', $result['error'] ?? '');
    }

    public function testRemovedCommandsAreNotTreatedAsTaphraCommands(): void
    {
        $policy = new CommandPolicy(new ProjectSandbox($this->fx->root));
        $this->assertFalse($policy->classify('launch Post index')['taphra']);
        $this->assertFalse($policy->classify('utils')['taphra']);
        $this->assertTrue($policy->classify('tinker')['taphra']);
        $this->assertTrue($policy->classify('migrate')['taphra']);
    }

    public function testExtraAllowedPrefixesAreMatchedTokenByToken(): void
    {
        $policy = new CommandPolicy(new ProjectSandbox($this->fx->root), ['php taphra cache:clear']);
        $this->assertSame(CommandPolicy::ALLOW, $policy->classify('cache:clear')['decision']);
        $this->assertSame(CommandPolicy::CONFIRM, $policy->classify('cache:clearx')['decision']);
        // Extra entries can never unblock a blocked command.
        $policy = new CommandPolicy(new ProjectSandbox($this->fx->root), ['sh']);
        $this->assertSame(CommandPolicy::BLOCK, $policy->classify('sh -c id')['decision']);
    }
}
