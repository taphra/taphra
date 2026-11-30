<?php

use PHPUnit\Framework\TestCase;
use Taphra\Ai\Builder\Tools\UpdateFileTool;

require_once __DIR__ . '/BuilderTestSupport.php';

/**
 * update_file refuses a search text that matches more than one place, as
 * its input schema promises, and asks the model for more context. A search
 * text that matches once is still patched.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('ai-builder')]
class UpdateFileToolFixTest extends TestCase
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

    public static function repeatedSearches(): array
    {
        return [
            'two separate matches' => ["all:\n  GET a: x/index\n  GET b: x/index\n", 'x/index'],
            'overlapping matches'  => ["all:\n  GET a: aaa\n", 'aa'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('repeatedSearches')]
    public function testASearchTextThatMatchesTwiceIsRefused(string $content, string $search): void
    {
        $file = $this->fx->root . '/app/Config/routes.yml';
        file_put_contents($file, $content);
        $asked = 0;
        $tool  = new UpdateFileTool($this->fx->root, function () use (&$asked): bool {
            $asked++;
            return true;
        });

        $result = $tool->execute(['path' => 'app/Config/routes.yml', 'search' => $search, 'replace' => 'changed']);

        $this->assertArrayHasKey('error', $result);
        $this->assertStringContainsString('more than once', $result['error']);
        $this->assertStringContainsString('surrounding lines', $result['error']);
        $this->assertSame(0, $asked, 'the user is not asked about a patch that is refused');
        $this->assertSame($content, file_get_contents($file));
        $this->assertSame([], $tool->patchedFiles());
    }

    public function testASearchTextThatMatchesOnceIsPatched(): void
    {
        $file = $this->fx->root . '/app/Config/routes.yml';
        file_put_contents($file, "all:\n  GET a: x/index\n  GET b: x/index\n");
        $tool = new UpdateFileTool($this->fx->root, fn() => true);

        $result = $tool->execute(['path' => 'app/Config/routes.yml', 'search' => 'GET b: x/index', 'replace' => 'GET b: y/index']);

        $this->assertSame(['ok' => true, 'path' => 'app/Config/routes.yml'], $result);
        $this->assertSame("all:\n  GET a: x/index\n  GET b: y/index\n", file_get_contents($file));
    }
}
