<?php

require_once __DIR__ . '/ScratchApp.php';

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * A Composer package's routes in a real app (#18): the fixture package
 * acme/blog is installed in a copy of the skeleton and its service provider
 * is listed in app.providers. Its routes show in route:list and are served
 * on the default entry (php -S), on the PSR-15 entry, in FrankenPHP worker
 * mode (several requests in one process) and from a frozen app.
 */
#[Group('integration')]
class PackageRoutesAppTest extends TestCase
{
    private static ?ScratchApp $app = null;

    public static function setUpBeforeClass(): void
    {
        self::$app = new ScratchApp('package-routes');
        self::$app->installPackage('acme-blog', 'Acme\\Blog', 'Acme\\Blog\\BlogServiceProvider');
    }

    public static function tearDownAfterClass(): void
    {
        self::$app?->remove();
        self::$app = null;
    }

    public function testRouteListShowsThePackagesRoutes(): void
    {
        [$out, $code] = self::$app->taphra(['route:list'], ['APP_ENV' => 'dev']);
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('~GET\s*\|\s*/blog/\(\\\\d\+\)\s*\|\s*Acme\\\\Blog\\\\Controllers\\\\PostController/show/%1~', $out);
        $this->assertStringContainsString("Acme\\Blog\\Controllers\\PostController/index (the app's home page is used)", $out);
        $this->assertStringContainsString('blog.show', $out);
    }

    public function testTheDefaultEntryServesThem(): void
    {
        [$status, , $body] = self::$app->request('GET', '/blog/5');
        $this->assertSame(200, $status, $body);
        $this->assertSame('blog post 5', $body);

        [$status, , $body] = self::$app->request('POST', '/blog');
        $this->assertSame(200, $status, $body);
        $this->assertSame('blog stored', $body);

        [$status, , $body] = self::$app->request('GET', '/');
        $this->assertSame(200, $status, $body);
        $this->assertStringNotContainsString('blog index', $body, "the app's home page stays the app's");

        [$status, , $body] = self::$app->request('GET', '/blog/do/index');
        $this->assertSame(200, $status, $body);
        $this->assertSame('blog index', $body);
        foreach (['redirect', 'beforeAction', '_hidden', 'listAll', 'countPosts'] as $method) {
            [$status, , $body] = self::$app->request('GET', '/blog/do/' . $method);
            $this->assertSame(404, $status, $method . ': ' . $body);
        }
    }

    public function testThePsr15EntryServesThem(): void
    {
        // Nothing has booted the providers yet: ActionDispatcherMiddleware does.
        [$out] = self::$app->php(
            '$r = (new \Taphra\Http\MiddlewarePipeline())->pipe(new \Taphra\Http\ActionDispatcherMiddleware())'
            . '->handle(new \Nyholm\Psr7\ServerRequest("GET", "/blog/6"));'
            . 'echo $r->getStatusCode(), " ", $r->getBody();',
            ['APP_ENV' => 'dev']
        );
        $this->assertSame('200 blog post 6', $out);
    }

    public function testAFrankenPhpWorkerServesThemOnEveryRequest(): void
    {
        // The skeleton's worker script, with a stand-in for FrankenPHP's
        // request loop: three requests in one process.
        [$out] = self::$app->php(<<<'PHP'
function frankenphp_handle_request(callable $handler): bool
{
    static $uris = ['/blog/1', '/blog/2', '/blog'];
    $uri = array_shift($uris);
    if ($uri === null) {
        return false;
    }
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI']    = $uri;
    $_SERVER['SCRIPT_NAME']    = '/frankenphp-worker.php';
    $handler();
    echo "|";
    return true;
}
require 'app/Static/frankenphp-worker.php';
PHP, ['APP_ENV' => 'dev']);
        $this->assertSame('blog post 1|blog post 2|blog index|', $out);
    }

    /** Runs last: the same routes from the frozen file `optimize` writes. */
    public function testAFrozenAppServesThem(): void
    {
        [$out, $code] = self::$app->taphra(['optimize'], ['APP_ENV' => 'dev']);
        $this->assertSame(0, $code, $out);
        try {
            [$out] = self::$app->php('echo defined("TPHR_OPTIMIZED") ? "frozen" : "not frozen";', ['APP_ENV' => 'dev']);
            $this->assertSame('frozen', $out);

            [$status, , $body] = self::$app->request('GET', '/blog/8');
            $this->assertSame(200, $status, $body);
            $this->assertSame('blog post 8', $body);
        } finally {
            self::$app->taphra(['optimize:clear'], ['APP_ENV' => 'dev']);
        }
    }
}
