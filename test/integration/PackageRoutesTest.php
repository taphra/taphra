<?php

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Taphra\Console\Commands\RouteListCommand;
use Taphra\FrontController;
use Taphra\Router;
use Taphra\Testing\HttpTestCase;

/** An app controller, for the routes the app declares over a package's. */
class PackageRoutesAppController extends \Taphra\Controller
{
    public function index(): string { return 'app route'; }
}

/** A global app controller that an app route names in full, with middleware. */
class PackageRoutesGuardedController extends \Taphra\Controller
{
    public function secret(): string { return 'guarded secret'; }
}

/** Route middleware that answers 401 itself. */
class PackageRoutesDenyMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $factory = new Psr17Factory();
        return $factory->createResponse(401)->withBody($factory->createStream('denied by the package'));
    }
}

/**
 * Routes from a Composer package (#18): Router::addPackageRoutes() registers
 * routes whose targets name controllers in the package's namespace
 * (test/fixtures/packages/acme-blog), served on both entries, after the app's
 * own routes, with the same action checks as app controllers.
 */
#[Group('integration')]
class PackageRoutesTest extends HttpTestCase
{
    private static bool $registered = false;

    /** Autoload the fixture package and register its routes once for the class. */
    public static function setUpBeforeClass(): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;
        spl_autoload_register(static function (string $class): void {
            if (str_starts_with($class, 'Acme\\Blog\\')) {
                $file = dirname(__DIR__) . '/fixtures/packages/acme-blog/src/' . str_replace('\\', '/', substr($class, 10)) . '.php';
                if (is_file($file)) {
                    require $file;
                }
            }
        });

        $router = Router::getInstance();
        // App routes declared before the package's: the app keeps them.
        $router->addRoute('GET', '/pr-shared', 'packageroutesapp/index');
        $router->addRoute('ALL', '/pr-all-app', 'packageroutesapp/index');
        $router->addRoute('GET', '/pr-app-path', 'packageroutesapp/index', 'pr.taken');

        $router->addPackageRoutes('Acme\\Blog\\Controllers', [
            'GET /pr-blog'            => 'post/index',
            'GET /pr-blog/{id:\d+}'   => 'post/show',
            'POST /pr-blog'           => 'post/store',
            'GET /pr-blog/call/(\w+)' => 'post/%1',
            'GET /pr-shared'          => 'post/index',
            'GET /pr-shared-later'    => 'post/index',
            'GET /pr-all-app'         => 'post/index',
            'GET'                     => ['/pr-first' => 'post/index'],
            'names'                   => ['pr.blog.show' => '/pr-blog/{id:\d+}', 'pr.taken' => '/pr-package-path'],
        ]);
        $router->addPackageRoutes('Acme\\Blog\\Controllers', ['GET /pr-blog-admin/stats' => 'admin/stats'], [PackageRoutesDenyMiddleware::class]);
        // A second package with the same route: the first one registered wins.
        $router->addPackageRoutes('Other\\Package\\Controllers', ['GET /pr-first' => 'thing/index']);
        // A package with a HEAD route of its own does not hide the GET routes of the others from HEAD.
        $router->addPackageRoutes('Acme\\Blog\\Controllers', ['HEAD /pr-head-only' => 'post/index']);

