<?php

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Taphra\Exceptions\MethodNotAllowedException;
use Taphra\Exceptions\NotFoundException;
use Taphra\FrontController;
use Taphra\Router;
use Taphra\Testing\HttpTestCase;

class RouteGuardSecretController extends \Taphra\Controller
{
    public function page(): string { return 'secret content'; }
}

class RouteGuardItemsController extends \Taphra\Controller
{
    public function show($id = null): string { return 'item ' . $id; }
    public function destroy($id = null): string { return 'destroyed ' . $id; }
    public function destroy_dark($id = null): string { return 'destroyed dark ' . $id; }
    public function remove($id = null): string { return 'removed ' . $id; }
    public function save(): string { return 'saved'; }
}

class RouteGuardPanelController extends \Taphra\Controller
{
    public function ok(): string { return 'panel content'; }
}

class RouteGuardBoomController extends \Taphra\Controller
{
    public function fail(): string { throw new \RuntimeException('boom with secret detail'); }
    public function missing(): string { throw new \Taphra\Db\RecordNotFoundException('no such row'); }
}

class RouteGuardDenyMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $factory = new Psr17Factory();
        return $factory->createResponse(401)->withBody($factory->createStream('denied'));
    }
}

/**
 * Route middleware and route methods hold on both entries (H1, H2): the
 * default FrontController entry (index.php) and the PSR-15 pipeline.
 *
 *   GET  /rg-secret/page      group route guarded by a middleware that denies
 *   GET  /rg-items/:id        show
 *   POST /rg-items/:id/destroy
 */
#[Group('integration')]
class RouteGuardTest extends HttpTestCase
{
    public static function setUpBeforeClass(): void
    {
        $router = Router::getInstance();
        $router->addRouteGroup('/rg-secret', ['GET /page' => 'routeguardsecret/page'], [RouteGuardDenyMiddleware::class]);
        $router->addRoute('GET', '/rg-items/:id', 'routeguarditems/show');
        $router->addRoute('POST', '/rg-items/:id/destroy', 'routeguarditems/destroy');
        // remove: bound to POST and, by an all: route, to any method
        $router->addRoute('POST', '/rg-items/:id/remove', 'routeguarditems/remove');
        $router->addRoute('ALL', '/rg-any/:id/remove', 'routeguarditems/remove');
        $router->addRoute('ALL', '/rg-any/save', 'routeguarditems/save');
        $router->addRoute('POST', '/rg-items/save', 'routeguarditems/save');
        // a group whose target has a placeholder action
        $router->addRouteGroup('/rg-panel', ['GET /(\\w+)' => 'routeguardpanel/%1'], [RouteGuardDenyMiddleware::class]);
    }

    private function withStrictRouting(callable $test): void
    {
        $saved = \Taphra\Config::get('app.routing', []);
        \Taphra\Config::set('app.routing', ['strict' => true]);
        try {
            $test();
        } finally {
            \Taphra\Config::set('app.routing', $saved);
        }
    }

    // ── GET never reaches an action bound to an unsafe method ─────────────────

    public function testConventionGetCannotReachAnActionBoundToPostEvenWhenAllBindsItToo(): void
    {
        $this->get('/routeguarditems/remove/7')->assertStatus(405)->assertDontSee('removed');
        $this->dispatch('HEAD', '/routeguarditems/remove/7')->assertStatus(405);
    }

    public function testThemedVariantFollowsItsBaseAction(): void
    {
        $this->get('/routeguarditems/destroy_dark/7')->assertStatus(405)->assertDontSee('destroyed');
    }

    public function testGroupWithAPlaceholderActionGuardsTheConventionUrl(): void
    {
        $this->get('/rg-panel/ok')->assertStatus(401)->assertDontSee('panel content');
        $this->get('/routeguardpanel/ok')->assertNotFound()->assertDontSee('panel content');
    }

    // ── strict mode ───────────────────────────────────────────────────────────

    public function testWithoutStrictModeAllRoutesAnswerAnyMethod(): void
    {
        $this->get('/rg-any/7/remove')->assertOk();
        $this->post('/routeguarditems/remove/7')->assertOk();
    }

