<?php

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Taphra\FrontController;
use Taphra\Router;
use Taphra\Testing\HttpTestCase;

/** An app controller (found by the bare class fallback) that the app's routes guard. */
class PrioAppController extends \Taphra\Controller
{
    public function index(): string { return 'APP'; }
    public function stats(): string { return 'app stats'; }
    public function stats_dark(): string { return 'app stats dark'; }
    public function destroy(): string { return 'app destroyed'; }
    public function open(): string { return 'app open'; }
}

/** Answers 401 itself. */
class PrioDenyMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $factory = new Psr17Factory();
        return $factory->createResponse(401)->withBody($factory->createStream('DENIED'));
    }
}

/**
 * A package route never answers what the app's own routes match or guard
 * (#18): a path an app route declares, for any method (HEAD included), stays
 * the app's, and a package route cannot target an app controller at all, so
 * the guards of the app's routes, their themed variants and wildcard targets
 * included, work as in 1.0.2 whatever packages are registered. Checked on
 * both entries, with a fresh router per test.
 */
#[Group('integration')]
class PackageRouteAppPriorityTest extends HttpTestCase
{
    private ReflectionProperty $routerInstance;
    private mixed $savedRouter;

    /** A fresh router (routes.yml only) for each test; the shared one is put back afterwards. */
    protected function setUp(): void
    {
        parent::setUp();
        spl_autoload_register(static function (string $class): void {
            if (str_starts_with($class, 'Acme\\Blog\\')) {
                $file = dirname(__DIR__) . '/fixtures/packages/acme-blog/src/' . str_replace('\\', '/', substr($class, 10)) . '.php';
                if (is_file($file)) {
                    require_once $file;
                }
            }
        });
        $this->routerInstance = new ReflectionProperty(Router::class, 'instance');
        $this->savedRouter    = $this->routerInstance->getValue();
        $this->routerInstance->setValue(null, null);
    }

    protected function tearDown(): void
    {
        $this->routerInstance->setValue(null, $this->savedRouter);
        parent::tearDown();
    }

    /**
     * One request through `new FrontController()`, as index.php sends it.
     *
     * @return array{0: int, 1: string} status and body
     */
    private function frontController(string $method, string $uri): array
    {
        $server = $_SERVER;
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI']    = $uri;
        $_SERVER['SCRIPT_NAME']    = '/index.php';
        FrontController::$skipAutoDispatch = false;
        http_response_code(200);
        ob_start();
        try {
            new FrontController();
            $status = http_response_code();
            return [is_int($status) ? $status : 200, (string) ob_get_contents()];
        } catch (\Throwable $e) {
            return [\Taphra\ErrorHandling::httpStatusFor($e), (string) ob_get_contents()];
        } finally {
            ob_end_clean();
            FrontController::$skipAutoDispatch = true;
            $_SERVER = $server;
            http_response_code(200);
        }
    }

    /** The status of $method $uri on the PSR-15 entry and on the default entry. */
    private function bothEntries(string $method, string $uri): array
    {
        return [$this->dispatch($method, $uri)->getStatus(), $this->frontController($method, $uri)[0]];
    }

    public function testHeadCannotReachAnAppOverrideThroughAPackageRoute(): void
    {
        $router = Router::getInstance();
        $router->addRoute('HEAD', '/prio-unrelated', 'prioapp/index');
        $router->addRoute('GET', '/prio-private', 'prioapp/index', '', [PrioDenyMiddleware::class]);
        $this->assertSame([405, 405], $this->bothEntries('HEAD', '/prio-private'), 'before any package');

        $router->addPackageRoutes('Acme\\Blog\\Controllers', ['GET /prio-private' => 'post/index']);
        $this->assertSame([401, 401], $this->bothEntries('GET', '/prio-private'));
        $this->assertSame([405, 405], $this->bothEntries('HEAD', '/prio-private'));
        $this->dispatch('HEAD', '/prio-private')->assertHeader('Allow', 'GET')->assertDontSee('blog index');
    }

    public function testAPathTheAppServesForOtherMethodsStaysTheApps(): void
    {
        $router = Router::getInstance();
        $router->addRoute('POST', '/prio-form', 'prioapp/open');
        $router->addPackageRoutes('Acme\\Blog\\Controllers', [
            'GET /prio-form'      => 'post/index',
            'ALL /prio-any/{x}'   => 'post/index',
        ]);
        $router->addRoute('PUT', '/prio-any/{x}', 'prioapp/open');

        $this->assertSame([405, 405], $this->bothEntries('GET', '/prio-form'));
        $this->dispatch('GET', '/prio-form')->assertHeader('Allow', 'POST')->assertDontSee('blog index');
        $this->assertSame([405, 405], $this->bothEntries('GET', '/prio-any/1'), 'an app PUT route owns the path');
        $this->assertSame([200, 200], $this->bothEntries('PUT', '/prio-any/1'));
        $this->dispatch('PUT', '/prio-any/1')->assertBodyEquals('app open');
    }

