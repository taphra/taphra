<?php

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;
use Taphra\Ai\Builder\TaphraSkill;
use Taphra\Console\Commands\AiBuildCommand;
use Taphra\Router;

require_once __DIR__ . '/BuilderTestSupport.php';

/**
 * The builder's system prompt must teach a routes.yml format the router
 * really matches.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('ai-builder')]
class AiBuilderSkillTest extends TestCase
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

    public function testRoutesExampleInThePromptResolvesWithTheRouter(): void
    {
        $prompt = TaphraSkill::prompt($this->fx->root);

        $this->assertMatchesRegularExpression('/## Routes.*?```yaml\n(.*?)```/s', $prompt);
        preg_match('/## Routes.*?```yaml\n(.*?)```/s', $prompt, $m);
        $routes = Yaml::parse($m[1]);

        $this->assertArrayHasKey('GET', $routes, 'routes are grouped by HTTP method');
        foreach ((array) ($routes['all'] ?? []) as $pattern => $target) {
            $this->assertDoesNotMatchRegularExpression('/^(GET|POST|PUT|PATCH|DELETE)\s/i', (string) $pattern,
                'a method name inside an all: key never matches');
        }

        // A fresh router, so the shared instance other tests use is left alone.
        $router = (new \ReflectionClass(Router::class))->newInstanceWithoutConstructor();
        foreach ($routes as $method => $entries) {
            foreach ((array) $entries as $pattern => $target) {
                $router->addRoute(strtoupper((string) $method), (string) $pattern, (string) $target);
            }
        }

        $get = [];
        $router->resolveRoute('/api/posts/7', $get, $controller, $action, $args, 'GET');
        $this->assertSame(['ApiPosts', 'show', ['7']], [$controller, $action, $args]);

        $router->resolveRoute('/api/posts', $get, $controller, $action, $args, 'POST');
        $this->assertSame(['ApiPosts', 'create'], [$controller, $action]);

        // FrontController looks for ucfirst(<target>) . 'Controller': the classes the prompt shows.
        foreach (['ApiPosts' => 'ApiPostsController', 'Post' => 'PostController'] as $target => $class) {
            $this->assertSame($class, ucfirst($target) . 'Controller');
            $this->assertStringContainsString("class {$class} extends", $prompt);
        }
    }

    // ── Namespaces and base classes follow the project ────────────────────────

    /** Fixture app whose controllers live in $ns (or the global namespace for null). */
    private function app(?string $ns): void
    {
        $nsLine = fn(string $folder) => $ns ? "namespace {$ns}\\{$folder};\n\n" : '';
        @mkdir($this->fx->root . '/app/DataStores', 0777, true);
        $ext = $ns ? '.php' : '.class.php';
        file_put_contents($this->fx->root . "/app/Controllers/AppController{$ext}",
            "<?php\n" . $nsLine('Controllers') . "class AppController extends \\Taphra\\Controller\n{\n    protected \$autoVerifyCsrf = true;\n}\n");
        file_put_contents($this->fx->root . "/app/DataStores/AppDataStore{$ext}",
            "<?php\n" . $nsLine('DataStores') . "class AppDataStore extends \\Taphra\\DataStore\n{\n    public \$connection = 'app_master';\n}\n");
    }

    /** @return string[] PHP code blocks of the prompt, in order */
    private static function phpBlocks(string $prompt): array
    {
        preg_match_all('/```php\n(.*?)```/s', $prompt, $m);
        return $m[1];
    }

    public function testNamespacedAppGetsNamespacedClassesThatLoad(): void
    {
        $this->app('BuilderDemo');
        $prompt = TaphraSkill::prompt($this->fx->root);

        $this->assertStringContainsString('App namespace: **BuilderDemo**', $prompt);
        $this->assertStringContainsString('AppController (app/Controllers/AppController.php)', $prompt);
        $this->assertStringContainsString('<?= $this->csrf() ?>', $prompt);
        $this->assertStringNotContainsString('never add namespace', strtolower($prompt));

        // Write the example classes where the prompt says they go and load them.
        $blocks = self::phpBlocks($prompt);
        $files  = [
            'app/DataStores/PostDataStore.php'      => preg_replace('#\n// Usage:.*#s', "\n", self::blockWith($blocks, 'class PostDataStore')),
            'app/Controllers/PostController.php'    => self::blockWith($blocks, 'class PostController'),
            'app/Controllers/ApiPostsController.php' => self::blockWith($blocks, 'class ApiPostsController'),
        ];
        foreach ($files as $rel => $code) {
            $this->assertStringContainsString('namespace BuilderDemo\\', $code);
            file_put_contents($this->fx->root . '/' . $rel, $code);
            exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($this->fx->root . '/' . $rel) . ' 2>&1', $out, $code2);
            $this->assertSame(0, $code2, implode("\n", $out));
        }

        $root   = $this->fx->root;
        $loader = function (string $class) use ($root): void {
            if (str_starts_with($class, 'BuilderDemo\\')) {
                $file = $root . '/app/' . str_replace('\\', '/', substr($class, strlen('BuilderDemo\\'))) . '.php';
                if (is_file($file)) {
                    require $file;
                }
            }
        };
        spl_autoload_register($loader);
        try {
            $this->assertTrue(class_exists('BuilderDemo\\Controllers\\PostController'));
            $this->assertSame('BuilderDemo\\Controllers\\AppController', get_parent_class('BuilderDemo\\Controllers\\PostController'));
            $this->assertSame('Taphra\\RestController', get_parent_class('BuilderDemo\\Controllers\\ApiPostsController'));
            $this->assertSame('BuilderDemo\\DataStores\\AppDataStore', get_parent_class('BuilderDemo\\DataStores\\PostDataStore'));
        } finally {
            spl_autoload_unregister($loader);
        }
    }

    public function testGlobalNamespaceAppKeepsClassmapConventions(): void
    {
        $this->app(null);
        $prompt = TaphraSkill::prompt($this->fx->root);

        $this->assertStringContainsString('App namespace: none', $prompt);
        $this->assertStringContainsString('Never add `namespace` declarations', $prompt);
        foreach (self::phpBlocks($prompt) as $block) {
            $this->assertStringNotContainsString("\nnamespace ", $block);
        }
    }

    public function testAppWithoutBaseClassesIsToldToExtendFrameworkClasses(): void
    {
        $prompt = TaphraSkill::prompt($this->fx->root);
        $this->assertStringContainsString('extend Taphra\\Controller, Taphra\\RestController and Taphra\\DataStore directly', $prompt);
    }

    private static function blockWith(array $blocks, string $needle): string
    {
        foreach ($blocks as $block) {
            if (str_contains($block, $needle)) {
                return $block;
            }
        }
        throw new \RuntimeException("no block with {$needle}");
    }

    public function testSummaryUrlComesFromTheGetSection(): void
    {
        $file = $this->fx->root . '/app/Config/routes.yml';

        file_put_contents($file, "GET:\n  /api/posts/([0-9]+): api_posts/show/%1\n  /api/posts: api_posts/index\nall:\n  /about: pages/about\n");
        $this->assertSame('/api/posts', AiBuildCommand::firstStaticGetRoute($file));

        file_put_contents($file, "all:\n  GET broken: x/y\n  /about: pages/about\n");
        $this->assertSame('/about', AiBuildCommand::firstStaticGetRoute($file));

        $this->assertNull(AiBuildCommand::firstStaticGetRoute($this->fx->root . '/missing.yml'));
    }
}
