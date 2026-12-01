<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Taphra\Ai\Mcp\McpStdioServer;
use Taphra\Config;
use Taphra\Console\Commands\McpServeCommand;

/**
 * Regression tests for #7: `php taphra mcp:serve` describes the server with
 * the mcpServerOptions() of the McpController it serves (title, instructions
 * and the rest), as the HTTP endpoint does. It used to read app.app_name only.
 */
#[Group('unit')]
#[Group('mcp')]
class McpServeCommandFixTest extends TestCase
{
    /** @var string[] files and folders this test made, removed in tearDown() */
    private array $created = [];

    private string $suffix;

    private mixed $savedAppName;

    /** A unique class suffix, and app.app_name saved. */
    protected function setUp(): void
    {
        $this->suffix       = 'S' . bin2hex(random_bytes(4));
        $this->savedAppName = Config::get('app.app_name');
    }

    /** Remove the controllers folder and put app.app_name back. */
    protected function tearDown(): void
    {
        Config::set('app.app_name', $this->savedAppName);
        foreach (array_reverse($this->created) as $path) {
            is_dir($path) ? @rmdir($path) : @unlink($path);
        }
    }

    public function testStdioReportsTheControllersServerOptions(): void
    {
        Config::set('app.app_name', 'from-app-yml');
        $dir = $this->controllers(<<<'PHP'
    protected function mcpServerOptions(): array
    {
        return ['name' => 'change-desk', 'title' => 'An app built on Taphra', 'instructions' => 'Call list_changes first.'];
    }
PHP);

        $command = new McpServeCommand();
        [$discovery, $problems] = $command->buildDiscovery($dir);
        $this->assertSame([], $problems);

        $info = $this->initialize(new McpStdioServer($discovery, $this->options($command)));
        $this->assertSame('change-desk', $info['serverInfo']['name']);
        $this->assertSame('An app built on Taphra', $info['serverInfo']['title'] ?? null);
        $this->assertSame('Call list_changes first.', $info['instructions'] ?? null);
    }

    public function testWithoutServerOptionsTheNameStillComesFromAppYml(): void
    {
        Config::set('app.app_name', 'from-app-yml');
        $command = new McpServeCommand();
        [$discovery] = $command->buildDiscovery($this->controllers(''));

        $this->assertSame(['name' => 'from-app-yml'], $this->options($command));
        $info = $this->initialize(new McpStdioServer($discovery, $this->options($command)));
        $this->assertSame('from-app-yml', $info['serverInfo']['name']);
        $this->assertArrayNotHasKey('instructions', $info);
    }

    public function testAControllerWhoseOptionsThrowIsReportedNotFatal(): void
    {
        $command = new McpServeCommand();
        [, $problems] = $command->buildDiscovery($this->controllers(<<<'PHP'
    protected function mcpServerOptions(): array
    {
        throw new \RuntimeException('no config');
    }
PHP));

        $this->assertCount(1, $problems);
        $this->assertStringContainsString('no config', $problems[0]);
    }

    /**
     * Write a controllers folder with one McpController subclass that has one
     * tool and $body as extra class members.
     */
    private function controllers(string $body): string
    {
        $dir = sys_get_temp_dir() . '/taphra_mcp_serve_fix_' . $this->suffix . '_' . count($this->created);
        mkdir($dir);
        $this->created[] = $dir;
        $class = 'ChangeDesk' . $this->suffix . count($this->created) . 'McpController';
        $file  = "$dir/$class.class.php";
        file_put_contents($file, <<<PHP
<?php
class $class extends \\Taphra\\Ai\\Mcp\\McpController
{
    #[\\Taphra\\Ai\\Mcp\\McpTool(name: 'list_changes', description: 'List the changes')]
    public function listChanges(array \$params): array
    {
        return [];
    }
$body
}
PHP);
        $this->created[] = $file;
        return $dir;
    }

    /**
     * The options execute() gives McpStdioServer (through reflection, so the
     * test also runs against 1.0.0, where serverOptions() was private).
     *
     * @return array<string, mixed>
     */
    private function options(McpServeCommand $command): array
    {
        return (new ReflectionMethod($command, 'serverOptions'))->invoke($command);
    }

    /**
     * Send initialize to $server over in-memory streams and return its result.
     *
     * @return array<string, mixed>
     */
    private function initialize(McpStdioServer $server): array
    {
        $in  = fopen('php://memory', 'w+');
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        fwrite($in, json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-11-25']]) . "\n");
        rewind($in);
        $server->serve($in, $out, $err);
        rewind($out);
        return json_decode((string) stream_get_contents($out), true)['result'];
    }
}
