<?php

require_once __DIR__ . '/ScratchApp.php';

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Every make:* generator (make:crud aside) run once in a fresh copy of the
 * skeleton: each file it writes lints and its class loads through the app's
 * autoloader, and the generated code works when the app runs it (over HTTP
 * through `php taphra serve`'s router, or in the booted app).
 */
#[Group('integration')]
class GeneratedCodeTest extends TestCase
{
    private static ?ScratchApp $app = null;

    /** @var array<string, array{0: string, 1: int}> output and exit code of each generator run */
    private static array $runs = [];

    public static function setUpBeforeClass(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            return;
        }
        $app = self::$app = new ScratchApp('generated');
        $app->write('app/Config/databases.yml', "dev:\n  app_master:\n    type: sqlite\n    host: \"\"\n    port: \"\"\n    name: \"tmp/app.sqlite\"\n    user: \"\"\n    password: \"\"\n");
        // make:dockerfile writes these; the skeleton already ships them.
        foreach (['Dockerfile', 'docker-compose.yml', '.dockerignore'] as $file) {
            @unlink($app->root . '/' . $file);
        }

        foreach ([
            'controller-rest'   => ['make:controller', 'Thing', '--rest'],
            'controller-before' => ['make:controller', 'Form', '--before-action'],
            'controller-group'  => ['make:controller', 'Audited', '--rest'],
            'controller'        => ['make:controller', 'Page'],
            'api-resource'      => ['make:api-resource', 'Widget'],
            'auth'              => ['make:auth'],
            'helper'            => ['make:helper', 'Ui'],
            'policy'            => ['make:policy', 'Post'],
            'policy-plain'      => ['make:policy', 'Note', '--plain'],
            'middleware'        => ['make:middleware', 'Audit'],
            'command'           => ['make:command', 'DoThing'],
            'handler'           => ['make:handler', 'DoThing'],
            'handler-query'     => ['make:handler', 'FindThing', '--query'],
            'console'           => ['make:console', 'Hello'],
            'datastore'         => ['make:datastore', 'Gadget'],
            'factory'           => ['make:factory', 'Gadget'],
            'seeder'            => ['make:seeder', 'Gadget'],
            'model'             => ['make:model', 'Gizmo'],
            'provider'          => ['make:provider', 'Billing'],
            'prompt'            => ['make:prompt', 'summarise-article'],
            'tool'              => ['make:tool', 'WebSearch'],
            'mcp'               => ['make:mcp', 'Notes'],
            'migration'         => ['make:migration', 'create_widgets_table'],
            'test'              => ['make:test', 'Gadget'],
            'dockerfile'        => ['make:dockerfile'],
        ] as $key => $args) {
            self::$runs[$key] = $app->taphra($args);
        }

        // The migration creates the table the API resource reads.
        foreach (glob($app->root . '/app/Migrations/*.php') ?: [] as $migration) {
            $src = (string) file_get_contents($migration);
            $src = preg_replace("~public \\\$up = '';~", 'public $up = "CREATE TABLE widgets (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT)";', $src, 1);
            $src = preg_replace("~public \\\$connection = '';~", "public \$connection = 'app_master';", $src, 1);
            file_put_contents($migration, $src);
        }
        self::$runs['migrate'] = $app->taphra(['migrate'], ['APP_ENV' => 'dev']);

        // The routes the generators printed, pasted into routes.yml as is.
        $routes = self::printedRoutes(self::$runs['api-resource'][0]) . self::printedRoutes(self::$runs['auth'][0]);
        // The form page answers GET and POST (strict routing keeps a convention URL to GET).
        $routes .= "GET:\n  /form: form/index\nPOST:\n  /form: form/index\n";
        $app->write('app/Config/routes.yml', self::mergeMethodSections($routes) . "groups:\n  audited:\n    prefix: /audited\n    middleware: [App\\Middleware\\Audit]\n    routes:\n      GET /thing: audited/index\n");

        // A page that lists the generated helper.
        $app->write('app/Controllers/HelperDemoController.php', "<?php\nnamespace App\\Controllers;\n\nclass HelperDemoController extends AppController {\n  public \$helpers = ['UiHelper'];\n  public function index() { \$this->autoRender = true; }\n}\n");
        $app->write('app/Views/helperdemo/index.tpl.php', "<p>helper: <?= get_class(\$ui) ?></p>\n");
    }

    public static function tearDownAfterClass(): void
    {
        self::$app?->remove();
        self::$app = null;
    }

    protected function setUp(): void
    {
        if (self::$app === null) {
            $this->markTestSkipped('pdo_sqlite is not available');
        }
    }

    public function testEveryGeneratorSucceeds(): void
    {
        foreach (self::$runs as $key => [$out, $code]) {
            $this->assertSame(0, $code, "$key failed:\n$out");
        }
    }

    public function testEveryGeneratedClassLintsAndLoads(): void
    {
        $code = <<<'PHP'
$files = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APP_PATH, FilesystemIterator::SKIP_DOTS)) as $f) {
    $rel = substr($f->getPathname(), strlen(APP_PATH) + 1);
    if (str_ends_with($rel, '.php') && $rel !== 'bootstrap.php'
        && !preg_match('~^(Static|Views|Layouts|Elements|Config|tmp|Migrations|Prompts)/~', $rel)) {
        $files[] = $f->getPathname();
    }
}
sort($files);
foreach ($files as $file) {
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1', $lint, $rc);
    $src = (string) file_get_contents($file);
    $ns  = preg_match('/^namespace\s+([^;]+);/m', $src, $m) ? $m[1] . '\\' : '';
    preg_match('/^\s*(?:abstract\s+|final\s+)?class\s+(\w+)/m', $src, $c);
    $class = $ns . ($c[1] ?? '?');
    try {
        $loaded = class_exists($class) ? 'loads' : 'NOT FOUND';
    } catch (\Throwable $e) {
        $loaded = get_class($e) . ': ' . $e->getMessage();
    }
    echo substr($file, strlen(APP_PATH) + 1), ' ', $rc === 0 ? 'lints' : 'LINT ERROR', ' ', $loaded, ' ', $class, "\n";
}
PHP;
        [$out, $exit] = self::$app->php($code);

        $this->assertSame(0, $exit, $out);
        $lines = array_filter(explode("\n", $out));
        $this->assertGreaterThan(25, count($lines), $out);
        foreach ($lines as $line) {
            $this->assertMatchesRegularExpression('~^\S+ lints loads App\\\\~', $line, $out);
        }
        // Classes PSR-4 loads without composer dump-autoload.
        foreach (['Controllers/AppRestController.php', 'Helpers/AppHelper.php', 'Middleware/Audit.php',
                  'Controllers/NotesMcpController.php', 'Controllers/AppMcpController.php', 'DataStores/WidgetDataStore.php',
                  'Controllers/AuthController.php'] as $file) {
            $this->assertStringContainsString("$file lints loads", $out);
        }
    }

    public function testMissingBaseClassesAreWrittenOnceInTheAppNamespace(): void
    {
        $rest = self::$app->read('app/Controllers/AppRestController.php');
        $this->assertStringContainsString("namespace App\\Controllers;", $rest);
        $this->assertStringContainsString('class AppRestController extends RestController', $rest);
        $this->assertStringContainsString('Created the base class', self::$runs['controller-rest'][0]);
        $this->assertStringNotContainsString('Created the base class', self::$runs['api-resource'][0], 'written once');
        $this->assertStringNotContainsString('Created the base class', self::$runs['auth'][0], 'written once');

        $this->assertStringContainsString("namespace App\\Helpers;", self::$app->read('app/Helpers/AppHelper.php'));
        $this->assertStringContainsString("namespace App\\Middleware;", self::$app->read('app/Middleware/Audit.php'));
        $this->assertStringContainsString("namespace App\\Controllers;", self::$app->read('app/Controllers/AuthController.php'));
    }

    public function testRestControllerAnswersJson(): void
    {
        [$status, $headers, $body] = self::$app->request('GET', '/thing');

        $this->assertSame(200, $status, $body);
        $this->assertMatchesRegularExpression('~^Content-Type: application/json~mi', implode("\n", $headers));
        $this->assertSame(['data' => []], json_decode($body, true));
    }

    /**
     * Final review: the generated jwtPayload() read $_REQUEST['_jwt'], so
     * ?_jwt[sub]=1 made jwtUserId() return 1 behind an entry that does not
     * run JwtMiddleware (a custom pipeline such as api-starter's). It is the
     * payload of a verified token or null.
     */
    public function testJwtUserIdIsOnlyEverAVerifiedTokenSubject(): void
    {
        $secret = ScratchApp::jwtSecret();
        $code   = '$c = new class extends \App\Controllers\AppRestController { public function id() { return $this->jwtUserId(); } };'
            . ' $_GET["_jwt"] = $_REQUEST["_jwt"] = ["sub" => 1];'
            . ' echo "client: ", var_export($c->id(), true), "\n";'
            . ' $token = \Taphra\Auth\Jwt::encode(["sub" => 7, "token_use" => "access"], ' . var_export($secret, true) . ', 60);'
            . ' $request = (new \Nyholm\Psr7\ServerRequest("GET", "/api/me"))->withHeader("Authorization", "Bearer $token");'
            . ' (new \Taphra\Auth\JwtMiddleware(' . var_export($secret, true) . '))->process($request, new class($c) implements \Psr\Http\Server\RequestHandlerInterface {'
            . '   public function __construct(private $c) {}'
            . '   public function handle(\Psr\Http\Message\ServerRequestInterface $r): \Psr\Http\Message\ResponseInterface { echo "verified: ", var_export($this->c->id(), true), "\n"; return new \Nyholm\Psr7\Response(); }'
            . ' });';

        [$out, $exit] = self::$app->php($code);
        $this->assertSame(0, $exit, $out);
        $this->assertSame("client: NULL\nverified: 7", $out);
    }

    public function testHtmlControllerRendersItsView(): void
    {
        [$status, , $body] = self::$app->request('GET', '/page');

        $this->assertSame(200, $status, $body);
        $this->assertStringContainsString('<h1>Page</h1>', $body);
    }

    public function testBeforeActionKeepsTheCsrfCheck(): void
    {
        $this->assertStringContainsString('parent::beforeAction();', self::$app->read('app/Controllers/FormController.php'));

        [$getStatus, , $getBody] = self::$app->request('GET', '/form');
        [$postStatus, , $postBody] = self::$app->request('POST', '/form', 'x=1', ['Content-Type' => 'application/x-www-form-urlencoded']);

        $this->assertSame(200, $getStatus, $getBody);
        $this->assertSame(403, $postStatus, 'a POST without the CSRF token must be refused');
        $this->assertStringContainsString('Invalid or missing CSRF token', $postBody);
        $this->assertStringNotContainsString('<h1>Form</h1>', $postBody);
    }

    public function testApiResourceRoutesAndCrud(): void
    {
        $printed = self::$runs['api-resource'][0];
        $this->assertStringContainsString('/api/v1/widgets/{id:\d+}: apiWidget/show', $printed);
        $this->assertStringNotContainsString('{{', $printed);
        $this->assertStringNotContainsString('all:', $printed);
        foreach (['GET:', 'POST:', 'PUT:', 'DELETE:'] as $section) {
            $this->assertStringContainsString("  $section", $printed);
        }

        $json = ['Content-Type' => 'application/json'];
        [$status, $headers, $body] = self::$app->request('POST', '/api/v1/widgets', '{"title":"first","id":99}', $json);
        $this->assertSame(201, $status, $body);
        $created = json_decode($body, true);
        $this->assertSame('first', $created['title'] ?? null, $body);
        $this->assertNotEquals(99, $created['id'], 'the id is guarded');
        $id = $created['id'];
        $this->assertMatchesRegularExpression("~^Location: /api/v1/widgets/$id\$~mi", implode("\n", $headers));

        [$status, , $body] = self::$app->request('GET', '/api/v1/widgets');
        $this->assertSame(200, $status, $body);
        $list = json_decode($body, true);
        $this->assertSame(1, $list['total'], $body);
        $this->assertSame('first', $list['data'][0]['title']);

        [$status, , $body] = self::$app->request('PUT', "/api/v1/widgets/$id", '{"title":"renamed"}', $json);
        $this->assertSame(200, $status, $body);
        $this->assertSame('renamed', json_decode($body, true)['title'] ?? null, $body);

        [$status, , $body] = self::$app->request('GET', "/api/v1/widgets/$id");
        $this->assertSame('renamed', json_decode($body, true)['title'] ?? null, $body);

        [$status, , $body] = self::$app->request('DELETE', "/api/v1/widgets/$id");
        $this->assertSame(204, $status, $body);

        [$status, , $body] = self::$app->request('GET', "/api/v1/widgets/$id");
        $this->assertSame(404, $status, $body);
    }

    public function testJwtAuthControllerAnswers(): void
    {
        $json = ['Content-Type' => 'application/json'];

        [$status, , $body] = self::$app->request('POST', '/api/auth/login', '{}', $json);
        $this->assertSame(400, $status, $body);

        [$status, , $body] = self::$app->request('POST', '/api/auth/login', '{"email":"a@example.com","password":"x"}', $json);
        $this->assertSame(401, $status, $body);
        $this->assertStringContainsString('Invalid credentials', $body);

        $refresh = \Taphra\Auth\Jwt::encode(['sub' => 7, 'token_use' => 'refresh'], ScratchApp::jwtSecret(), 60);
        [$status, , $body] = self::$app->request('POST', '/api/auth/refresh', '', ['Authorization' => "Bearer $refresh"]);
        $this->assertSame(200, $status, $body);
        $access = \Taphra\Auth\Jwt::decode(json_decode($body, true)['access_token'], ScratchApp::jwtSecret());
        $this->assertSame(7, $access['sub']);
        $this->assertSame('access', $access['token_use'] ?? null);
        $this->assertTrue(\Taphra\Auth\Jwt::isAccessToken($access));

        // A refresh token from a controller make:auth wrote before token_use.
        $older = \Taphra\Auth\Jwt::encode(['sub' => 7, '_type' => 'refresh'], ScratchApp::jwtSecret(), 60);
        [$status, , $body] = self::$app->request('POST', '/api/auth/refresh', '', ['Authorization' => "Bearer $older"]);
        $this->assertSame(200, $status, $body);

        foreach ([['token_use' => 'access'], ['_type' => 'access'], []] as $claims) {
            $notRefresh = \Taphra\Auth\Jwt::encode(['sub' => 7] + $claims, ScratchApp::jwtSecret(), 60);
            [$status] = self::$app->request('POST', '/api/auth/refresh', '', ['Authorization' => "Bearer $notRefresh"]);
            $this->assertSame(401, $status, json_encode($claims));
        }

        $this->assertStringContainsString('exclude /api/auth/login and /api/auth/refresh', self::$runs['auth'][0]);
    }

    public function testSessionAuthControllerShowsTheFormAndChecksCsrf(): void
    {
        $app = new ScratchApp('session-auth');
        try {
            [$out, $code] = $app->taphra(['make:auth', '--guard=session']);
            $this->assertSame(0, $code, $out);
            $this->assertStringContainsString("namespace App\\Controllers;", $app->read('app/Controllers/AuthController.php'));
            $this->assertFileDoesNotExist($app->root . '/app/Controllers/AppRestController.php', 'the session guard needs no REST base class');
            $app->write('app/Config/routes.yml', self::mergeMethodSections(self::printedRoutes($out)));

            [$status, , $form] = $app->request('GET', '/auth/login');
            $this->assertSame(200, $status, $form);
            $this->assertMatchesRegularExpression('~name="_csrf_token" value="([^"]+)"~', $form);
            preg_match('~name="_csrf_token" value="([^"]+)"~', $form, $m);

            $post = ['Content-Type' => 'application/x-www-form-urlencoded'];
            [$status, , $body] = $app->request('POST', '/auth/login', 'email=a%40example.com&password=x', $post);
            $this->assertSame(403, $status, 'no CSRF token');
            $this->assertStringContainsString('Invalid or missing CSRF token', $body);

            [$status, , $body] = $app->request('POST', '/auth/login', 'email=a%40example.com&password=x&_csrf_token=' . urlencode($m[1]), $post);
            $this->assertSame(200, $status, $body);
            $this->assertStringContainsString('Invalid credentials.', $body);
        } finally {
            $app->remove();
        }
    }

    public function testHelperIsAvailableInViews(): void
    {
        [$status, , $body] = self::$app->request('GET', '/helperDemo');

        $this->assertSame(200, $status, $body);
        $this->assertStringContainsString('helper: App\Helpers\UiHelper', $body);
    }

    public function testMiddlewareRunsInARouteGroup(): void
    {
        [$status, , $body] = self::$app->request('GET', '/audited/thing');

        $this->assertSame(200, $status, $body);
        $this->assertSame(['data' => []], json_decode($body, true));
    }

    public function testPolicyAuthorizesOwners(): void
    {
        [$out, $code] = self::$app->php('
            use Taphra\Auth\PolicyGate;
            $post = ["id" => 1, "user_id" => 5];
            echo json_encode([
                PolicyGate::check("view", "Post", $post, null),
                PolicyGate::check("update", "Post", $post, ["id" => "5"]),
                PolicyGate::check("update", "Post", $post, ["id" => 6]),
                PolicyGate::check("create", "Post", null, ["id" => 5]),
                PolicyGate::check("delete", "Note", $post, ["id" => 5]),
            ]);
        ');

        $this->assertSame(0, $code, $out);
        $this->assertSame('[true,true,false,true,false]', $out);
    }

    public function testHandlerPromptToolAndConsoleCommandRun(): void
    {
        [$out, $code] = self::$app->php('
            $bus = new \Taphra\Bus\CommandBus();
            $bus->setHandlerNamespace("App\\\\Handlers");
            var_export($bus->dispatch(new \App\Commands\DoThingCommand()));
            echo "\n", \Taphra\Ai\Prompt::load("summarise-article")->with(["topic" => "tides"])->render();
            $tool = new \App\AiTools\WebSearchTool();
            echo "\n", $tool->name(), " ", json_encode($tool->execute(["input" => "x"]));
        ');

        $this->assertSame(0, $code, $out);
        $this->assertSame("NULL\nWrite your user prompt here, for example: tell me about tides.\nweb_search {\"result\":\"Processed: x\"}", $out);

        [$out, $code] = self::$app->taphra(['app:hello']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Hello from HelloCommand!', $out);

        [$out, $code] = self::$app->taphra(['db:seed', '--class=GadgetSeeder']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('GadgetSeeder done.', $out);
    }

    /** Runs last: the same routes served from the frozen file `optimize` writes. */
    public function testRoutesStillResolveFromTheFrozenFile(): void
    {
        [$out, $code] = self::$app->taphra(['optimize'], ['APP_ENV' => 'dev']);
        $this->assertSame(0, $code, $out);
        try {
            [$out] = self::$app->php('echo defined("TPHR_OPTIMIZED") && !empty($GLOBALS["__tphr_frozen"]["compiled_routes"]) ? "frozen" : "not frozen";', ['APP_ENV' => 'dev']);
            $this->assertSame('frozen', $out);

            [$status, , $body] = self::$app->request('GET', '/api/v1/widgets');
            $this->assertSame(200, $status, $body);
            [$status, , $body] = self::$app->request('GET', '/audited/thing');
            $this->assertSame(200, $status, $body);
            [$status] = self::$app->request('GET', '/audited');
            $this->assertSame(404, $status, 'the convention URL cannot skip the group middleware');
        } finally {
            self::$app->taphra(['optimize:clear'], ['APP_ENV' => 'dev']);
        }
    }

    // ── helpers ───────────────────────────────────────────────────────────────

    /** The indented YAML a generator printed after its "Add ... routes.yml" line. */
    private static function printedRoutes(string $output): string
    {
        $lines = explode("\n", $output);
        $start = null;
        foreach ($lines as $i => $line) {
            if (str_contains($line, 'routes.yml')) {
                $start = $i + 1;
                break;
            }
        }
        $yaml = '';
        foreach (array_slice($lines, (int) $start) as $line) {
            if ($yaml !== '' && trim($line) === '') {
                break;
            }
            if (trim($line) !== '') {
                $yaml .= substr($line, 2) . "\n";
            }
        }
        return $yaml;
    }

    /** Two snippets that each start method sections, merged into one map (what a user does by hand). */
    private static function mergeMethodSections(string $yaml): string
    {
        $sections = [];
        $current  = null;
        foreach (explode("\n", $yaml) as $line) {
            if (preg_match('~^([A-Z]+):\s*$~', $line, $m)) {
                $current = $m[1];
            } elseif ($current !== null && trim($line) !== '') {
                $sections[$current][] = $line;
            }
        }
        $out = '';
        foreach ($sections as $method => $routes) {
            $out .= "$method:\n" . implode("\n", $routes) . "\n";
        }
        return $out;
    }
}
