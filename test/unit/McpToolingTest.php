<?php

use PHPUnit\Framework\TestCase;
use Taphra\Ai\Mcp\McpClassFinder;
use Taphra\Ai\Mcp\McpServer;
use Taphra\Console\Commands\MakeMcpCommand;
use Taphra\Console\Commands\McpServeCommand;

/**
 * mcp:serve controller discovery, make:mcp output and the framework copies
 * of the attribute classes.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('mcp')]
class McpToolingTest extends TestCase
{
    /** @var string[] files and directories this test created, deleted in tearDown */
    private array $created = [];
    private string $root;
    private string $suffix;

    protected function setUp(): void
    {
        $this->suffix = 'T' . bin2hex(random_bytes(4));
        $this->root   = sys_get_temp_dir() . '/taphra_mcp_tooling_' . $this->suffix;
        $this->mkdir($this->root);
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->created) as $path) {
            if (is_file($path)) {
                unlink($path);
            } elseif (is_dir($path)) {
                @rmdir($path);
            }
        }
    }

    private function mkdir(string $dir): string
    {
        $missing = [];
        for ($d = $dir; !is_dir($d); $d = dirname($d)) {
            $missing[] = $d;
        }
        foreach (array_reverse($missing) as $d) {
            mkdir($d, 0755);
            $this->created[] = $d;
        }
        return $dir;
    }

    private function write(string $path, string $content): string
    {
        $this->mkdir(dirname($path));
        file_put_contents($path, $content);
        $this->created[] = $path;
        return $path;
    }

    /** php -l in a separate process: catches compile errors such as calls inside attributes. */
    private function assertLints(string $file): void
    {
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, "php -l failed for $file:\n" . implode("\n", $out));
    }

    private function call(\Taphra\Ai\Mcp\McpDiscovery $d, string $method, array $params = []): array
    {
        $s = new McpServer($d);
        return json_decode($s->encode($s->handleMessage(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params])), true);
    }

    // ── Class finder ──────────────────────────────────────────────────────────

    public function testClassesInFileReadsNamespacesAndSkipsAnonymousClasses(): void
    {
        $f = $this->write($this->root . '/a.php', "<?php\nnamespace Foo\\Bar;\n\$x = new class {};\n\$n = Baz::class;\nfinal class Qux {}\n");
        $this->assertSame(['Foo\\Bar\\Qux'], McpClassFinder::classesInFile($f));

        $g = $this->write($this->root . '/b.class.php', "<?php\nabstract class GlobalOne {}\nclass GlobalTwo extends GlobalOne {}\n");
        $this->assertSame(['GlobalOne', 'GlobalTwo'], McpClassFinder::classesInFile($g));
    }

    private function writeControllerTree(): string
    {
        $s   = $this->suffix;
        $dir = $this->mkdir($this->root . '/Controllers');

        // Global base class in its own file, as in the skeleton (no autoloader knows it).
        $this->write("$dir/AppMcp{$s}Controller.class.php", "<?php\nabstract class AppMcp{$s}Controller extends \\Taphra\\Ai\\Mcp\\McpController {}\n");

        $this->write("$dir/Post{$s}McpController.class.php", <<<PHP
<?php
use Taphra\\Ai\\Mcp\\McpTool;
use Taphra\\Ai\\Mcp\\McpResource;
class Post{$s}McpController extends AppMcp{$s}Controller
{
    #[McpTool(name: 'list_posts', description: 'List posts')]
    public function listPosts(array \$p): array { return [['id' => 1]]; }

    #[McpResource(uri: 'posts://list', name: 'Posts', description: 'Posts')]
    public function postsResource(array \$p): string { return '[]'; }
}
PHP);

        // Namespaced controller in a sub folder, plain .php extension.
        $this->write("$dir/Admin/Stats{$s}McpController.php", <<<PHP
<?php
namespace Fx{$s}\\Controllers\\Admin;

use Taphra\\Ai\\Mcp\\McpTool;

class Stats{$s}McpController
{
    #[McpTool(name: 'stats', description: 'Stats')]
    public function stats(array \$p): array { return ['users' => 3]; }
}
PHP);

        // An aggregator with no attributes of its own that registers another class.
        $this->write("$dir/Hub{$s}McpController.class.php", <<<PHP
<?php
use Taphra\\Ai\\Mcp\\McpTool;
class Hub{$s}Extra
{
    #[McpTool(name: 'hub_extra', description: 'Registered by the hub')]
    public function extra(array \$p): string { return 'extra'; }
}
class Hub{$s}McpController extends AppMcp{$s}Controller
{
    public function __construct()
    {
        parent::__construct();
        \$this->discovery->discover(new Hub{$s}Extra());
        \$this->discovery->discover(new Post{$s}McpController());
    }
}
PHP);

        // Unrelated controller: must not be loaded as an MCP controller.
        $this->write("$dir/Home{$s}Controller.class.php", "<?php\nclass Home{$s}Controller { public function index() { echo 'side effect'; } }\n");

        return $dir;
    }

    public function testFinderFindsEveryMcpControllerNamespacedOrNot(): void
    {
        $s   = $this->suffix;
        $dir = $this->writeControllerTree();

        $found = (new McpClassFinder())->find($dir, [\Taphra\Ai\Mcp\McpController::class]);
        sort($found);

        $this->assertSame([
            "Fx{$s}\\Controllers\\Admin\\Stats{$s}McpController",
            "Hub{$s}Extra",
            "Hub{$s}McpController",
            "Post{$s}McpController",
        ], $found);
    }

    public function testServeDiscoversAllControllersNotOnlyTheFirstFile(): void
    {
        $dir = $this->writeControllerTree();

        ob_start();
        [$discovery, $problems] = (new McpServeCommand())->buildDiscovery($dir);
        $stray = ob_get_clean();

        $this->assertSame('', $stray, 'discovery must not print to stdout');
        $names = array_column($discovery->getTools(), 'name');
        sort($names);
        $this->assertSame(['hub_extra', 'list_posts', 'stats'], $names);
        $this->assertSame(['posts://list'], array_column($discovery->getResources(), 'uri'));

        $r = $this->call($discovery, 'tools/call', ['name' => 'stats']);
        $this->assertSame(['users' => 3], $r['result']['structuredContent']);
    }

    // ── make:mcp ──────────────────────────────────────────────────────────────

    public function testMakeMcpBareStubCompilesLoadsAndIsDiscoveredInGlobalApp(): void
    {
        $s   = $this->suffix;
        $dir = $this->mkdir($this->root . '/app/Controllers');
        $this->write("$dir/AppController.class.php", "<?php\n\nclass AppController extends Controller\n{\n}\n");

        $written = (new MakeMcpCommand())->generate("Post{$s}", null, $dir);
        foreach ((array) $written as $f) {
            $this->created[] = $f;
        }

        $this->assertSame(["$dir/AppMcpController.class.php", "$dir/Post{$s}McpController.class.php"], $written);
        $code = file_get_contents("$dir/Post{$s}McpController.class.php");
        $this->assertStringNotContainsString('namespace', $code);
        $this->assertStringNotContainsString('ucfirst(', $code);
        foreach ($written as $f) {
            $this->assertLints($f);
        }

        [$discovery] = (new McpServeCommand())->buildDiscovery($dir);
        $snake = strtolower(preg_replace('/([A-Z])/', '_$1', lcfirst("Post{$s}")));
        $this->assertContains("get_{$snake}", array_column($discovery->getTools(), 'name'));
        $this->assertContains("describe_{$snake}", array_column($discovery->getPrompts(), 'name'));

        $r = $this->call($discovery, 'prompts/get', ['name' => "describe_{$snake}", 'arguments' => ['id' => 4]]);
        $this->assertSame('text', $r['result']['messages'][0]['content']['type']);
    }

    public function testMakeMcpFromDataStoreInNamespacedApp(): void
    {
        $s    = $this->suffix;
        $ns   = "Fx{$s}N";
        $ctrl = $this->mkdir($this->root . '/nsapp/Controllers');
        $ds   = $this->mkdir($this->root . '/nsapp/DataStores');
        $this->write("$ctrl/AppController.php", "<?php\nnamespace {$ns}\\Controllers;\n\nclass AppController extends \\Taphra\\Controller {}\n");
        $this->write("$ds/Article{$s}DataStore.php", <<<PHP
<?php
namespace {$ns}\\DataStores;

class Article{$s}DataStore extends \\Taphra\\DataStore
{
    public \$objectName = 'articles';
    protected \$casts    = ['id' => 'int', 'title' => 'string', 'published' => 'bool'];
    protected \$fillable = ['title', 'published'];
}
PHP);

        $written = (new MakeMcpCommand())->generate("Article{$s}", "Article{$s}DataStore", $ctrl, $ds);
        foreach ((array) $written as $f) {
            $this->created[] = $f;
        }
        $this->assertCount(2, $written);

        $code = file_get_contents("$ctrl/Article{$s}McpController.php");
        $this->assertStringContainsString("namespace {$ns}\\Controllers;", $code);
        $this->assertStringContainsString("use {$ns}\\DataStores\\Article{$s}DataStore;", $code);
        $this->assertStringContainsString("new \\Taphra\\Criteria('id', '=',", $code);
        $base = file_get_contents("$ctrl/AppMcpController.php");
        $this->assertStringContainsString("namespace {$ns}\\Controllers;", $base);
        foreach ($written as $f) {
            $this->assertLints($f);
        }

        [$discovery] = (new McpServeCommand())->buildDiscovery($ctrl);
        $snake = strtolower(preg_replace('/([A-Z])/', '_$1', lcfirst("Article{$s}")));
        $tools = array_column($discovery->getTools(), null, 'name');
        $this->assertArrayHasKey("create_{$snake}", $tools);
        $this->assertSame('boolean', $tools["create_{$snake}"]['inputSchema']['properties']['published']['type']);
        $this->assertArrayHasKey("delete_{$snake}", $tools);
        $this->assertSame(["{$snake}s://list"], array_column($discovery->getResources(), 'uri'));
    }

    public function testMakeMcpFromGlobalDataStoreInGlobalApp(): void
    {
        $s    = $this->suffix;
        $ctrl = $this->mkdir($this->root . '/gapp/Controllers');
        $ds   = $this->mkdir($this->root . '/gapp/DataStores');
        $this->write("$ds/AppG{$s}DataStore.class.php", "<?php\nclass AppG{$s}DataStore extends \\Taphra\\DataStore {}\n");
        $this->write("$ds/Note{$s}DataStore.class.php", "<?php\nclass Note{$s}DataStore extends AppG{$s}DataStore\n{\n    public \$objectName = 'notes';\n    protected \$fillable = ['body', 'user_id'];\n}\n");

        $written = (new MakeMcpCommand())->generate("Note{$s}", "Note{$s}DataStore", $ctrl, $ds);
        foreach ((array) $written as $f) {
            $this->created[] = $f;
        }
        $code = file_get_contents("$ctrl/Note{$s}McpController.class.php");
        $this->assertStringNotContainsString('namespace', $code);
        $this->assertStringContainsString("new Note{$s}DataStore()", $code);
        foreach ($written as $f) {
            $this->assertLints($f);
        }

        [$discovery] = (new McpServeCommand())->buildDiscovery($ctrl);
        $snake = strtolower(preg_replace('/([A-Z])/', '_$1', lcfirst("Note{$s}")));
        $tools = array_column($discovery->getTools(), null, 'name');
        $this->assertSame('integer', $tools["create_{$snake}"]['inputSchema']['properties']['user_id']['type']);
    }

    public function testMakeMcpRefusesToOverwrite(): void
    {
        $dir = $this->mkdir($this->root . '/x/Controllers');
        $this->write("$dir/ThingMcpController.class.php", "<?php\n");
        $this->assertNull((new MakeMcpCommand())->generate('Thing', null, $dir));
        $this->assertSame("<?php\n", file_get_contents("$dir/ThingMcpController.class.php"));
    }

    public static function badNames(): array
    {
        return [
            'quote breaks out of a string' => ["Post'; system('id'); //"],
            'path traversal'               => ['../../evil'],
            'leading underscore'           => ['_Post'],
            'leading digit'                => ['1Post'],
            'dash'                         => ['bad-name'],
            'trailing newline'             => ["Post\n"],
            'empty'                        => [''],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badNames')]
    public function testMakeMcpRejectsUnsafeNamesBeforeWriting(string $name): void
    {
        $dir = $this->root . '/bad/Controllers';
        $this->assertNull((new MakeMcpCommand())->generate($name, null, $dir));
        $this->assertDirectoryDoesNotExist($dir, 'nothing may be written for an invalid name');
    }

    public function testMakeMcpRejectsUnsafeDataStoreClass(): void
    {
        $dir = $this->root . '/badds/Controllers';
        foreach (["Post'DataStore", '../DataStores/X', 'app\\x', "PostDataStore\n"] as $ds) {
            $this->assertNull((new MakeMcpCommand())->generate('Post', $ds, $dir), $ds);
        }
        $this->assertDirectoryDoesNotExist($dir);
    }

    // ── templates/mcp-server ──────────────────────────────────────────────────

    /** Resolve a path with the framework Router fed from a routes.yml file. */
    private function resolveWithRoutesFile(string $routesFile, string $method, string $path): string
    {
        $raw    = \Symfony\Component\Yaml\Yaml::parseFile($routesFile) ?? [];
        $ref    = new \ReflectionClass(\Taphra\Router::class);
        $router = $ref->newInstanceWithoutConstructor();

        $sanitize = $ref->getMethod('sanitizeMap');
        $compile  = $ref->getMethod('compileMap');
        $methods  = [];
        $all      = [];
        foreach ($raw as $section => $entries) {
            if (!is_array($entries)) {
                continue;
            }
            $upper = strtoupper((string) $section);
            if (in_array($upper, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                $methods[$upper] = $compile->invoke($router, $sanitize->invoke($router, $entries));
            } elseif ($upper === 'ALL') {
                $all = $sanitize->invoke($router, $entries);
            }
        }
        foreach (['compiledMethod' => $methods, 'compiledAll' => $compile->invoke($router, $all), 'actionPrefix' => ''] as $prop => $value) {
            $p = $ref->getProperty($prop);
            $p->setValue($router, $value);
        }

        $get = [];
        $router->resolveRoute($path, $get, $controller, $action, $args, $method);
        return $controller . '/' . $action;
    }

    public function testMcpServerTemplateRoutesUseTheRouterFormat(): void
    {
        $file = dirname(__DIR__, 2) . '/templates/mcp-server/app/Config/routes.yml';
        $this->assertSame('mcp/handle', $this->resolveWithRoutesFile($file, 'POST', '/mcp'));
        $this->assertSame('mcp/handle', $this->resolveWithRoutesFile($file, 'DELETE', '/mcp'));
        $this->assertSame('mcp/handle', $this->resolveWithRoutesFile($file, 'GET', '/mcp'));
        $this->assertSame('mcp/health', $this->resolveWithRoutesFile($file, 'GET', '/health'));
    }

    public function testMcpServerTemplateControllersLoadAndKeepTheirActionsRoutable(): void
    {
        // Separate process: the template's classes are loaded for real.
        $root   = dirname(__DIR__, 2);
        $script = 'require ' . var_export($root . '/vendor/autoload.php', true) . ';'
                . '$dir = ' . var_export($root . '/templates/mcp-server/app/Controllers', true) . ';'
                . '$f = new Taphra\Ai\Mcp\McpClassFinder(); $classes = $f->find($dir, [Taphra\Ai\Mcp\McpController::class]);'
                . '$d = new Taphra\Ai\Mcp\McpDiscovery();'
                . 'foreach ($f->instantiate($classes) as $o) { $o instanceof Taphra\Ai\Mcp\McpController ? $d->merge(Taphra\Ai\Mcp\McpController::discoveryOf($o)) : $d->discover($o); }'
                . '$m = new App\\Controllers\\McpController();'
                . 'echo json_encode(["tools" => array_column($d->getTools(), "name"), "problems" => $f->problems(),'
                . ' "handle" => Taphra\FrontController::isDispatchableAction($m, "handle"),'
                . ' "health" => Taphra\FrontController::isDispatchableAction($m, "health"),'
                . ' "tool" => Taphra\FrontController::isDispatchableAction(new App\\Controllers\\PostsMcpController(), "createPost"),'
                . ' "postsHandle" => Taphra\FrontController::isDispatchableAction(new App\\Controllers\\PostsMcpController(), "handle"),'
                . ' "endpoints" => array_values(array_filter($classes, fn($c) => (new ReflectionClass($c))->isSubclassOf(Taphra\Ai\Mcp\McpController::class) && !(new ReflectionClass($c))->isAbstract())),'
                . ' "skipped" => $d->skipped()]);';

        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $result = json_decode(implode("\n", $out), true);
        $this->assertSame(['list_posts', 'get_post', 'create_post'], $result['tools']);
        $this->assertSame([], $result['problems']);
        $this->assertTrue($result['handle']);
        $this->assertTrue($result['health']);
        $this->assertFalse($result['tool']);
        $this->assertSame([], $result['skipped'], 'a controller registered by McpController and found on its own is no duplicate');
        // Final review: /postsMcp/handle was a second MCP endpoint.
        $this->assertFalse($result['postsHandle'], 'PostsMcpController is no endpoint');
        $this->assertSame(['App\\Controllers\\McpController'], $result['endpoints'], 'exactly one MCP endpoint');
    }

    /** Final review: the template accepted any token and wrote none at create-project. */
    public function testMcpServerTemplateWritesAToken(): void
    {
        $root = dirname(__DIR__, 2) . '/templates/mcp-server';
        $json = json_decode((string) file_get_contents($root . '/composer.json'), true);
        $this->assertContains('App\\Lib\\McpToken::writeToEnv', (array) $json['scripts']['post-create-project-cmd']);

        $dir = sys_get_temp_dir() . '/tphr-mcp-token-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $cwd = (string) getcwd();
        try {
            require_once $root . '/app/Lib/McpToken.class.php';
            chdir($dir);
            file_put_contents('.env', "APP_SECRET_KEY=abc\nTAPHRA_MCP_TOKEN=\n");
            \App\Lib\McpToken::writeToEnv();
            $this->assertMatchesRegularExpression('~\AAPP_SECRET_KEY=abc\nTAPHRA_MCP_TOKEN=[0-9a-f]{64}\n\z~', (string) file_get_contents('.env'));
            $first = (string) file_get_contents('.env');
            \App\Lib\McpToken::writeToEnv();
            $this->assertSame($first, (string) file_get_contents('.env'), 'a token is kept');
        } finally {
            chdir($cwd);
            @unlink($dir . '/.env');
            rmdir($dir);
        }
    }

    /** The starters use strict routing, like the skeleton. */
    public function testTheStartersUseStrictRouting(): void
    {
        foreach (['skeleton', 'api-starter', 'ai-chat', 'mcp-server'] as $template) {
            $app = \Symfony\Component\Yaml\Yaml::parseFile(dirname(__DIR__, 2) . "/templates/$template/app/Config/app.yml");
            $this->assertTrue($app['all']['routing']['strict'] ?? null, $template);
        }
    }

    public function testMcpServerTemplateDockerPublishesOnLoopbackOnly(): void
    {
        $compose = \Symfony\Component\Yaml\Yaml::parseFile(dirname(__DIR__, 2) . '/templates/mcp-server/docker-compose.yml');
        foreach ($compose['services'] as $name => $service) {
            foreach ($service['ports'] ?? [] as $mapping) {
                $this->assertStringStartsWith('127.0.0.1:', (string) $mapping, "service $name");
            }
        }
        $this->assertNotEmpty($compose['services']['app']['ports']);
    }

    // ── Attribute class copies in taphra/src/Ai/Mcp ───────────────────────────

    public function testFrameworkAttributeFilesDoNotRedeclareThePackageClasses(): void
    {
        $root   = dirname(__DIR__, 2);
        $script = 'require ' . var_export($root . '/vendor/autoload.php', true) . ';'
                . 'class_exists(\\Taphra\\Ai\\Mcp\\McpTool::class);'
                . 'foreach (["McpTool","McpResource","McpPrompt","McpAttributes"] as $f) { require ' . var_export($root . '/taphra/src/Ai/Mcp/', true) . ' . $f . ".php"; }'
                . 'echo (new ReflectionClass(\\Taphra\\Ai\\Mcp\\McpTool::class))->getFileName();';

        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $file = str_replace('\\', '/', implode("\n", $out));
        $this->assertStringEndsWith('/src/Mcp/McpTool.php', $file);
        $this->assertStringNotContainsString('taphra/src/Ai/Mcp/', $file, 'the package class must be the one loaded');
    }
}
