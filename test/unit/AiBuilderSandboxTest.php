<?php

use PHPUnit\Framework\TestCase;
use Taphra\Ai\Builder\ProjectSandbox;
use Taphra\Ai\Builder\SandboxViolation;
use Taphra\Ai\Builder\Tools\CreateFileTool;
use Taphra\Ai\Builder\Tools\ListFilesTool;
use Taphra\Ai\Builder\Tools\ReadFileTool;
use Taphra\Ai\Builder\Tools\UpdateFileTool;

require_once __DIR__ . '/BuilderTestSupport.php';

/**
 * Path containment for the AI builder's file tools: each escape found in
 * the audit, plus absolute paths, NUL bytes and symbolic links.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('ai-builder')]
class AiBuilderSandboxTest extends TestCase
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

    private function create(string $path, string $content = "<?php\n"): mixed
    {
        return (new CreateFileTool($this->fx->root, fn() => true))->execute(['path' => $path, 'content' => $content]);
    }

    // ── create_file ───────────────────────────────────────────────────────────

    public function testCreateRejectsTraversalThroughMissingDirectories(): void
    {
        $result = $this->create('app/../../x/x.php');

        $this->assertArrayHasKey('error', $result);
        $this->assertFileDoesNotExist($this->fx->dir . '/x/x.php');
        $this->assertDirectoryDoesNotExist($this->fx->dir . '/x');
    }

    public function testCreateRejectsSiblingFolderWithSamePrefix(): void
    {
        // Root .../p must not accept .../p2 (prefix check without a trailing separator).
        $result = $this->create('app/../../p2/app/evil.php');

        $this->assertArrayHasKey('error', $result);
        $this->assertFileDoesNotExist($this->fx->sibling . '/app/evil.php');
    }

    public function testCreateRejectsSiblingFolderThatDoesNotExistYet(): void
    {
        $result = $this->create('app/../../p3/new/evil.php');

        $this->assertArrayHasKey('error', $result);
        $this->assertDirectoryDoesNotExist($this->fx->dir . '/p3');
    }

    public function testCreateRejectsAbsolutePath(): void
    {
        $result = $this->create($this->fx->root . '/app/Controllers/X.class.php');
        $this->assertArrayHasKey('error', $result);
        $this->assertStringContainsString('Absolute', $result['error']);

        $result = $this->create('/app/Controllers/X.class.php');
        $this->assertArrayHasKey('error', $result);
        $this->assertFileDoesNotExist($this->fx->root . '/app/Controllers/X.class.php');
    }

    public function testCreateRejectsNulByte(): void
    {
        $result = $this->create("app/Controllers/X.class.php\0.txt");
        $this->assertArrayHasKey('error', $result);
        $this->assertStringContainsString('NUL', $result['error']);
    }

    public function testCreateRejectsStreamWrapperAndHome(): void
    {
        $this->assertArrayHasKey('error', $this->create('phar://app/x.php'));
        $this->assertArrayHasKey('error', $this->create('~/app/x.php'));
    }

    public function testCreateRejectsDanglingSymlinkPointingOutside(): void
    {
        // A link whose target does not exist yet: writing through it would create the target.
        symlink($this->fx->outside . '/created-by-link.php', $this->fx->root . '/app/evil.php');

        $result = $this->create('app/evil.php');

        $this->assertArrayHasKey('error', $result);
        $this->assertFileDoesNotExist($this->fx->outside . '/created-by-link.php');
    }

    public function testCreateRejectsSymlinkedDirectoryPointingOutside(): void
    {
        symlink($this->fx->outside, $this->fx->root . '/app/linked');

        $result = $this->create('app/linked/sub/evil.php');

        $this->assertArrayHasKey('error', $result);
        $this->assertDirectoryDoesNotExist($this->fx->outside . '/sub');
    }

    public function testCreateRejectsSymlinkInsideRootThatLeavesApp(): void
    {
        mkdir($this->fx->root . '/vendor');
        symlink($this->fx->root . '/vendor', $this->fx->root . '/app/vendorlink');

        $result = $this->create('app/vendorlink/evil.php');

        $this->assertArrayHasKey('error', $result);
        $this->assertFileDoesNotExist($this->fx->root . '/vendor/evil.php');
    }

    public function testCreateRejectsPathsOutsideApp(): void
    {
        $this->assertArrayHasKey('error', $this->create('composer.json', '{}'));
        $this->assertArrayHasKey('error', $this->create('app', 'x'));
    }

    public function testCreateRejectsReceiptDirectory(): void
    {
        $result = $this->create('app/tmp/ai_builds/1.json', '{}');
        $this->assertArrayHasKey('error', $result);
    }

    public function testCreateAllowsNormalPathsAndNewDirectories(): void
    {
        $result = $this->create('app/Views/posts/../posts/index.tpl.php', 'hello');

        $this->assertTrue($result['ok'] ?? false, json_encode($result));
        $this->assertSame('app/Views/posts/index.tpl.php', $result['path']);
        $this->assertStringEqualsFile($this->fx->root . '/app/Views/posts/index.tpl.php', 'hello');
    }

    // ── update_file ───────────────────────────────────────────────────────────

    public function testUpdateRejectsSiblingFolderWithSamePrefix(): void
    {
        file_put_contents($this->fx->sibling . '/app/routes.yml', "all:\n");

        $tool   = new UpdateFileTool($this->fx->root, fn() => true);
        $result = $tool->execute(['path' => 'app/../../p2/app/routes.yml', 'search' => 'all:', 'replace' => 'hacked:']);

        $this->assertArrayHasKey('error', $result);
        $this->assertStringEqualsFile($this->fx->sibling . '/app/routes.yml', "all:\n");
    }

    public function testUpdateRejectsSymlinkToOutsideFile(): void
    {
        file_put_contents($this->fx->outside . '/secret.yml', "all:\n");
        symlink($this->fx->outside . '/secret.yml', $this->fx->root . '/app/Config/link.yml');

        $tool   = new UpdateFileTool($this->fx->root, fn() => true);
        $result = $tool->execute(['path' => 'app/Config/link.yml', 'search' => 'all:', 'replace' => 'hacked:']);

        $this->assertArrayHasKey('error', $result);
        $this->assertStringEqualsFile($this->fx->outside . '/secret.yml', "all:\n");
    }

    // ── read_file ─────────────────────────────────────────────────────────────

    public function testReadRejectsSiblingFolderWithSamePrefix(): void
    {
        file_put_contents($this->fx->sibling . '/secret.txt', 'secret');

        $result = (new ReadFileTool($this->fx->root))->execute(['path' => '../p2/secret.txt']);

        $this->assertArrayHasKey('error', $result);
        $this->assertArrayNotHasKey('content', $result);
    }

    public function testReadRejectsSymlinkToOutsideFile(): void
    {
        file_put_contents($this->fx->outside . '/secret.txt', 'secret');
        symlink($this->fx->outside . '/secret.txt', $this->fx->root . '/app/link.txt');

        $result = (new ReadFileTool($this->fx->root))->execute(['path' => 'app/link.txt']);

        $this->assertArrayHasKey('error', $result);
    }

    public function testReadRejectsAbsolutePathAndEnvFile(): void
    {
        file_put_contents($this->fx->root . '/.env', 'API_KEY=secret');

        $tool = new ReadFileTool($this->fx->root);
        $this->assertArrayHasKey('error', $tool->execute(['path' => '/etc/passwd']));
        $this->assertArrayHasKey('error', $tool->execute(['path' => '.env']));
        $this->assertArrayHasKey('error', $tool->execute(['path' => "app/Config/routes.yml\0"]));
    }

    public function testReadAllowsProjectFile(): void
    {
        $result = (new ReadFileTool($this->fx->root))->execute(['path' => 'app/Config/routes.yml']);
        $this->assertSame("all:\n  GET home: home/index\n", $result['content'] ?? null);
    }

    // ── list_files ────────────────────────────────────────────────────────────

    public function testListRejectsSiblingFolderWithSamePrefix(): void
    {
        $result = (new ListFilesTool($this->fx->root))->execute(['directory' => '../p2']);
        $this->assertArrayHasKey('error', $result);
    }

    public function testListRejectsSymlinkedDirectoryPointingOutside(): void
    {
        file_put_contents($this->fx->outside . '/secret.txt', 'x');
        symlink($this->fx->outside, $this->fx->root . '/app/linked');

        $tool = new ListFilesTool($this->fx->root);
        $this->assertArrayHasKey('error', $tool->execute(['directory' => 'app/linked']));

        // Listing app/ shows the link by name but never what is behind it.
        $files = $tool->execute(['directory' => 'app'])['files'];
        $this->assertContains('app/linked', $files);
        $this->assertNotContains('app/linked/secret.txt', $files);
    }

    public function testListSkipsEnvFiles(): void
    {
        file_put_contents($this->fx->root . '/app/.env', 'x');
        $files = (new ListFilesTool($this->fx->root))->execute(['directory' => 'app'])['files'];
        $this->assertContains('app/Config/routes.yml', $files);
        $this->assertNotContains('app/.env', $files);
    }

    // ── Case-insensitive file systems (macOS, Windows) ────────────────────────

    public static function secretVariants(): array
    {
        return [
            'upper .ENV'         => ['.ENV'],
            'mixed .Env.local'   => ['.Env.local'],
            'upper .GIT'         => ['.GIT/config'],
            'trailing dot'       => ['.git./config'],
            'trailing space'     => ['.env '],
            'data stream'        => ['.env::$DATA'],
            'nested upper'       => ['app/.ENV.production'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('secretVariants')]
    public function testSecretsAreRefusedInAnyCaseAndSpelling(string $path): void
    {
        $sb = new ProjectSandbox($this->fx->root);
        $this->expectException(SandboxViolation::class);
        $sb->resolveForRead($path);
    }

    public static function receiptDirVariants(): array
    {
        return [
            ['app/TMP/ai_builds/r.json'],
            ['app/tmp/AI_BUILDS/r.json'],
            ['app/tmp/ai_builds./r.json'],
            ['app/tmp/ai_builds /r.json'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('receiptDirVariants')]
    public function testReceiptDirectoryIsProtectedInAnyCaseAndSpelling(string $path): void
    {
        $this->assertArrayHasKey('error', $this->create($path, '{}'));
    }

    public function testWindowsShortNamesAreRefused(): void
    {
        $sb = new ProjectSandbox($this->fx->root);
        foreach (['GIT~1/config', 'ENV~1', 'app/TMP~1/ai_builds/r.json', 'app/Views/PROGRA~2/x.php'] as $path) {
            try {
                $sb->normalise($path);
                $this->fail("accepted {$path}");
            } catch (SandboxViolation $e) {
                $this->assertStringContainsString('short names', $e->getMessage());
            }
        }
        $this->assertArrayHasKey('error', (new ReadFileTool($this->fx->root))->execute(['path' => 'ENV~1']));
        $this->assertArrayHasKey('error', $this->create('app/TMP~1/ai_builds/r.json', '{}'));
        // A tilde without a digit is an ordinary character.
        $this->assertSame('app/Views/a~b.tpl.php', $sb->normalise('app/Views/a~b.tpl.php'));
    }

    public function testColonsAndDotOnlySegmentsAreRefused(): void
    {
        $sb = new ProjectSandbox($this->fx->root);
        foreach (['app/x.php:stream', 'app/C:x.php', 'app/.../x.php', 'app/. /x.php'] as $path) {
            try {
                $sb->resolveForWrite($path);
                $this->fail("accepted {$path}");
            } catch (SandboxViolation) {
                $this->addToAssertionCount(1);
            }
        }
        // Ordinary dotted names still work.
        $this->assertSame('app/Views/a.b/x.tpl.php', $sb->resolveForWrite('app/Views/a.b/x.tpl.php')[0]);
    }

    public function testListSkipsSecretsInAnyCase(): void
    {
        file_put_contents($this->fx->root . '/app/.ENV', 'x');
        mkdir($this->fx->root . '/app/.Git');
        file_put_contents($this->fx->root . '/app/.Git/config', 'x');
        $files = (new ListFilesTool($this->fx->root))->execute(['directory' => 'app'])['files'];
        $this->assertNotContains('app/.ENV', $files);
        $this->assertNotContains('app/.Git/config', $files);
    }

    // ── ProjectSandbox directly ───────────────────────────────────────────────

    public function testNormaliseResolvesDotSegmentsLexically(): void
    {
        $sb = new ProjectSandbox($this->fx->root);
        $this->assertSame('app/Controllers/X.php', $sb->normalise('./app//Views/../Controllers/X.php'));
        $this->assertSame('app/x.php', $sb->normalise('app\\x.php'));

        $this->expectException(SandboxViolation::class);
        $sb->normalise('app/../../outside');
    }

    public function testPathEscapesUsesTrailingSeparator(): void
    {
        $sb = new ProjectSandbox($this->fx->root);
        $this->assertTrue($sb->pathEscapes($this->fx->sibling . '/app'));
        $this->assertTrue($sb->pathEscapes('../p2'));
        $this->assertTrue($sb->pathEscapes('/etc/passwd'));
        $this->assertTrue($sb->pathEscapes('~/x'));
        $this->assertFalse($sb->pathEscapes('app/Controllers'));
        $this->assertFalse($sb->pathEscapes($this->fx->root . '/app'));
        $this->assertFalse($sb->pathEscapes('Post'));
    }
}