    public function testAPackageRouteCannotTargetAnAppController(): void
    {
        $router = Router::getInstance();
        foreach (['\\PrioAppController/stats_dark', '\\PrioAppController/open', 'App\\Controllers\\PrioAppController/open'] as $target) {
            try {
                $router->addPackageRoutes('Acme\\Blog\\Controllers', ['GET /prio-alias' => $target]);
                $this->fail('refused: ' . $target);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString("the route 'GET /prio-alias' targets", $e->getMessage());
            }
        }
        $this->assertSame([404, 404], $this->bothEntries('GET', '/prio-alias'));
    }

    public function testAThemedVariantOfAGuardedActionStaysAsIn102(): void
    {
        $router = Router::getInstance();
        $router->addRoute('GET', '/prio-guard', 'prioapp/stats', '', [PrioDenyMiddleware::class]);
        // The convention URL of the themed variant follows its guarded base action.
        $this->assertSame([404, 404], $this->bothEntries('GET', '/prioapp/stats_dark'));

        $router->addPackageRoutes('Acme\\Blog\\Controllers', ['GET /prio-variant' => 'post/index', 'GET /prio-call/(\\w+)' => 'post/%1']);
        $this->assertSame([401, 401], $this->bothEntries('GET', '/prio-guard'));
        $this->assertSame([404, 404], $this->bothEntries('GET', '/prioapp/stats_dark'));
        $this->assertSame([404, 404], $this->bothEntries('GET', '/prioapp/stats'));
        $this->assertSame([404, 404], $this->bothEntries('GET', '/prio-call/stats_dark'), 'a package action, not the app\'s');
    }

    public function testAnAppWildcardGuardStaysAsIn102(): void
    {
        $router = Router::getInstance();
        $router->addRoute('GET', '/prio-wild/{controller}/{action}', '%1/%2', '', [PrioDenyMiddleware::class]);
        $this->assertSame([401, 401], $this->bothEntries('GET', '/prio-wild/prioapp/open'));
        $this->assertSame([404, 404], $this->bothEntries('GET', '/prioapp/open'));

        $router->addPackageRoutes('Acme\\Blog\\Controllers', ['GET /prio-blog' => 'post/index']);
        $this->assertSame([401, 401], $this->bothEntries('GET', '/prio-wild/prioapp/open'));
        $this->assertSame([404, 404], $this->bothEntries('GET', '/prioapp/open'));
        $this->assertSame([200, 200], $this->bothEntries('GET', '/prio-blog'));
    }

    public function testRouteListMarksThePackageRoutesTheAppAnswers(): void
    {
        $router = Router::getInstance();
        $router->addRoute('GET', '/rl-a', 'prioapp/index');
        $router->addRoute('POST', '/rl-b', 'prioapp/open');
        $router->addRoute('PUT', '/rl-c', 'prioapp/open');
        $router->addRoute('ALL', '/rl-d', 'prioapp/open');
        $router->addPackageRoutes('Acme\\Blog\\Controllers', [
            'HEAD /rl-a' => 'post/index',
            'GET /rl-b'  => 'post/index',
            'ALL /rl-c'  => 'post/index',
            'GET /rl-d'  => 'post/index',
            'GET /rl-e'  => 'post/index',
        ]);
        $marks = function () use ($router): array {
            $out = [];
            foreach (\Taphra\Console\Commands\RouteListCommand::routeRows($router) as [$method, $path, $target]) {
                if (str_starts_with($target, 'Acme\\')) {
                    $out[$method . ' ' . $path] = trim(substr($target, strlen('Acme\\Blog\\Controllers\\PostController/index')));
                }
            }
            ksort($out);
            return $out;
        };

        // No app HEAD route: HEAD /rl-a is answered by the app's GET route.
        $this->assertSame([
            'ALL /rl-c'  => '(the app answers this path: its route or 405)',
            'GET /rl-b'  => '(the app answers this path with 405)',
            'GET /rl-d'  => "(the app's route is used)",
            'GET /rl-e'  => '',
            'HEAD /rl-a' => "(the app's route is used)",
        ], $marks());
        $this->assertSame([200, 200], $this->bothEntries('HEAD', '/rl-a'));
        $this->assertSame([405, 405], $this->bothEntries('GET', '/rl-b'));
        $this->assertSame([405, 405], $this->bothEntries('DELETE', '/rl-c'));
        $this->assertSame([200, 200], $this->bothEntries('GET', '/rl-e'));

        // An app HEAD route elsewhere: HEAD no longer uses the app's GET routes, and /rl-a answers 405.
        $router->addRoute('HEAD', '/rl-other', 'prioapp/index');
        $this->assertSame('(the app answers this path with 405)', $marks()['HEAD /rl-a']);
        $this->assertSame([405, 405], $this->bothEntries('HEAD', '/rl-a'));
    }

    public function testAPackagesOwnControllerIsNotAffected(): void
    {
        $router = Router::getInstance();
        $router->addRoute('HEAD', '/prio-unrelated', 'prioapp/index');
        $router->addPackageRoutes('Acme\\Blog\\Controllers', ['GET /prio-blog/{id:\d+}' => 'post/show']);
        $this->assertSame([200, 200], $this->bothEntries('GET', '/prio-blog/3'));
        $this->assertSame([200, 200], $this->bothEntries('HEAD', '/prio-blog/3'), 'packages answer HEAD like GET');
        $this->assertSame([405, 405], $this->bothEntries('POST', '/prio-blog/3'));
    }
}
