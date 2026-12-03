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

/** Lets every request through. */
class PrioPassMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        return $handler->handle($request);
    }
}

/**
 * A package route never answers what the app's own routes match or guard
 * (#18): a path an app route declares, for any method (HEAD included), stays
 * the app's, and a package route that targets an action the app's routes
 * bind needs their middleware and methods. Checked on both entries, with a
 * fresh router per test.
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

        $router->addPackageRoutes('Unused\\Controllers', ['GET /prio-private' => '\\PrioAppController/index']);
        $this->assertSame([401, 401], $this->bothEntries('GET', '/prio-private'));
        $this->assertSame([405, 405], $this->bothEntries('HEAD', '/prio-private'));
        $this->dispatch('HEAD', '/prio-private')->assertHeader('Allow', 'GET')->assertDontSee('APP');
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

    public function testAPackageRouteNeedsTheMiddlewareTheAppPutsOnTheAction(): void
    {
        $router = Router::getInstance();
        $router->addRouteGroup('/prio-admin', ['GET /stats' => 'prioapp/stats'], [PrioDenyMiddleware::class]);
        $router->addPackageRoutes('Unused\\Controllers', ['GET /prio-pkg-stats' => '\\PrioAppController/stats']);

        $this->assertSame([404, 404], $this->bothEntries('GET', '/prio-pkg-stats'));
        $this->dispatch('GET', '/prio-pkg-stats')->assertDontSee('app stats');

        // With the app's middleware on the package route too, it is served.
        $router->addRouteGroup('/prio-open', ['GET /' => 'prioapp/index'], [PrioPassMiddleware::class]);
        $router->addPackageRoutes('Unused\\Controllers', ['GET /prio-pkg-index' => '\\PrioAppController/index'], [PrioPassMiddleware::class]);
        $this->assertSame([200, 200], $this->bothEntries('GET', '/prio-pkg-index'));
        $router->addPackageRoutes('Unused\\Controllers', ['GET /prio-pkg-index-bare' => '\\PrioAppController/index']);
        $this->assertSame([404, 404], $this->bothEntries('GET', '/prio-pkg-index-bare'));
    }

    public function testAPackageRouteKeepsToTheMethodsTheAppAllowsOnTheAction(): void
    {
        $router = Router::getInstance();
        $router->addRoute('POST', '/prio/destroy', 'prioapp/destroy');
        $router->addPackageRoutes('Unused\\Controllers', ['GET /prio-pkg-destroy' => '\\PrioAppController/destroy']);

        $this->assertSame([405, 405], $this->bothEntries('GET', '/prio-pkg-destroy'));
        $this->dispatch('GET', '/prio-pkg-destroy')->assertHeader('Allow', 'POST')->assertDontSee('app destroyed');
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
