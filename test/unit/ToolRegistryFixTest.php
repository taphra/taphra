<?php

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * ToolRegistry::discover() registers only the app's own tools (declared in
 * app/AiTools/) and skips abstract tools and tools whose constructor needs
 * arguments, instead of throwing. Other AiTool classes loaded in the
 * process (the builder's tools, a tool declared elsewhere) are left out.
 *
 * APP_PATH is a constant, so discovery runs in a child process with its own
 * app folder.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
class ToolRegistryFixTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $base      = rtrim(getenv('TAPHRA_TEST_TMP') ?: sys_get_temp_dir(), '/');
        $this->dir = $base . '/taphra-toolregistry-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/app/AiTools', 0777, true);

        $tool = static fn(string $head, string $name, string $extra = ''): string => "<?php\n{$head} extends \\Taphra\\Ai\\AiTool\n{\n{$extra}"
            . "    public function name(): string { return '{$name}'; }\n"
            . "    public function description(): string { return 'test'; }\n"
            . "    public function inputSchema(): array { return ['type' => 'object']; }\n"
            . "    public function execute(array \$params): mixed { return 'ok'; }\n}\n";

        file_put_contents($this->dir . '/app/AiTools/PingFixTool.php', $tool('class PingFixTool', 'ping_fix'));
        file_put_contents($this->dir . '/app/AiTools/NeedsArgFixTool.php', $tool('class NeedsArgFixTool', 'needs_arg_fix',
            "    public function __construct(string \$root) {}\n"));
        file_put_contents($this->dir . '/app/AiTools/BaseFixTool.php', $tool('abstract class BaseFixTool', 'base_fix'));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/app/AiTools/*.php') ?: [] as $file) {
            unlink($file);
        }
        foreach ([$this->dir . '/app/AiTools', $this->dir . '/app', $this->dir] as $dir) {
            if (is_dir($dir)) {
                rmdir($dir);
            }
        }
    }

    public function testOnlyTheAppToolsThatCanBeBuiltAreRegistered(): void
    {
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        $code = 'define("APP_PATH", ' . var_export($this->dir . '/app', true) . ');'
            . 'require ' . var_export($autoload, true) . ';'
            // A framework tool whose constructor needs the project root.
            . 'class_exists(Taphra\Ai\Builder\Tools\ReadFileTool::class);'
            // A tool declared outside app/AiTools/.
            . 'class OutsideFixTool extends Taphra\Ai\AiTool {'
            . ' public function name(): string { return "outside_fix"; }'
            . ' public function description(): string { return "test"; }'
            . ' public function inputSchema(): array { return ["type" => "object"]; }'
            . ' public function execute(array $params): mixed { return "ok"; } }'
            . '$names = array_map(fn($t) => $t->name(), Taphra\Ai\ToolRegistry::getInstance()->all());'
            . 'sort($names);'
            . 'echo json_encode($names);';

        $process = new Process([PHP_BINARY, '-r', $code], null, null, null, 30);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        $this->assertSame('["ping_fix"]', trim($process->getOutput()));
    }
}
