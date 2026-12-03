<?php

namespace Taphra\Testing;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Server\MiddlewareInterface;
use Taphra\FrontController;
use Taphra\Http\ActionDispatcherMiddleware;
use Taphra\Http\MiddlewarePipeline;

/**
 * Base test class for in-process HTTP integration tests.
 *
 * Builds a real PSR-15 MiddlewarePipeline, dispatches a synthesised request
 * through ActionDispatcherMiddleware, and returns a TestResponse with
 * chainable PHPUnit assertions.
 *
 * No HTTP server, curl, or socket required — the request is dispatched
 * entirely in-process against the same application code that runs in production.
 *
 * Usage:
 *
 *   class MyTest extends HttpTestCase {
 *       public function testIndexReturnsOk(): void {
 *           $this->get('/')->assertOk()->assertSee('Welcome');
 *       }
 *
 *       public function testCreateUser(): void {
 *           $this->postJson('/api/users', ['name' => 'Alice', 'email' => 'a@example.com'])
 *                ->assertCreated()
 *                ->assertJsonPath('name', 'Alice');
 *       }
 *
 *       public function testWebhook(): void {
 *           $this->postRaw('/webhooks/billing', $payload, 'application/json', ['X-Signature' => $signature])
 *                ->assertOk();
 *       }
 *   }
 *
 * Override buildPipeline() to add your own middleware (auth, CORS, etc.):
 *
 *   protected function buildPipeline(): MiddlewarePipeline {
 *       return (new MiddlewarePipeline())
 *           ->pipe(new MyAuthMiddleware())
 *           ->pipe(new ActionDispatcherMiddleware());
 *   }
 *
 * @group integration
 */
abstract class HttpTestCase extends TestCase
{
    /** Additional middleware prepended before ActionDispatcherMiddleware. */
    private array $extraMiddleware = [];

    /**
     * Stop FrontController from dispatching on its own, so each test sends its own
     * requests, and start with no extra middleware.
     */
    protected function setUp(): void
    {
        parent::setUp();
        FrontController::$skipAutoDispatch = true;
        $this->extraMiddleware = [];
    }

    /**
     * Turn automatic dispatch back on and drop the middleware this test added.
     */
    protected function tearDown(): void
    {
        FrontController::$skipAutoDispatch = false;
        $this->extraMiddleware = [];
        parent::tearDown();
    }

    // ── Pipeline builder ──────────────────────────────────────────────────────

    /**
     * Build the middleware pipeline used for every request dispatched by this test.
     *
     * Override to add application-specific middleware (auth gates, CORS, etc.)
     * before the ActionDispatcherMiddleware terminator.
     *
     * The returned pipeline MUST end with ActionDispatcherMiddleware (or a
     * functionally equivalent terminator) so that controller actions are invoked.
     */
    protected function buildPipeline(): MiddlewarePipeline
    {
        $pipeline = new MiddlewarePipeline();

        foreach ($this->extraMiddleware as $mw) {
            $pipeline->pipe($mw);
        }

        $pipeline->pipe(new ActionDispatcherMiddleware());

        return $pipeline;
    }

    /**
     * Temporarily add middleware to the pipeline for the current test.
     * Must be called before the first dispatch call to take effect.
     *
     * @return $this
     */
    protected function withMiddleware(MiddlewareInterface ...$middleware): static
    {
        foreach ($middleware as $mw) {
            $this->extraMiddleware[] = $mw;
        }
        return $this;
    }

    // ── Convenience request methods ───────────────────────────────────────────

    public function get(string $path, array $headers = []): TestResponse
    {
        return $this->dispatch('GET', $path, [], $headers);
    }

    /**
     * Dispatch a POST request with $body as form fields (parsed body and $_POST).
     */
    public function post(string $path, array $body = [], array $headers = []): TestResponse
    {
        return $this->dispatch('POST', $path, $body, $headers);
    }

    /**
     * Dispatch a PUT request with $body as form fields (parsed body and $_POST).
     */
    public function put(string $path, array $body = [], array $headers = []): TestResponse
    {
        return $this->dispatch('PUT', $path, $body, $headers);
    }

    /**
     * Dispatch a PATCH request with $body as form fields (parsed body and $_POST).
     */
    public function patch(string $path, array $body = [], array $headers = []): TestResponse
    {
        return $this->dispatch('PATCH', $path, $body, $headers);
    }

    /**
     * Dispatch a DELETE request, with optional form fields in $body.
     */
    public function delete(string $path, array $body = [], array $headers = []): TestResponse
    {
        return $this->dispatch('DELETE', $path, $body, $headers);
    }

    /**
     * Dispatch a POST request with a JSON body and an Accept: application/json header.
     */
    public function postJson(string $path, array $data = [], array $headers = []): TestResponse
    {
        $headers['Content-Type'] = 'application/json';
        $headers['Accept']       = 'application/json';
        return $this->dispatch('POST', $path, $data, $headers, true);
    }