    public function testStrictModeKeepsUnsafeMethodsToTheirOwnRoutes(): void
    {
        $this->withStrictRouting(function (): void {
            // convention URL and all: route: refused for POST
            $this->post('/routeguarditems/remove/7')->assertStatus(405)->assertDontSee('removed');
            $this->post('/rg-any/7/remove')->assertStatus(405)->assertDontSee('removed');
            $this->post('/routeguarditems/show/7')->assertStatus(405)->assertHeader('Allow', 'GET');
            $this->post('/routeguardboom/fail')->assertStatus(405)->assertHeader('Allow', 'GET, HEAD');
            // all: route to an action bound to POST: refused for GET as well
            $this->get('/rg-any/7/remove')->assertStatus(405)->assertDontSee('removed');
            $this->get('/rg-any/save')->assertStatus(405)->assertDontSee('saved');
            // the POST route works, and GET pages still do
            $this->post('/rg-items/7/remove')->assertOk()->assertSee('removed 7');
            $this->post('/rg-items/save')->assertOk()->assertSee('saved');
            $this->get('/rg-items/7')->assertOk()->assertSee('item 7');
            $this->get('/routeguarditems/show/7')->assertOk();
        });
    }

    // ── PSR-15 entry ──────────────────────────────────────────────────────────

    public function testGroupMiddlewareRunsOnTheRoute(): void
    {
        $this->get('/rg-secret/page')->assertStatus(401)->assertDontSee('secret content');
    }

    public function testConventionUrlCannotSkipTheMiddleware(): void
    {
        $this->get('/routeguardsecret/page')->assertNotFound()->assertDontSee('secret content');
    }

    public function testWrongMethodOnADeclaredRouteIs405(): void
    {
        $this->get('/rg-items/7/destroy')->assertStatus(405)->assertHeader('Allow', 'POST')->assertDontSee('destroyed');
    }

    public function testConventionUrlCannotRunAPostOnlyActionWithGet(): void
    {
        // <img src="/routeguarditems/destroy/7"> must not delete anything.
        $this->get('/routeguarditems/destroy/7')->assertStatus(405)->assertDontSee('destroyed');
    }

    public function testTheRightMethodStillWorks(): void
    {
        $this->post('/rg-items/7/destroy')->assertOk()->assertSee('destroyed 7');
        $this->get('/rg-items/7')->assertOk()->assertSee('item 7');
    }

    public function testUnexpectedErrorIsA500(): void
    {
        $this->get('/routeguardboom/fail')->assertStatus(500);
    }

    public function testMissingRecordIsA404(): void
    {
        $this->get('/routeguardboom/missing')->assertNotFound();
    }

    public function testProductionHidesTheErrorMessage(): void
    {
        $mode = $GLOBALS['APP_MODE'];
        $GLOBALS['APP_MODE'] = TPHR_PRODUCTION;
        try {
            $this->get('/routeguardboom/fail')->assertStatus(500)->assertDontSee('secret detail')->assertSee('Internal Server Error');
        } finally {
            $GLOBALS['APP_MODE'] = $mode;
        }
    }

    // ── FrontController entry (index.php) ─────────────────────────────────────

    /** Run one request through `new FrontController()`; returns its output. */
    private function frontController(string $method, string $uri): string
    {
        $server = $_SERVER;
        $get    = $_GET;
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI']    = $uri;
        $_SERVER['SCRIPT_NAME']    = '/index.php';
        $_GET = [];
        // HttpTestCase turns automatic dispatch off for its own requests.
        FrontController::$skipAutoDispatch = false;
        ob_start();
        try {
            new FrontController();
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
            FrontController::$skipAutoDispatch = true;
            $_SERVER = $server;
            $_GET    = $get;
            http_response_code(200);
        }
    }

    public function testDefaultEntryRunsGroupMiddleware(): void
    {
        $out = $this->frontController('GET', '/rg-secret/page');

        $this->assertStringContainsString('denied', $out);
        $this->assertStringNotContainsString('secret content', $out);
    }

    public function testDefaultEntryRefusesTheConventionUrlIntoAGuardedAction(): void
    {
        $this->expectException(NotFoundException::class);
        $this->frontController('GET', '/routeguardsecret/page');
    }

    public function testDefaultEntryAnswers405ForTheWrongMethod(): void
    {
        try {
            $this->frontController('GET', '/routeguarditems/destroy/7');
            $this->fail('a GET reached a POST-only action');
        } catch (MethodNotAllowedException $e) {
            $this->assertSame(['POST'], $e->getAllowedMethods());
        }
    }

    public function testDefaultEntryIgnoresAClientUu(): void
    {
        // The rewrite rule appends ?__Uu__=...; a second one from the client
        // used to win. The request URI decides.
        $out = $this->frontController('GET', '/rg-items/3?__Uu__=routeguardsecret/page');

        $this->assertSame('item 3', $out);
    }

    public function testDefaultEntryRunsTheRightMethod(): void
    {
        $this->assertSame('destroyed 9', $this->frontController('POST', '/rg-items/9/destroy'));
    }
}
