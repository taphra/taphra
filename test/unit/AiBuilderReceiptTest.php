<?php

use PHPUnit\Framework\TestCase;
use Taphra\Ai\Builder\AppBuilder;
use Taphra\Ai\Builder\BuildPlan;
use Taphra\Ai\Builder\BuildReceipt;
use Taphra\Ai\Builder\TokenTracker;
use Taphra\Ai\Builder\TokenTrackingProvider;

require_once __DIR__ . '/BuilderTestSupport.php';

/**
 * Build receipts and rollback: overwritten files come back, a failed build
 * leaves a receipt, every write is confirmed, and rollback stays inside app/.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('ai-builder')]
class AiBuilderReceiptTest extends TestCase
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

    private function plan(): BuildPlan
    {
        return BuildPlan::fromArray(json_decode(ScriptedProvider::plan()['content'], true));
    }

    private function builder(ScriptedProvider $provider, ?callable $confirm, array $options = []): AppBuilder
    {
        return new AppBuilder($provider, new TokenTracker(), $this->fx->root, $confirm, [], [], $options);
    }

    // ── Overwritten files are restored, not deleted ───────────────────────────

    public function testRollbackRestoresOverwrittenFileInsteadOfDeletingIt(): void
    {
        $original = $this->fx->root . '/app/Config/routes.yml';
        $before   = file_get_contents($original);

        $provider = new ScriptedProvider([
            ScriptedProvider::toolCalls([
                ['create_file', ['path' => 'app/Config/routes.yml', 'content' => "all:\n  GET posts: posts/index\n"]],
                ['create_file', ['path' => 'app/Controllers/PostsController.class.php', 'content' => "<?php\nclass PostsController {}\n"]],
            ]),
            ScriptedProvider::text('Built.'),
        ]);

        $builder = $this->builder($provider, fn() => true);
        $builder->execute($this->plan(), 'posts');
        $receipt = $builder->receipt();

        $this->assertSame(['app/Controllers/PostsController.class.php'], $receipt->filesCreated);
        $this->assertSame([['path' => 'app/Config/routes.yml', 'backup' => $before]], $receipt->filesOverwritten);

        $result = BuildReceipt::loadLatest($this->fx->root)->rollback($this->fx->root);

        $this->assertTrue($result['ok'], json_encode($result));
        $this->assertFileExists($original, 'the user\'s original file must survive rollback');
        $this->assertStringEqualsFile($original, $before);
        $this->assertFileDoesNotExist($this->fx->root . '/app/Controllers/PostsController.class.php');
    }

    public function testPatchAfterOverwriteStillRestoresTheTrueOriginal(): void
    {
        $file   = $this->fx->root . '/app/Config/routes.yml';
        $before = file_get_contents($file);

        $provider = new ScriptedProvider([
            ScriptedProvider::toolCalls([['update_file', ['path' => 'app/Config/routes.yml', 'search' => 'GET home', 'replace' => 'GET start']]]),
            ScriptedProvider::toolCalls([['create_file', ['path' => 'app/Config/routes.yml', 'content' => "replaced\n"]]]),
            ScriptedProvider::text('Built.'),
        ]);
        $builder = $this->builder($provider, fn() => true);
        $builder->execute($this->plan(), 'routes');

        BuildReceipt::loadLatest($this->fx->root)->rollback($this->fx->root);
        $this->assertStringEqualsFile($file, $before);
    }

    public function testOldReceiptListingAnOverwrittenFileAsCreatedIsRestored(): void
    {
        // Receipts written before the fix put overwritten paths in files_created too.
        $file = $this->fx->root . '/app/Config/routes.yml';
        file_put_contents($file, "changed by build\n");
        @mkdir($this->fx->root . '/app/tmp/ai_builds', 0777, true);
        file_put_contents($this->fx->root . '/app/tmp/ai_builds/20260101000000.json', json_encode([
            'id' => '20260101000000', 'timestamp' => '2026-01-01T00:00:00+00:00', 'description' => 'old',
            'files_created'     => ['app/Config/routes.yml'],
            'files_overwritten' => [['path' => 'app/Config/routes.yml', 'backup' => "original\n"]],
            'files_patched'     => [],
            'migrations_run'    => [],
        ]));

        $result = BuildReceipt::loadById($this->fx->root, '20260101000000')->rollback($this->fx->root);

        $this->assertTrue($result['ok']);
        $this->assertStringEqualsFile($file, "original\n");
    }

    // ── A failed build still has a receipt ────────────────────────────────────

    public function testFailedBuildLeavesAReceiptThatRollsBack(): void
    {
        $provider = new ScriptedProvider([
            ScriptedProvider::toolCalls([['create_file', ['path' => 'app/Controllers/HalfController.class.php', 'content' => "<?php\n"]]]),
            new \RuntimeException('provider went away'),
        ]);
        $builder = $this->builder($provider, fn() => true);

        try {
            $builder->execute($this->plan(), 'half a build');
            $this->fail('execute() should rethrow the provider error');
        } catch (\RuntimeException $e) {
            $this->assertSame('provider went away', $e->getMessage());
        }

        $receipt = BuildReceipt::loadLatest($this->fx->root);
        $this->assertNotNull($receipt, 'a receipt must be on disk after a failed build');
        $this->assertSame(BuildReceipt::STATUS_FAILED, $receipt->status);
        $this->assertSame(['app/Controllers/HalfController.class.php'], $receipt->filesCreated);

        $receipt->rollback($this->fx->root);
        $this->assertFileDoesNotExist($this->fx->root . '/app/Controllers/HalfController.class.php');
        $this->assertSame(BuildReceipt::STATUS_ROLLED_BACK, BuildReceipt::loadById($this->fx->root, $receipt->id)->status);
        $this->assertNull(BuildReceipt::loadLatest($this->fx->root), 'a rolled back receipt is not offered again');
    }

    public function testReceiptIsOnDiskBeforeTheFileIsWritten(): void
    {
        $seen     = null;
        $provider = new ScriptedProvider([
            ScriptedProvider::toolCalls([['create_file', ['path' => 'app/Controllers/A.class.php', 'content' => "<?php\n"]]]),
            function () use (&$seen) {
                $seen = BuildReceipt::loadLatest($this->fx->root);
                return ScriptedProvider::text('Done.');
            },
        ]);
        $this->builder($provider, fn() => true)->execute($this->plan(), 'a');

        $this->assertNotNull($seen);
        $this->assertSame(BuildReceipt::STATUS_IN_PROGRESS, $seen->status);
        $this->assertSame(['app/Controllers/A.class.php'], $seen->filesCreated);
    }

    // ── Every write needs approval ────────────────────────────────────────────

    public function testNewFilesAreNotWrittenWithoutApproval(): void
    {
        $asked    = [];
        $provider = new ScriptedProvider([
            ScriptedProvider::toolCalls([
                ['create_file', ['path' => 'app/Controllers/New.class.php', 'content' => "<?php\n"]],
                ['update_file', ['path' => 'app/Config/routes.yml', 'search' => 'GET home', 'replace' => 'GET evil']],
            ]),
            ScriptedProvider::text('Done.'),
        ]);
        $builder = $this->builder($provider, function (string $m) use (&$asked) { $asked[] = $m; return false; });
        $builder->execute($this->plan(), 'x');

        $this->assertFileDoesNotExist($this->fx->root . '/app/Controllers/New.class.php');
        $this->assertStringEqualsFile($this->fx->root . '/app/Config/routes.yml', "all:\n  GET home: home/index\n");
        $this->assertCount(2, $asked);
        $this->assertStringStartsWith('Create app/Controllers/New.class.php', $asked[0]);
        $this->assertStringStartsWith('Patch app/Config/routes.yml', $asked[1]);
    }

    public function testNoConfirmCallbackMeansNoWrites(): void
    {
        $provider = new ScriptedProvider([
            ScriptedProvider::toolCalls([['create_file', ['path' => 'app/Controllers/New.class.php', 'content' => "<?php\n"]]]),
            ScriptedProvider::text('Done.'),
        ]);
        $this->builder($provider, null)->execute($this->plan(), 'x');
        $this->assertFileDoesNotExist($this->fx->root . '/app/Controllers/New.class.php');
    }

    // ── Rollback safety ───────────────────────────────────────────────────────

    public function testTamperedReceiptCannotDeleteOutsideApp(): void
    {
        file_put_contents($this->fx->outside . '/keep.txt', 'keep');
        file_put_contents($this->fx->root . '/composer.json', '{}');

        $r = BuildReceipt::begin('tampered');
        $r->filesCreated     = ['../outside/keep.txt', 'composer.json', '/etc/hostname', 'app/../../outside/keep.txt'];
        $r->filesOverwritten = [['path' => '../p2/app/x.php', 'backup' => 'evil']];
        $result = $r->rollback($this->fx->root);

        $this->assertFalse($result['ok']);
        $this->assertFileExists($this->fx->outside . '/keep.txt');
        $this->assertFileExists($this->fx->root . '/composer.json');
        $this->assertFileDoesNotExist($this->fx->sibling . '/app/x.php');
    }

    public function testFilesEditedAfterTheBuildAreLeftAloneUnlessForced(): void
    {
        $provider = new ScriptedProvider([
            ScriptedProvider::toolCalls([['create_file', ['path' => 'app/Controllers/A.class.php', 'content' => "<?php\n"]]]),
            ScriptedProvider::text('Done.'),
        ]);
        $this->builder($provider, fn() => true)->execute($this->plan(), 'a');
        file_put_contents($this->fx->root . '/app/Controllers/A.class.php', "<?php\n// my own edits\n");

        $result = BuildReceipt::loadLatest($this->fx->root)->rollback($this->fx->root);
        $this->assertFileExists($this->fx->root . '/app/Controllers/A.class.php');
        $this->assertCount(1, $result['skipped']);

        BuildReceipt::loadLatest($this->fx->root)->rollback($this->fx->root, null, true);
        $this->assertFileDoesNotExist($this->fx->root . '/app/Controllers/A.class.php');
    }

    public function testContinuedSessionKeepsAskingBeforeCommands(): void
    {
        $this->fx->installFakeCli();
        $r = BuildReceipt::begin('earlier session');
        $r->autosaveTo($this->fx->root);
        $r->recordBeforeWrite('app/Migrations/x.php', $this->fx->root . '/app/Migrations/x.php');
        $r->markStatus(BuildReceipt::STATUS_COMPLETE);

        $loaded = BuildReceipt::loadById($this->fx->root, $r->id);   // what --continue loads
        $this->assertTrue($loaded->modelWroteFiles);

        $asked = [];
        $tool  = new \Taphra\Ai\Builder\Tools\RunCommandTool($this->fx->root, function (string $m) use (&$asked) { $asked[] = $m; return false; });
        $tool->trackWith($loaded);
        $this->assertArrayHasKey('error', $tool->execute(['command' => 'list']));
        $this->assertCount(1, $asked);
        $this->assertSame([], $this->fx->calls());
    }

    public function testOlderReceiptsWithFileChangesCountAsWritten(): void
    {
        @mkdir($this->fx->root . '/app/tmp/ai_builds', 0777, true);
        file_put_contents($this->fx->root . '/app/tmp/ai_builds/20260101000000.json', json_encode([
            'id' => '20260101000000', 'timestamp' => 't', 'description' => 'old',
            'files_created' => ['app/x.php'], 'files_overwritten' => [], 'files_patched' => [], 'migrations_run' => [],
        ]));
        file_put_contents($this->fx->root . '/app/tmp/ai_builds/20260101000001.json', json_encode([
            'id' => '20260101000001', 'timestamp' => 't', 'description' => 'migrations only',
            'files_created' => [], 'files_overwritten' => [], 'files_patched' => [], 'migrations_run' => ['3'],
        ]));

        $this->assertTrue(BuildReceipt::loadById($this->fx->root, '20260101000000')->modelWroteFiles);
        $this->assertFalse(BuildReceipt::loadById($this->fx->root, '20260101000001')->modelWroteFiles);
    }

    public function testInvalidReceiptIdsAreRejected(): void
    {
        $this->assertNull(BuildReceipt::loadById($this->fx->root, '../../outside/x'));
        $this->assertFalse(BuildReceipt::isValidId('a/b'));
        $this->assertTrue(BuildReceipt::isValidId('20260328143200-2'));
    }

    // ── Commands: created files and migrations are recorded ───────────────────

    public function testFilesCreatedByCommandsAndMigrationsAreRolledBack(): void
    {
        $this->fx->installFakeCli();
        $this->fx->writeMigrationState([1, 2]);

        $provider = new ScriptedProvider([
            ScriptedProvider::toolCalls([['run_command', ['command' => 'make:controller Post']]]),
            function () {
                // Simulate a migration having run during the build.
                $this->fx->writeMigrationState([1, 2, 3]);
                return ScriptedProvider::toolCalls([['run_command', ['command' => 'migration status']]]);
            },
            ScriptedProvider::text('Done.'),
        ]);
        // The generator creates files, so it needs the file-write approval.
        $builder = $this->builder($provider, fn() => true);
        $builder->execute($this->plan(), 'post');
        $receipt = BuildReceipt::loadLatest($this->fx->root);

        $this->assertContains('app/Controllers/PostController.class.php', $receipt->filesCreated);
        $this->assertSame(['3'], $receipt->migrationsRun);

        $result = $receipt->rollback($this->fx->root);
        $this->assertTrue($result['ok'], json_encode($result));
        $this->assertFileDoesNotExist($this->fx->root . '/app/Controllers/PostController.class.php');

        $calls = $this->fx->calls();
        $last  = json_decode((string) end($calls) ?: 'null', true);
        $this->assertSame(['migration', 'down', '2'], $last['cli'] ?? null, 'rollback uses the project CLI');
    }

    // ── --model reaches every model call ──────────────────────────────────────

    public function testProviderOptionsReachPlanAndAgentCalls(): void
    {
        $provider = new ScriptedProvider([ScriptedProvider::plan(), ScriptedProvider::text('Done.')]);
        $builder  = $this->builder($provider, fn() => true, ['model' => 'chosen-model']);

        $plan = $builder->plan('posts');
        $builder->execute($plan, 'posts');

        $this->assertCount(2, $provider->calls);
        foreach ($provider->calls as $call) {
            $this->assertSame('chosen-model', $call['options']['model'] ?? null);
        }
    }

    public function testTrackingProviderCallOptionsWinOverDefaults(): void
    {
        $inner = new ScriptedProvider();
        $p     = new TokenTrackingProvider($inner, new TokenTracker(), ['model' => 'a', 'temperature' => 0]);
        $p->complete([['role' => 'user', 'content' => 'x']], ['model' => 'b']);
        $this->assertSame(['model' => 'b', 'temperature' => 0], $inner->calls[0]['options']);
    }
}