    /**
     * Dispatch a PUT request with a JSON body and an Accept: application/json header.
     */
    public function putJson(string $path, array $data = [], array $headers = []): TestResponse
    {
        $headers['Content-Type'] = 'application/json';
        $headers['Accept']       = 'application/json';
        return $this->dispatch('PUT', $path, $data, $headers, true);
    }

    /**
     * Dispatch a PATCH request with a JSON body and an Accept: application/json header.
     */
    public function patchJson(string $path, array $data = [], array $headers = []): TestResponse
    {
        $headers['Content-Type'] = 'application/json';
        $headers['Accept']       = 'application/json';
        return $this->dispatch('PATCH', $path, $data, $headers, true);
    }

    // ── Core dispatcher ───────────────────────────────────────────────────────

    /**
     * Build a PSR-7 ServerRequest, set superglobals so Taphra\Request works,
     * run the pipeline, and return a TestResponse.
     *
     * As a web server does, the request headers are also in $_SERVER while
     * the request runs (HTTP_HX_REQUEST, HTTP_ACCEPT, CONTENT_TYPE ...), for
     * the code that reads them there (isHtmx(), Request::headers(), the
     * X-CSRF-Token check); $_SERVER is put back afterwards. Each request
     * starts with status 200 and a fresh Taphra\Request, so one request's
     * status or headers never carry over to the next.
     *
     * @param string $method    HTTP method (GET, POST, PUT, …)
     * @param string $path      Request URI path, e.g. '/users/1'
     * @param array  $body      Request body (form fields or JSON data if $asJson = true)
     * @param array  $headers   Additional request headers
     * @param bool   $asJson    When true, $body is JSON-encoded in the request body
     */
    protected function dispatch(
        string $method,
        string $path,
        array  $body    = [],
        array  $headers = [],
        bool   $asJson  = false
    ): TestResponse {
        if ($asJson) {
            return $this->send($method, $path, $headers, [], $body !== [] ? (string) json_encode($body) : null);
        }
        return $this->send($method, $path, $headers, $body, null);
    }

    /**
     * Dispatch a request with a raw body and its Content-Type, as a client
     * sends it: a webhook's signed payload, XML, a JSON list, malformed JSON.
     * The body is the PSR-7 request's body, as the client sent it, and the
     * pipeline handles it as on a server: JsonBodyMiddleware or
     * RequestBodyMiddleware parse it when the pipeline has them, and a JSON
     * object or list also fills $_POST. A form-urlencoded body fills $_POST
     * and the parsed body, as PHP does. An action reads the raw body with
     * Taphra\Request::rawBody() (php://input is empty in tests).
     *
     *   $this->sendRaw('PUT', '/api/feed', '<feed/>', 'application/xml');
     *
     * sendRaw() and postRaw() declare no native return type, so that a test
     * base class's own method of the same name, with or without one, stays
     * compatible.
     *
     * @param string $method       HTTP method (POST, PUT, PATCH, ...).
     * @param string $path         Request URI path, with an optional query string.
     * @param string $body         The body, byte for byte.
     * @param string $contentType  The Content-Type header, e.g. 'application/json'.
     * @param array  $headers      Other request headers (a Content-Type here is replaced by $contentType).
     * @return TestResponse
     */
    public function sendRaw(string $method, string $path, string $body, string $contentType, array $headers = [])
    {
        foreach (array_keys($headers) as $name) {
            if (strcasecmp((string) $name, 'Content-Type') === 0) {
                unset($headers[$name]);
            }
        }
        $headers['Content-Type'] = $contentType;
        $form = [];
        if (stripos($contentType, 'application/x-www-form-urlencoded') === 0) {
            parse_str($body, $form);
        }
        return $this->send($method, $path, $headers, $form, $body);
    }

    /**
     * Dispatch a POST request with a raw body and its Content-Type (see sendRaw()):
     *
     *   $this->postRaw('/webhooks/stripe', $payload, 'application/json', ['Stripe-Signature' => $signature]);
     *
     * @param string $path         Request URI path, with an optional query string.
     * @param string $body         The body, byte for byte.
     * @param string $contentType  The Content-Type header, e.g. 'application/json'.
     * @param array  $headers      Other request headers.
     * @return TestResponse
     */
    public function postRaw(string $path, string $body, string $contentType, array $headers = [])
    {
        return $this->sendRaw('POST', $path, $body, $contentType, $headers);
    }

