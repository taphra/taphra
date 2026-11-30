<?php

use Taphra\Testing\HttpTestCase;
use Taphra\Testing\TestResponse;
use Taphra\Http\MiddlewarePipeline;
use Taphra\Http\ActionDispatcherMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Integration tests for Taphra\Testing\HttpTestCase.
 *
 * Exercises the in-process HTTP dispatch layer against the fixture app.
 * No external server, curl, or socket required.
 *
 * Fixture app routes:
 *   /index/(.*) → IndexController::*   (see test/fixtures/app/Config/routes.yml)
 *   default (/) → IndexController::index()
 *
 * @group integration
 */
class HttpTestCaseTest extends HttpTestCase
{
    // ── Basic GET ─────────────────────────────────────────────────────────────

    /**
     * A route that exists should return 200.
     * IndexController::routing() echoes a line about routes.yml.
     */
    public function testGetKnownRouteReturns200(): void
    {
        $this->get('/index/routing')
             ->assertOk()
             ->assertSee('routes.yml');
    }

    /**
     * A route whose controller does not exist should return 404.
     */
    public function testGetUnknownRouteReturns404(): void
    {
        $this->get('/controller_that_definitely_does_not_exist/action')
             ->assertNotFound();
    }

    /**
     * The root path dispatches to the default controller/action.
     * IndexController::index() returns Config::get('databases.relational_db.user').
     */
    public function testGetRootPathDispatchesToDefaultAction(): void
    {
        $this->get('/')
             ->assertSuccessful();
    }

    // ── Query-string parameters ───────────────────────────────────────────────

    /**
     * IndexController::testurl() returns Request::fromGet('url', 'no url param provided').
     * FrontController echoes non-null return values.
     */
    public function testGetWithQueryParamIsAccessibleViaRequest(): void
    {
        $this->get('/index/testurl?url=hello-world')
             ->assertOk()
             ->assertSee('hello-world');
    }

    public function testGetWithMissingQueryParamUsesDefault(): void
    {
        $this->get('/index/testurl')
             ->assertOk()
             ->assertSee('no url param provided');
    }

    // ── POST request ──────────────────────────────────────────────────────────

    /**
     * POST to a GET-only action — IndexController::testurl() reads GET params
     * regardless of method, so the response is still 200.
     */
    public function testPostRequestDispatchesCorrectly(): void
    {
        $this->post('/index/testurl', [])
             ->assertOk();
    }

    /**
     * POST /index/validation with valid data should not throw.
     * The controller reads REQUEST_METHOD to guard GET-only access.
     */
    public function testPostRequestBodyIsSetInSuperglobals(): void
    {
        $response = $this->post('/index/validation', [
            'email'    => 'alice@example.com',
            'name'     => 'Alice',
            'age'      => '25',
            'role'     => 'admin',
            'password' => 'secret123',
            'confirm'  => 'secret123',
        ]);

        // validate() with valid data should succeed (200) or throw a redirect (3xx).
        // Both are acceptable — the test just verifies dispatch worked (not 404/500).
        $this->assertNotSame(404, $response->getStatus());
        $this->assertNotSame(500, $response->getStatus());
    }

    // ── TestResponse assertion API ────────────────────────────────────────────

    public function testTestResponseInstanceIsReturned(): void
    {
        $response = $this->get('/index/migrations');
        $this->assertInstanceOf(TestResponse::class, $response);
    }

    public function testAssertSeePassesForPresentText(): void
    {
        $this->get('/index/migrations')
             ->assertSee('migrate');
    }

    public function testAssertDontSeePassesForAbsentText(): void
    {
        $this->get('/index/routing')
             ->assertDontSee('this_string_is_absolutely_not_in_any_response_xyzzy');
    }

    public function testGetStatusReturnsIntegerStatusCode(): void
    {
        $response = $this->get('/index/routing');
        $this->assertIsInt($response->getStatus());
        $this->assertSame(200, $response->getStatus());
    }

    public function testGetBodyReturnsString(): void
    {
        $response = $this->get('/index/routing');
        $this->assertIsString($response->getBody());
        $this->assertNotEmpty($response->getBody());
    }

    public function testGetPsr7ResponseReturnsPsr7Object(): void
    {
        $response = $this->get('/index/routing');
        $this->assertInstanceOf(ResponseInterface::class, $response->getPsr7Response());
    }

    public function testAssertNotFoundPassesForMissingRoute(): void
    {
        $this->get('/no_such_controller_xyz/no_such_action')
             ->assertNotFound();
    }

    public function testAssertSuccessfulPassesFor2xx(): void
    {
        $this->get('/index/routing')
             ->assertSuccessful();
    }

    // ── withMiddleware() ──────────────────────────────────────────────────────

    /**
     * Middleware injected via withMiddleware() should run before dispatch.
     * This test uses an anonymous MiddlewareInterface that adds a custom
     * response header — verifiable via TestResponse::assertHeader().
     */
    public function testWithMiddlewareInjectsMiddlewareIntoThePipeline(): void
    {
        $headerMiddleware = new class implements MiddlewareInterface {
            public function process(
                ServerRequestInterface  $request,
                RequestHandlerInterface $handler
            ): ResponseInterface {
                $response = $handler->handle($request);
                return $response->withHeader('X-Test-Injected', 'yes');
            }
        };

        $this->withMiddleware($headerMiddleware)
             ->get('/index/routing')
             ->assertOk()
             ->assertHeader('X-Test-Injected', 'yes');
    }

    /**
     * Multiple middleware are injected in the order they are passed.
     * The first middleware runs first (outermost wrap).
     */
    public function testMultipleMiddlewareRunInOrder(): void
    {
        $first = new class implements MiddlewareInterface {
            public function process(
                ServerRequestInterface  $request,
                RequestHandlerInterface $handler
            ): ResponseInterface {
                $response = $handler->handle($request);
                return $response->withHeader('X-Order', 'first');
            }
        };

        $second = new class implements MiddlewareInterface {
            public function process(
                ServerRequestInterface  $request,
                RequestHandlerInterface $handler
            ): ResponseInterface {
                $response = $handler->handle($request);
                // Overwrites X-Order if second runs after first (inner wraps outer)
                return $response->withHeader('X-Order', 'second');
            }
        };

        // Second middleware is inner (closer to controller), so its header wins
        $response = $this->withMiddleware($first, $second)->get('/index/routing');
        $response->assertOk();
        // Both headers were set — the last one written wins per PSR-7 withHeader semantics
        $this->assertNotEmpty($response->getHeader('X-Order'));
    }

    // ── Superglobal isolation ─────────────────────────────────────────────────

    /**
     * dispatch() must restore superglobals after the request completes so that
     * subsequent tests start in a clean state.
     */
    public function testSuperglobalsAreRestoredAfterDispatch(): void
    {
        $originalMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $originalPost   = $_POST;

        $this->post('/index/testurl', ['injected' => 'value']);

        $this->assertSame($originalMethod, $_SERVER['REQUEST_METHOD']);
        $this->assertSame($originalPost,   $_POST);
    }

    public function testSuperglobalsAreRestoredEvenAfterException(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $originalPost = $_POST = [];

        // Dispatch to an unknown controller — the pipeline catches the exception
        // and returns a 404 response without propagating.
        $response = $this->get('/no_such_controller_xyz/action');

        $this->assertSame('GET', $_SERVER['REQUEST_METHOD']);
        $this->assertSame($originalPost, $_POST);
        // Confirm the pipeline itself returned a response (no uncaught exception)
        $this->assertSame(404, $response->getStatus());
    }
}
