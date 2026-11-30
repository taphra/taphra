<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Taphra\Console\Commands\ServeCommand;

/**
 * A copy of templates/skeleton boots on its own, with no Redis, no database
 * server and no setup step. It is served by PHP's built-in web server with the
 * router script `php taphra serve` uses, so the home page and the JSON route
 * are real HTTP requests; the CLI runs, and app/Config/ai.yml is read.
 *
 * The copy uses a custom Composer "vendor-dir" (lib/), so the boot path must
 * not assume vendor/. Its lib/autoload.php stands in for `composer install`:
 * it loads this repository's autoloader and maps the app's own classes.
 */
#[Group('integration')]
class FreshAppBootTest extends TestCase
{
    private static string $root = '';

    /** @var array{0: resource, 1: int}|null running dev server and its port */
    private static ?array $server = null;

    public static function setUpBeforeClass(): void
    {
        $repo = dirname(__DIR__, 2);
        self::$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'taphra-fresh-app-' . bin2hex(random_bytes(4));
        self::makeDir(self::$root);
        self::copyTree($repo . '/templates/skeleton', self::$root);

        $json = json_decode((string) file_get_contents(self::$root . '/composer.json'), true);
        $json['config']['vendor-dir'] = 'lib';
        file_put_contents(self::$root . '/composer.json', json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        self::makeDir(self::$root . '/lib');
        file_put_contents(self::$root . '/lib/autoload.php', '<?php
define("FRESH_APP_AUTOLOADER", __FILE__);
$loader = require ' . var_export($repo . '/vendor/autoload.php', true) . ';
$map = [];
foreach (["Controllers", "DataStores", "Models"] as $dir) {
    foreach (glob(dirname(__DIR__) . "/app/$dir/*.class.php") ?: [] as $file) {
        $map["App\\\\$dir\\\\" . basename($file, ".class.php")] = $file;
    }
}
$loader->addClassMap($map);
return $loader;
');

        file_put_contents(self::$root . '/app/Config/ai.yml', "default_provider: openai\nproviders:\n  openai:\n    model: gpt-4o\n");
        file_put_contents(self::$root . '/app/Static/hello.txt', 'a static file');

        // A form page as an app would write it: the skeleton's AppController
        // checks the CSRF token on POST; validate() redirects back on failure.
        file_put_contents(self::$root . '/app/Controllers/PetitionController.class.php', '<?php
namespace App\\Controllers;

class PetitionController extends AppController
{
    public function form(): void
    {
        $this->autoRender = true;
    }

    public function sign(): void
    {
        $this->validate($_POST, ["name" => "required|min:2", "email" => "required|email", "password" => "required|min:8"]);
        $this->redirect("/petition/thanks");
    }

    public function thanks(): void
    {
        echo "signed";
    }
}
');
        // Strict routing (on in the skeleton): the form posts to a POST route.
        // A route group whose middleware adds response headers.
        file_put_contents(self::$root . '/app/Config/routes.yml', "POST:\n  /petition/sign: petition/sign\n"
            . "groups:\n  probe:\n    prefix: /probe-mw\n    middleware: [App\\Controllers\\ProbeHeaderMiddleware]\n"
            . "    routes:\n      GET /page: petition/thanks\n", FILE_APPEND);
        file_put_contents(self::$root . '/app/Controllers/ProbeHeaderMiddleware.class.php', '<?php
namespace App\\Controllers;

class ProbeHeaderMiddleware implements \\Psr\\Http\\Server\\MiddlewareInterface
{
    public function process(\\Psr\\Http\\Message\\ServerRequestInterface $request, \\Psr\\Http\\Server\\RequestHandlerInterface $handler): \\Psr\\Http\\Message\\ResponseInterface
    {
        return $handler->handle($request)->withHeader("X-Probe", "yes")->withAddedHeader("Set-Cookie", "probe=1; Path=/");
    }
}
');
        self::makeDir(self::$root . '/app/Views/petition');
        file_put_contents(self::$root . '/app/Views/petition/form.tpl.php', '<form method="post" action="/petition/sign">
<?= $this->csrf() ?>
<input name="name" value="<?= old("name") ?>"><?= error("name", "<p class=\\"err\\">%s</p>") ?>
<input name="email" value="<?= old("email") ?>"><?= error("email", "<p class=\\"err\\">%s</p>") ?>
<input name="password" type="password" value="<?= old("password") ?>">
</form>
');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            self::stopServer(self::$server);
            self::$server = null;
        }
        // Remove the copy this test made (and what the app wrote into it),
        // deepest first, and only inside the temp folder.
        if (self::$root === '' || !str_starts_with(self::$root, sys_get_temp_dir())) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(self::$root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir(self::$root);
    }

    public function testHomePageRendersThroughTheServeRouter(): void
    {
        [$status, $headers, $body] = $this->get('/');

        $this->assertSame(200, $status, $body);
        $this->assertStringContainsString('Welcome to skeleton', $body);
        $this->assertStringContainsString('<!DOCTYPE html>', $body);
    }

    public function testDefaultEntrySendsSecurityHeaders(): void
    {
        [, $headers] = $this->get('/');
        $all = implode("\n", $headers);

        $this->assertMatchesRegularExpression('~^X-Content-Type-Options: nosniff~mi', $all);
        $this->assertMatchesRegularExpression('~^X-Frame-Options: SAMEORIGIN~mi', $all);
        $this->assertMatchesRegularExpression('~^X-XSS-Protection: 0~mi', $all);
    }

    public function testWithoutAppEnvTheAppRunsInProduction(): void
    {
        // A server that forgot APP_ENV must not show the debug page.
        $server = self::startServer();
        try {
            [$status, , $body] = $this->get('/no-such-page', $server[1]);
        } finally {
            self::stopServer($server);
        }

        $this->assertSame(404, $status, $body);
        $this->assertStringContainsString('Page Not Found', $body);
        $this->assertStringNotContainsString('Whoops', $body);
        $this->assertStringNotContainsString('Stack trace', $body);
    }

    public function testDevelopmentDebugPageKeepsTheErrorStatus(): void
    {
        // The debug page used to answer 500 for every error, a 404 included.
        [$status, , $body] = $this->get('/no-such-page');

        $this->assertSame(404, $status, $body);
    }

    public function testCleanUrlReachesTheJsonController(): void
    {
        [$status, $headers, $body] = $this->get('/health');

        $this->assertSame(200, $status, $body);
        $this->assertMatchesRegularExpression('~^Content-Type: application/json~mi', implode("\n", $headers));
        $this->assertSame('ok', json_decode($body, true)['status'] ?? null, $body);
    }

    public function testExistingFilesAreServedAsTheyAre(): void
    {
        [$status, $headers, $body] = $this->get('/hello.txt');

        $this->assertSame(200, $status);
        $this->assertSame('a static file', $body);
    }

    public function testTheAppUsesItsOwnAutoloaderFromACustomVendorDir(): void
    {
        [$out, $code] = $this->php('require "app/Static/indexcommon.php"; echo defined("FRESH_APP_AUTOLOADER") ? "app autoloader" : "other autoloader";');

        $this->assertSame(0, $code, $out);
        $this->assertSame('app autoloader', $out);
    }

    public function testAiConfigIsReadFromAppConfigAiYml(): void
    {
        [$out, $code] = $this->php('require "app/Static/indexcommon.php"; echo \Taphra\Ai\AiConfig::defaultProvider(), " ", \Taphra\Ai\AiConfig::get("providers.openai.model");');

        $this->assertSame(0, $code, $out);
        $this->assertSame('openai gpt-4o', $out);
    }

    public function testFirstDataStoreUseWorksWithoutSettingsYml(): void
    {
        // The skeleton has no settings.yml, so the schema cache TTL is unset;
        // caching the first table definition used to throw a TypeError.
        $db = var_export(self::$root . '/app/tmp/first-use.sqlite', true);
        [$out, $code] = $this->php('
            require "app/Static/indexcommon.php";
            $db = ' . $db . ';
            (new PDO("sqlite:" . $db))->exec("CREATE TABLE IF NOT EXISTS notes (id INTEGER PRIMARY KEY, body TEXT)");
            foreach (["type" => "sqlite", "name" => $db, "host" => "", "port" => "", "user" => "", "password" => "", "persistent" => false, "extra" => []] as $k => $v) {
                \Taphra\Config::set("databases.app_master.$k", $v);
            }
            $notes = new class extends \App\DataStores\AppDataStore { public $objectName = "notes"; };
            $notes->insert(["body" => "first"]);
            echo count($notes->find([]));
        ');

        $this->assertSame(0, $code, $out);
        $this->assertSame('1', $out);
    }

    public function testMakeCrudWritesTheBaseControllerItExtends(): void
    {
        // The generated controller extends AppCrudController, which the
        // skeleton does not ship: make:crud creates it.
        [$out, $code] = $this->exec([PHP_BINARY, self::$root . '/taphra', 'make:crud', 'Note']);
        $this->assertSame(0, $code, $out);
        $this->assertFileExists(self::$root . '/app/Controllers/AppCrudController.php');

        [$out, $code] = $this->php('
            require "app/Static/indexcommon.php";
            require "app/Controllers/AppCrudController.php";
            require "app/Controllers/NoteCrudController.php";
            $ref = new ReflectionClass(\App\Controllers\NoteCrudController::class);
            echo $ref->getParentClass()->getName(), " ", $ref->getParentClass()->getParentClass()->getName();
        ');
        $this->assertSame(0, $code, $out);
        $this->assertSame('App\Controllers\AppCrudController Taphra\CrudController', $out);

        // A second resource reuses it.
        [$out] = $this->exec([PHP_BINARY, self::$root . '/taphra', 'make:crud', 'Tag']);
        $this->assertStringNotContainsString('AppCrudController:', $out);
    }

    public function testRouteOpenApiRunsInTheApp(): void
    {
        [$out, $code] = $this->exec([PHP_BINARY, self::$root . '/taphra', 'route:openapi', '--output=app/tmp/openapi.yaml', '--api-version=1.2.0']);
        $this->assertSame(0, $code, $out);
        $this->assertStringNotContainsString('already exists', $out);
    }

    public function testRouteMiddlewareHeadersReachTheResponseOnTheDefaultEntry(): void
    {
        // A middleware's Set-Cookie (LocaleMiddleware's locale cookie) used to
        // be dropped when the request went on to the action.
        [$status, $headers, $body] = $this->request('GET', '/probe-mw/page');

        $this->assertSame(200, $status, $body);
        $this->assertSame('signed', $body);
        $this->assertContains('X-Probe: yes', $headers);
        $this->assertContains('Set-Cookie: probe=1; Path=/', $headers);
    }

    public function testDotEnvIsReadAtBootAndGivesTheAppKey(): void
    {
        // composer create-project writes APP_SECRET_KEY to .env; nothing read it.
        $env = self::$root . '/.env';
        file_put_contents($env, "APP_SECRET_KEY=" . str_repeat('f', 64) . "\nAPP_ENV=dev\n");
        $code = 'require "app/Static/indexcommon.php"; echo config("app.key"), " ", getMode();';
        try {
            [$out, $exit] = $this->php($code);
            $this->assertSame(0, $exit, $out);
            $this->assertSame(str_repeat('f', 64) . ' dev', $out);

            // The real environment wins over .env.
            [$out] = $this->php($code, ['APP_SECRET_KEY' => 'from-the-server', 'APP_ENV' => 'prod']);
            $this->assertSame('from-the-server prod', $out);
        } finally {
            unlink($env);
        }
    }

    public function testCliRuns(): void
    {
        [$out, $code] = $this->exec([PHP_BINARY, self::$root . '/taphra', 'route:list']);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('health/index', $out);
        // This copy adds the petition form's POST route.
        $this->assertStringContainsString('/petition/sign', $out);
    }

    public function testFrameworkBootstrapFindsTheAppAutoloaderByItself(): void
    {
        // An entry script that loads no autoloader and leaves it to
        // taphra/bootstrap.php, which must find lib/autoload.php through
        // composer.json's vendor-dir.
        $tphr = var_export(dirname(__DIR__, 2) . '/taphra', true);
        [$out, $code] = $this->php('
            define("SEP", DIRECTORY_SEPARATOR);
            define("ROOT_PATH", getcwd());
            define("APP_PATH", ROOT_PATH . "/app");
            define("TPHR_PATH", ' . $tphr . ');
            require TPHR_PATH . "/bootstrap.php";
            echo defined("FRESH_APP_AUTOLOADER") ? "app autoloader" : "other autoloader";
        ');

        $this->assertSame(0, $code, $out);
        $this->assertSame('app autoloader', $out);
    }

    public function testProductionModeBootsWithoutTheTmpFolders(): void
    {
        // app/tmp is not committed. In production nothing creates it up front,
        // so the file cache and the logger must create their folders.
        foreach (['Filecache', 'Log'] as $dir) {
            $path = self::$root . '/app/tmp/' . $dir;
            if (is_dir($path)) {
                foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $file) {
                    unlink($path . '/' . $file);
                }
                rmdir($path);
            }
        }

        $server = self::startServer(['APP_ENV' => 'prod']);
        try {
            [$status, , $body] = $this->get('/health', $server[1]);
            // An unknown URL used to give an empty 200 page in production.
            [$missingStatus, , $missingBody] = $this->get('/no-such-page', $server[1]);
        } finally {
            self::stopServer($server);
        }

        $this->assertSame(200, $status, $body);
        $this->assertSame('ok', json_decode($body, true)['status'] ?? null, $body);
        // The unknown URL was logged (a warning), so the logger made its folder.
        $this->assertDirectoryExists(self::$root . '/app/tmp/Log');

        $this->assertSame(404, $missingStatus, $missingBody);
        $this->assertStringContainsString('Page Not Found', $missingBody);
        $this->assertStringNotContainsString('Missing controller', $missingBody, 'no details in production');
    }

    public function testFormRoundTripWithCsrfAndValidationErrors(): void
    {
        // 1. GET the form: it carries a token and starts the session.
        [$status, $headers, $body] = $this->request('GET', '/petition/form');
        $this->assertSame(200, $status, $body);
        $this->assertMatchesRegularExpression('~name="_csrf_token" value="([0-9a-f]{64})"~', $body);
        preg_match('~name="_csrf_token" value="([0-9a-f]{64})"~', $body, $m);
        $token  = $m[1];
        $cookie = self::sessionCookie($headers);
        $this->assertNotSame('', $cookie, 'the form page sets the session cookie');

        $valid = ['name' => 'Ada', 'email' => 'ada@example.com', 'password' => 'long enough'];

        // 2. POST with the token: accepted (redirect to the thanks page).
        [$status, $headers, $body] = $this->request('POST', '/petition/sign', $cookie, $valid + ['_csrf_token' => $token]);
        $this->assertSame(302, $status, $body);
        $this->assertContains('Location: /petition/thanks', $headers);

        // 3. POST without the token, or with a wrong one: 403.
        [$status] = $this->request('POST', '/petition/sign', $cookie, $valid);
        $this->assertSame(403, $status);
        [$status] = $this->request('POST', '/petition/sign', $cookie, $valid + ['_csrf_token' => str_repeat('0', 64)]);
        $this->assertSame(403, $status);
        // ...and a token without the session it belongs to.
        [$status] = $this->request('POST', '/petition/sign', '', $valid + ['_csrf_token' => $token]);
        $this->assertSame(403, $status);

        // 4. POST that fails validation: redirect back to the form.
        $bad = ['name' => 'A', 'email' => 'not-an-email', 'password' => 'hunter2', '_csrf_token' => $token];
        [$status, $headers] = $this->request('POST', '/petition/sign', $cookie, $bad, ['Referer: /petition/form']);
        $this->assertSame(302, $status);
        $this->assertContains('Location: /petition/form', $headers);

        // 5. The form again: errors and old input are shown, the password is not.
        [$status, , $body] = $this->request('GET', '/petition/form', $cookie);
        $this->assertSame(200, $status, $body);
        $this->assertStringContainsString('<p class="err">', $body);
        $this->assertStringContainsString('name="email" value="not-an-email"', $body);
        $this->assertStringContainsString('name="name" value="A"', $body);
        $this->assertStringContainsString('name="password" type="password" value=""', $body);
        $this->assertStringNotContainsString('hunter2', $body);

        // Strict routing: a link to the POST action does nothing.
        [$status] = $this->request('GET', '/petition/sign', $cookie);
        $this->assertSame(405, $status);

        // 6. Once only: the next visit starts clean.
        [, , $body] = $this->request('GET', '/petition/form', $cookie);
        $this->assertStringNotContainsString('<p class="err">', $body);
        $this->assertStringContainsString('name="email" value=""', $body);
    }

    // ── helpers ───────────────────────────────────────────────────────────────

    /**
     * One request to the dev server, without following redirects.
     *
     * @param  array<string, string> $form   urlencoded POST body
     * @param  list<string>          $extra  extra request headers
     * @return array{0: int, 1: list<string>, 2: string} status, headers, body
     */
    private function request(string $method, string $path, string $cookie = '', array $form = [], array $extra = []): array
    {
        self::$server ??= self::startServer(['APP_ENV' => 'dev']);
        $headers = $extra;
        if ($cookie !== '') {
            $headers[] = 'Cookie: ' . $cookie;
        }
        $http = ['method' => $method, 'ignore_errors' => true, 'timeout' => 20, 'follow_location' => 0];
        if ($method !== 'GET') {
            $headers[]       = 'Content-Type: application/x-www-form-urlencoded';
            $http['content'] = http_build_query($form);
        }
        $http['header'] = implode("\r\n", $headers);
        $body = file_get_contents('http://127.0.0.1:' . self::$server[1] . $path, false, stream_context_create(['http' => $http]));
        $responseHeaders = $http_response_header ?? [];
        preg_match('~^HTTP/\S+ (\d{3})~', $responseHeaders[0] ?? '', $m);
        return [(int) ($m[1] ?? 0), $responseHeaders, (string) $body];
    }

    /** "name=value" of the session cookie a response sets, or ''. */
    private static function sessionCookie(array $headers): string
    {
        foreach ($headers as $h) {
            if (preg_match('~^Set-Cookie: (PHPSESSID=[^;]+)~i', $h, $m)) {
                return $m[1];
            }
        }
        return '';
    }

    /**
     * GET $path from the dev server (started on first use) or from $port.
     *
     * @return array{0: int, 1: list<string>, 2: string} status, headers, body
     */
    private function get(string $path, ?int $port = null): array
    {
        if ($port === null) {
            // What `php taphra serve` does: APP_ENV=dev for its server.
            self::$server ??= self::startServer(['APP_ENV' => 'dev']);
            $port = self::$server[1];
        }
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 20]]);
        $body    = file_get_contents("http://127.0.0.1:$port$path", false, $context);
        $headers = $http_response_header ?? [];
        preg_match('~^HTTP/\S+ (\d{3})~', $headers[0] ?? '', $m);
        return [(int) ($m[1] ?? 0), $headers, (string) $body];
    }

    /**
     * php -S on a free port with the router script, the way `php taphra serve` runs it.
     *
     * @param  array<string, string> $env
     * @return array{0: resource, 1: int}
     */
    private static function startServer(array $env = []): array
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port  = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        $cmd = [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', self::$root . '/app/Static', ServeCommand::routerScript()];
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', self::$root . '/server.log', 'a'], 2 => ['file', self::$root . '/server.log', 'a']], $pipes, self::$root, self::env($env));

        for ($i = 0; $i < 100; $i++) {
            $sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($sock) {
                fclose($sock);
                return [$proc, $port];
            }
            usleep(50000);
        }
        self::stopServer([$proc, $port]);
        throw new RuntimeException('php -S did not start: ' . @file_get_contents(self::$root . '/server.log'));
    }

    /** @param array{0: resource, 1: int} $server */
    private static function stopServer(array $server): void
    {
        proc_terminate($server[0]);
        proc_close($server[0]);
    }

    /**
     * @param  array<string, string> $env
     * @return array{0: string, 1: int}
     */
    private function php(string $code, array $env = []): array
    {
        return $this->exec([PHP_BINARY, '-r', $code], $env);
    }

    /**
     * @param list<string>          $cmd
     * @param array<string, string> $env
     * @return array{0: string, 1: int} output (stdout then stderr) and exit code
     */
    private function exec(array $cmd, array $env = []): array
    {
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, self::$root, self::env($env));
        $this->assertIsResource($proc);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [trim((string) $out), proc_close($proc)];
    }

    /**
     * The environment for child processes: this one without a mode override.
     *
     * @param  array<string, string> $extra
     * @return array<string, string>
     */
    private static function env(array $extra = []): array
    {
        $env = getenv();
        unset($env['APP_ENV'], $env['IS_PRODUCTION']);
        return array_merge($env, $extra);
    }

    private static function makeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
    }

    private static function copyTree(string $from, string $to): void
    {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $item) {
            $target = $to . DIRECTORY_SEPARATOR . substr($item->getPathname(), strlen($from) + 1);
            $item->isDir() ? self::makeDir($target) : copy($item->getPathname(), $target);
        }
    }
}