    /**
     * Build the PSR-7 request, set the superglobals, run the pipeline and
     * return the response (see dispatch() for what is set and restored).
     *
     * @param string      $method   HTTP method.
     * @param string      $path     Request URI path, with an optional query string.
     * @param array       $headers  Request headers.
     * @param array       $form     Form fields: $_POST and, when not empty, the parsed body.
     * @param string|null $raw      The body stream's content; null for no body.
     */
    private function send(string $method, string $path, array $headers, array $form, ?string $raw): TestResponse
    {
        // ── Save superglobal state ────────────────────────────────────────────
        $prevMethod  = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $prevPost    = $_POST;
        $prevGet     = $_GET;
        $prevServer  = self::putHeadersInServer($headers);

        try {
            // A new request starts as 200, as on a web server, and
            // Taphra\Request reads it afresh (as RequestState::reset() does).
            http_response_code(200);
            \Taphra\Request::reset();

            // ── Superglobals — Taphra\Request reads these directly ───────────
            $_SERVER['REQUEST_METHOD'] = strtoupper($method);
            $_POST = $form;

            // Strip query string from path for superglobal $_GET
            $pathOnly = (string) parse_url($path, PHP_URL_PATH);
            $qs       = (string) parse_url($path, PHP_URL_QUERY);
            $_GET     = [];
            if ($qs !== '') {
                parse_str($qs, $_GET);
            }

            // ── PSR-7 request ─────────────────────────────────────────────────
            $factory = new Psr17Factory();

            // Taphra router reads the URL from the __Uu__ query param.
            // Strip the leading slash; the route table uses 'controller/action' format.
            $routeKey = ltrim($pathOnly, '/');

            // Merge __Uu__ with any query-string params from the path
            $queryParams             = $_GET;
            $queryParams['__Uu__']   = $routeKey;

            $uri = $factory->createUri($path);

            /** @var ServerRequest $request */
            $request = new ServerRequest(
                strtoupper($method),
                $uri,
                $headers,
                null,  // body stream — set below
                '1.1',
                $_SERVER
            );

            $request = $request->withQueryParams($queryParams);

            if ($raw !== null && $raw !== '') {
                $request = $request->withBody($factory->createStream($raw));
            }
            if ($form !== []) {
                $request = $request->withParsedBody($form);
            }

            // ── Dispatch ──────────────────────────────────────────────────────
            // The request is current for the whole pipeline, so middleware
            // can read its body with Request::rawBody() (php://input is empty here).
            $response = \Taphra\Http\ControllerDispatchMiddleware::withCurrentRequest(
                $request,
                fn () => $this->buildPipeline()->handle($request)
            );

            return new TestResponse($response);
        } finally {
            // ── Restore superglobals ──────────────────────────────────────────
            $_SERVER['REQUEST_METHOD'] = $prevMethod;
            $_POST                     = $prevPost;
            $_GET                      = $prevGet;
            self::restoreServer($prevServer);
            \Taphra\Request::reset();
        }
    }

    /**
     * Put request headers in $_SERVER the way a web server does: HX-Request
     * as HTTP_HX_REQUEST, Content-Type and Content-Length as CONTENT_TYPE
     * and CONTENT_LENGTH. Several values of one header are joined with ", ".
     *
     * @param  array<string, string|string[]> $headers  The request headers.
     * @return array{previous: array<string, mixed>, written: array<string, string>}
     *         For each key it set: the value before (null when unset) and the value it wrote, for restoreServer().
     */
    private static function putHeadersInServer(array $headers): array
    {
        $previous = [];
        $written  = [];
        foreach ($headers as $name => $value) {
            $key = strtoupper(str_replace('-', '_', (string) $name));
            if ($key !== 'CONTENT_TYPE' && $key !== 'CONTENT_LENGTH') {
                $key = 'HTTP_' . $key;
            }
            if (!array_key_exists($key, $previous)) {
                $previous[$key] = $_SERVER[$key] ?? null;
            }
            $written[$key] = is_array($value) ? implode(', ', array_map('strval', $value)) : (string) $value;
            $_SERVER[$key] = $written[$key];
        }
        return ['previous' => $previous, 'written' => $written];
    }

    /**
     * Put back the $_SERVER keys putHeadersInServer() set, as they were
     * before the request: only a key that still holds the value it wrote.
     * A key the app changed or removed while the request ran keeps the
     * app's change, as on 1.0.2, where the test's headers were never in
     * $_SERVER. (The pipeline writes CONTENT_TYPE from the same header, so
     * it is put back too.)
     *
     * @param array{previous: array<string, mixed>, written: array<string, string>} $state  What putHeadersInServer() returned.
     */
    private static function restoreServer(array $state): void
    {
        foreach ($state['written'] as $key => $value) {
            if (!array_key_exists($key, $_SERVER) || $_SERVER[$key] !== $value) {
                continue;   // the app changed or removed it: leave its change
            }
            $before = $state['previous'][$key] ?? null;
            if ($before === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $before;
            }
        }
    }
}