        // An app route declared after the package's still wins.
        $router->addRoute('GET', '/pr-shared-later', 'packageroutesapp/index');
        // An app route may name any controller by its full class name.
        $router->addRoute('GET', '/pr-fqcn', 'Acme\\Blog\\Controllers\\PostController/show/42');
        // A target with a backslash that the app's lookup finds keeps working as before 1.1.
        require_once dirname(__DIR__) . '/fixtures/packages/app-subnamespace/SubController.php';
        $router->addRoute('GET', '/pr-subnamespace', 'pr\\sub/index');
        // Routes that name an app controller in full guard its convention URLs too.
        require_once dirname(__DIR__) . '/fixtures/packages/app-subnamespace/PrGuardController.php';
        $router->addRoute('POST', '/pr-guarded/{id}/destroy', 'App\\Controllers\\PrGuardController/destroy');
        $router->addRouteGroup('/pr-guarded-admin', ['GET /stats' => '\\App\\Controllers\\PrGuardController/stats'], [PackageRoutesDenyMiddleware::class]);
        $router->addRoute('GET', '/pr-guarded/who', 'App\\Controllers\\PrGuardController/whoAmI');
        $router->addRouteGroup('/pr-global-guard', ['GET /secret' => '\\PackageRoutesGuardedController/secret'], [PackageRoutesDenyMiddleware::class]);
        $router->addRoute('GET', '/pr-not-a-controller', '\\ArrayObject/count');
    }

    // ── The PSR-15 entry (HttpTestCase) ───────────────────────────────────────

    public function testPackageRoutesRunThePackagesControllers(): void
    {
        $this->get('/pr-blog')->assertOk()->assertBodyEquals('blog index');
        $this->get('/pr-blog/7')->assertOk()->assertBodyEquals('blog post 7');
        $this->post('/pr-blog')->assertOk()->assertBodyEquals('blog stored');
        $this->dispatch('HEAD', '/pr-blog')->assertOk();
        $this->dispatch('HEAD', '/pr-blog/7')->assertOk();
        $this->dispatch('HEAD', '/pr-head-only')->assertOk();
    }

    public function testAWrongMethodOnAPackageRouteIs405(): void
    {
        $this->delete('/pr-blog')->assertStatus(405)->assertHeader('Allow', 'GET, POST');
        $this->post('/pr-blog/7')->assertStatus(405)->assertHeader('Allow', 'GET');
    }

    public function testTheAppsRoutesKeepPriority(): void
    {
        $this->get('/pr-shared')->assertOk()->assertBodyEquals('app route');
        $this->get('/pr-shared-later')->assertOk()->assertBodyEquals('app route');
        $this->get('/pr-all-app')->assertOk()->assertBodyEquals('app route');
    }

    public function testTheFirstPackageToRegisterARouteKeepsIt(): void
    {
        $this->get('/pr-first')->assertOk()->assertBodyEquals('blog index');
    }

    public function testTheAppsRouteNamesKeepPriority(): void
    {
        $router = Router::getInstance();
        $this->assertSame('/pr-blog/9', $router->route('pr.blog.show', ['id' => 9]));
        $this->assertSame('/pr-app-path', $router->route('pr.taken'));
    }

    public function testPackageRouteMiddlewareRuns(): void
    {
        $this->get('/pr-blog-admin/stats')->assertUnauthorized()->assertBodyEquals('denied by the package')->assertDontSee('blog admin stats');
    }

    public function testTheActionChecksApplyToPackageControllers(): void
    {
        $this->get('/pr-blog/call/index')->assertOk()->assertBodyEquals('blog index');
        foreach (['redirect', 'beforeAction', 'beforeRender', 'csrf', 'render', '_hidden', 'listAll', 'countPosts', 'missing'] as $method) {
            $this->get('/pr-blog/call/' . $method)->assertNotFound();
        }
    }

    public function testTheConventionUrlCannotReachAPackageController(): void
    {
        $this->get('/Acme%5CBlog%5CControllers%5CPost/index')->assertNotFound()->assertDontSee('blog index');
        $this->get('/Acme%5CBlog%5CControllers%5CPostController/index')->assertNotFound()->assertDontSee('blog index');
    }

    public function testABackslashTargetTheAppFindsResolvesAsBefore(): void
    {
        $this->get('/pr-subnamespace')->assertOk()->assertBodyEquals('app sub-namespace controller');
    }

    public function testRoutesNamingAnAppControllerInFullGuardItsConventionUrls(): void
    {
        $this->post('/pr-guarded/3/destroy')->assertOk()->assertBodyEquals('destroyed 3');
        $this->get('/prGuard/destroy/3')->assertStatus(405)->assertHeader('Allow', 'POST')->assertDontSee('destroyed');
        $this->get('/pr-guarded-admin/stats')->assertUnauthorized();
        $this->get('/prGuard/stats')->assertNotFound()->assertDontSee('guarded stats');
        $this->get('/pr-global-guard/secret')->assertUnauthorized();
        $this->get('/packageroutesguarded/secret')->assertNotFound()->assertDontSee('guarded secret');
    }

    public function testAnAppControllerNamedInFullHasItsShortName(): void
    {
        // As the convention names it: its views are in app/Views/prguard/.
        $this->get('/pr-guarded/who')->assertOk()->assertBodyEquals('PrGuard');
    }

    public function testARouteTargetCanNameAControllerByItsFullClassName(): void
    {
        $this->get('/pr-fqcn')->assertOk()->assertBodyEquals('blog post 42');
        $this->get('/pr-not-a-controller')->assertServerError()->assertDontSee('count');
    }

    // ── The default entry (index.php) and worker mode ─────────────────────────

    /**
     * Run one request through `new FrontController()`, as index.php does.
     *
     * @return array{0: int, 1: string} the status (from the exception that ended the request, if any) and the output
     */
    private function frontController(string $method, string $uri): array
    {
        $server = $_SERVER;
        $get    = $_GET;
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI']    = $uri;
        $_SERVER['SCRIPT_NAME']    = '/index.php';
        $_GET = [];
        FrontController::$skipAutoDispatch = false;
        ob_start();
        try {
            new FrontController();
            $status = http_response_code() ?: 200;
            return [is_int($status) ? $status : 200, (string) ob_get_contents()];
        } catch (\Throwable $e) {
            return [\Taphra\ErrorHandling::httpStatusFor($e), (string) ob_get_contents()];
        } finally {
            ob_end_clean();
            FrontController::$skipAutoDispatch = true;
            $_SERVER = $server;
            $_GET    = $get;
            http_response_code(200);
        }
    }

    public function testTheDefaultEntryServesPackageRoutes(): void
    {
        $this->assertSame([200, 'blog post 5'], $this->frontController('GET', '/pr-blog/5'));
        $this->assertSame([200, 'app route'], $this->frontController('GET', '/pr-shared'));
        $this->assertSame([401, 'denied by the package'], $this->frontController('GET', '/pr-blog-admin/stats'));
        $this->assertSame(405, $this->frontController('DELETE', '/pr-blog')[0]);
        $this->assertSame(404, $this->frontController('GET', '/pr-blog/call/redirect')[0]);
        $this->assertSame(404, $this->frontController('GET', '/Acme%5CBlog%5CControllers%5CPost/index')[0]);
    }

    public function testPackageRoutesStayForEveryRequestOfAWorker(): void
    {
        // FrankenPHP worker mode: one process, RequestState::reset() before each request.
        foreach (['/pr-blog/1', '/pr-blog/2', '/pr-blog'] as $i => $uri) {
            \Taphra\RequestState::reset();
            FrontController::$skipAutoDispatch = true;
            $this->assertSame([200, ['blog post 1', 'blog post 2', 'blog index'][$i]], $this->frontController('GET', $uri));
        }
    }

    // ── route:list, frozen routes and mistakes ────────────────────────────────

    public function testRouteListShowsPackageRoutesWithTheirClass(): void
    {
        $rows = RouteListCommand::routeRows(Router::getInstance());
        $this->assertContains(['GET', '/pr-blog/(\d+)', 'Acme\Blog\Controllers\PostController/show/%1'], $rows);
        $this->assertContains(['GET', '/pr-shared', "Acme\\Blog\\Controllers\\PostController/index (the app's route is used)"], $rows);
        $this->assertContains(['GET', '/pr-shared', 'packageroutesapp/index'], $rows);
    }

    public function testPackageRoutesAreNotFrozen(): void
    {
        // `php taphra optimize` freezes the app's routes only; the providers
        // add the package routes again in every process.
        $state = Router::getInstance()->getCompiledState();
        $this->assertArrayNotHasKey('\/pr-blog', $state['method_map']['GET']);
        $this->assertArrayHasKey('\/pr-shared', $state['method_map']['GET'], 'the app route is frozen');
        $this->assertArrayNotHasKey('pr.blog.show', $state['named']);
        $this->assertArrayHasKey('pr.taken', $state['named']);
    }

    public function testATargetMustNameItsController(): void
    {
        $router = Router::getInstance();
        try {
            $router->addPackageRoutes('Acme\\Blog\\Controllers', [
                'GET /pr-never' => 'post/index',
                'GET /pr-bad'   => '%1/index',
            ]);
            $this->fail('a placeholder controller must be refused');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('%1/index', $e->getMessage());
        }
        $this->get('/pr-never')->assertNotFound();
    }

    public function testMistakesAreRefused(): void
    {
        $router = Router::getInstance();
        foreach ([
            ['not a namespace', ['GET /x' => 'post/index']],
            ['Acme\\Blog\\Controllers', ['blog' => 'post/index']],
            ['Acme\\Blog\\Controllers', ['FETCH /x' => 'post/index']],
            ['Acme\\Blog\\Controllers', ['GET /x' => ['post/index']]],
            ['Acme\\Blog\\Controllers', ['GET /x' => '../post/index']],
        ] as [$namespace, $routes]) {
            try {
                $router->addPackageRoutes($namespace, $routes);
                $this->fail('refused: ' . json_encode($routes));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('addPackageRoutes()', $e->getMessage());
            }
        }
    }

    public function testAPackageRouteOnlyTargetsTheControllersOfItsNamespace(): void
    {
        $router = Router::getInstance();
        $before = count($router->getRoutes());
        foreach ([
            '\\PackageRoutesAppController/index',                 // a global (app) class
            'App\\Controllers\\PrGuardController/stats',           // an app controller by its full name
            '\\App\\Controllers\\PrGuardController/destroy',
            'Other\\Package\\Controllers\\ThingController/index', // another namespace
            'Acme\\Blog\\ControllersX\\PostController/index',      // a namespace that only starts the same
        ] as $target) {
            try {
                $router->addPackageRoutes('Acme\\Blog\\Controllers', ['GET /pr-blog-ok' => 'post/index', 'GET /pr-outside' => $target]);
                $this->fail('refused: ' . $target);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString("the route 'GET /pr-outside' targets", $e->getMessage(), $target);
                $this->assertStringContainsString('which is not a controller of Acme\\Blog\\Controllers', $e->getMessage());
            }
        }
        $this->assertCount($before, $router->getRoutes(), 'nothing of a refused call is added');

        // A class of a sub-namespace is the package's own.
        $router->addPackageRoutes('Acme\\Blog\\Controllers', ['GET /pr-sub-ns' => 'acme\\blog\\controllers\\Admin\\StatsController/index']);
        $this->assertContains(['method' => 'GET', 'pattern' => '\\/pr-sub-ns', 'target' => 'acme\\blog\\controllers\\Admin\\StatsController/index', 'package' => true], $router->getRoutes());
    }

    public function testTheAppsControllerNamespaceIsNotAPackages(): void
    {
        $router = Router::getInstance();
        foreach (['App\\Controllers', '\\App\\Controllers', 'app\\controllers\\Admin'] as $namespace) {
            try {
                $router->addPackageRoutes($namespace, ['GET /pr-app-ns' => 'prGuard/stats']);
                $this->fail('refused: ' . $namespace);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString("is the app's controller namespace", $e->getMessage());
            }
        }
        $this->get('/pr-app-ns')->assertNotFound();
        // App\ControllersExtra is not App\Controllers.
        $router->addPackageRoutes('App\\ControllersExtra', ['GET /pr-app-ns-extra' => 'thing/index']);
        $this->addToAssertionCount(1);
    }
}
