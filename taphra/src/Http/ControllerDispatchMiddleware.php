<?php
namespace Taphra\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Taphra\FrontController;
use Taphra\TaphraException;

/**
 * Terminal PSR-15 middleware that executes a resolved controller action.
 *
 * Must always be the last entry in any pipeline — it never calls
 * $handler->handle() and returns a complete response.
 *
 * Used internally by ActionDispatcherMiddleware to allow per-route middleware
 * to run before the FrontController dispatch without duplicating dispatch logic.
 */
class ControllerDispatchMiddleware implements MiddlewareInterface
{
    /** @var FrontController */
    private $fc;
    /** @var string */
    private $controller;
    /** @var string */
    private $action;
    /** @var array */
    private $actionArgs;
    /** @var Psr17Factory */
    private $factory;

    /** @var ServerRequestInterface|null The request whose action is running (see currentRequest()). */
    private static ?ServerRequestInterface $current = null;

    /**
     * The PSR-7 request being handled on the PSR-15 entry, or null on the
     * standard entry (new FrontController()) and outside a request. It is
     * set from ActionDispatcherMiddleware on, so the route middleware and
     * the action see it, and by HttpTestCase for its whole pipeline. Lets
     * code that reads the request from the superglobals and php://input
     * (such as McpController and Request::rawBody()) read the headers and
     * body of the request being handled.
     *
     * @internal
     * @return ServerRequestInterface|null
     */
    public static function currentRequest(): ?ServerRequestInterface
    {
        return self::$current;
    }

    /**
     * Run $handle with $request as currentRequest(), then put back the one
     * that was current before, also when $handle throws.
     *
     * @internal Used by ActionDispatcherMiddleware and HttpTestCase.
     *
     * @param  ServerRequestInterface $request  The request being handled.
     * @param  callable(): ResponseInterface $handle  Handles it.
     * @return ResponseInterface  What $handle returned.
     */
    public static function withCurrentRequest(ServerRequestInterface $request, callable $handle): ResponseInterface
    {
        $previous      = self::$current;
        self::$current = $request;
        try {
            return $handle();
        } finally {
            self::$current = $previous;
        }
    }

    /**
     * Bind the resolved route: the controller and action to run and the
     * arguments captured from the URL.
     *
     * @param array<int|string, mixed> $actionArgs
     */
    public function __construct(
        FrontController $fc,
        string          $controller,
        string          $action,
        array           $actionArgs,
        Psr17Factory    $factory
    ) {
        $this->fc         = $fc;
        $this->controller = $controller;
        $this->action     = $action;
        $this->actionArgs = $actionArgs;
        $this->factory    = $factory;
    }

    /**
     * Log an unexpected error and build a 500 body: JSON when the client asked
     * for JSON, plain text otherwise; the message only in development.
     *
     * @return array{0: int, 1: string}
     */
    private function serverError(ServerRequestInterface $request, \Throwable $e): array
    {
        try {
            \Taphra\TaphraObject::getInstance()->log((string) $e, \Taphra\Logger::TYPE_ERROR);
        } catch (\Throwable) {
            // No logger outside a booted app: the 500 response still goes out.
        }
        $detail = \Taphra\Framework::mode('') === \Taphra\Framework::DEVELOPMENT ? $e->getMessage() : 'Internal Server Error';
        if (\Taphra\Request::isJsonContentType($request->getHeaderLine('Accept')) || str_contains($request->getHeaderLine('Accept'), 'application/json')) {
            return [500, (string) json_encode(['error' => true, 'message' => $detail, 'code' => 500])];
        }
        return [500, $detail];
    }

    /**
     * Execute the controller action and return a PSR-7 response. While the
     * action runs, currentRequest() returns $request.
     * The $handler parameter is intentionally unused — this is the terminal.
     *
     * @param ServerRequestInterface  $request  The request to answer.
     * @param RequestHandlerInterface $handler  Not called.
     * @return ResponseInterface
     */
    public function process(
        ServerRequestInterface  $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $statusCode = 200;
        $body       = '';

        $previous      = self::$current;
        self::$current = $request;
        ob_start();
        try {
            if ($this->controller === '' && $this->action === '') {
                throw new \Taphra\Exceptions\NotFoundException('Page Cannot be Found');
            }
            $this->fc->execute($this->controller, $this->action, $this->actionArgs);
            $body = ob_get_clean();
            // Pick up the status code set by RestController::json() / created() / etc.
            $phpStatusCode = http_response_code();
            if (is_int($phpStatusCode) && $phpStatusCode !== 200) {
                $statusCode = $phpStatusCode;
            }
        } catch (\Taphra\Exceptions\HttpException $e) {
            $body       = ob_get_clean();
            $statusCode = $e->getCode();
        } catch (TaphraException $e) {
            // Legacy: controller/action not found throws TaphraException
            $body       = ob_get_clean();
            $statusCode = 404;
            if (\Taphra\ErrorHandling::httpStatusFor($e) !== 404) {
                // Any other framework error is a server error: logged, 500.
                [$statusCode, $body] = $this->serverError($request, $e);
            }
        } catch (\Throwable $e) {
            ob_end_clean();
            if (\Taphra\ErrorHandling::httpStatusFor($e) === 404) {
                // Taphra\Db\RecordNotFoundException (findOrFail() and friends)
                $statusCode = 404;
                $body       = '';
            } else {
                [$statusCode, $body] = $this->serverError($request, $e);
            }
        } finally {
            self::$current = $previous;
        }

        $stream = $this->factory->createStream($body);

        // Propagate response headers set by the controller (e.g. Location, Content-Type).
        // Use RestController::flushPendingHeaders() — it works in both web and CLI SAPI.
        // Also drain headers_list() for headers emitted outside RestController (legacy code).
        $psrResponse = $this->factory->createResponse($statusCode)->withBody($stream);

        // The collector keeps one entry per header name, whatever its case
        // (RestController::emitHeader()), so the last value set wins.
        $pending = class_exists(\Taphra\RestController::class, false)
            ? \Taphra\RestController::flushPendingHeaders()
            : [];
        foreach ($pending as $name => $value) {
            $psrResponse = $psrResponse->withHeader((string) $name, $value);
        }

        // Also capture headers set via the native header() call (web SAPI only;
        // returns empty array in CLI/tests, which is fine since we have pending above).
        foreach (headers_list() as $raw) {
            $colonPos = strpos($raw, ':');
            if ($colonPos !== false) {
                $name  = trim(substr($raw, 0, $colonPos));
                $value = trim(substr($raw, $colonPos + 1));
                if (!$psrResponse->hasHeader($name)) {
                    $psrResponse = $psrResponse->withHeader($name, $value);
                }
            }
        }
        header_remove();
        return $psrResponse;
    }
}
