<?php

use PHPUnit\Framework\Attributes\Group;
use Taphra\Request;
use Taphra\Router;
use Taphra\Testing\HttpTestCase;

/** Answers with what the action saw of the request body. */
class RawBodyProbeController extends \Taphra\RestController
{
    public const SECRET = 'raw-body-probe-secret';

    public function inspect(): string
    {
        return $this->json([
            'body' => Request::rawBody(),
            'post' => $_POST,
            'type' => $_SERVER['CONTENT_TYPE'] ?? null,
        ]);
    }

    /** A webhook that checks an HMAC signature of the raw body. */
    public function hook(): string
    {
        $expected = hash_hmac('sha256', Request::rawBody(), self::SECRET);
        if (!hash_equals($expected, (string) Request::server('HTTP_X_SIGNATURE', ''))) {
            return $this->apiError(401, 'Bad signature');
        }
        return $this->json(['received' => json_decode(Request::rawBody(), true)['event'] ?? null]);
    }
}

/**
 * HttpTestCase sends a raw body with its Content-Type (#20): postRaw() and
 * sendRaw() put the bytes in the PSR-7 request, the pipeline handles them as
 * on a server, and Request::rawBody() reads them in the action.
 */
#[Group('integration')]
class HttpTestCaseRawBodyTest extends HttpTestCase
{
    public static function setUpBeforeClass(): void
    {
        $router = Router::getInstance();
        $router->addRoute('POST', '/raw-probe', 'rawbodyprobe/inspect');
        $router->addRoute('PUT', '/raw-probe', 'rawbodyprobe/inspect');
        $router->addRoute('POST', '/raw-hook', 'rawbodyprobe/hook');
    }

    public function testAJsonListReachesTheAction(): void
    {
        $this->postRaw('/raw-probe', '[1,2,3]', 'application/json')
            ->assertOk()
            ->assertJsonEquals(['body' => '[1,2,3]', 'post' => [1, 2, 3], 'type' => 'application/json']);
    }

    public function testMalformedJsonReachesTheActionAsSent(): void
    {
        $this->postRaw('/raw-probe', '{not json', 'application/json')
            ->assertOk()
            ->assertJsonEquals(['body' => '{not json', 'post' => [], 'type' => 'application/json']);
    }

    public function testAnyContentTypeAndMethod(): void
    {
        $this->sendRaw('PUT', '/raw-probe', '<feed><entry/></feed>', 'application/xml; charset=utf-8', ['Content-Type' => 'text/plain'])
            ->assertOk()
            ->assertJsonEquals(['body' => '<feed><entry/></feed>', 'post' => [], 'type' => 'application/xml; charset=utf-8']);
        $this->assertArrayNotHasKey('CONTENT_TYPE', $_SERVER, 'restored after the request');
    }

    public function testAFormBodyFillsPostAsPhpDoes(): void
    {
        $this->postRaw('/raw-probe', 'a=1&b%5B%5D=x', 'application/x-www-form-urlencoded')
            ->assertOk()
            ->assertJsonPath('post', ['a' => '1', 'b' => ['x']])
            ->assertJsonPath('body', 'a=1&b%5B%5D=x');
    }

    public function testASignedWebhook(): void
    {
        $payload   = '{"event":"invoice.paid","id":"evt_1"}';
        $signature = hash_hmac('sha256', $payload, RawBodyProbeController::SECRET);

        $this->postRaw('/raw-hook', $payload, 'application/json', ['X-Signature' => $signature])
            ->assertOk()
            ->assertJsonEquals(['received' => 'invoice.paid']);
        $this->postRaw('/raw-hook', $payload . ' ', 'application/json', ['X-Signature' => $signature])
            ->assertUnauthorized();
    }

    public function testTheBodyGoesThroughTheMiddleware(): void
    {
        $seen = null;
        $this->withMiddleware(new class ($seen) implements \Psr\Http\Server\MiddlewareInterface {
            public function __construct(private mixed &$seen) {}
            public function process(\Psr\Http\Message\ServerRequestInterface $request, \Psr\Http\Server\RequestHandlerInterface $handler): \Psr\Http\Message\ResponseInterface
            {
                $this->seen = [(string) $request->getBody(), $request->getHeaderLine('Content-Type')];
                return $handler->handle($request);
            }
        });
        $this->postRaw('/raw-probe', 'plain text', 'text/plain')->assertOk()->assertJsonPath('body', 'plain text');
        $this->assertSame(['plain text', 'text/plain'], $seen);
    }

    public function testOutsideARequestTheBodyIsPhpInput(): void
    {
        $this->assertSame('', Request::rawBody(), 'php://input is empty on the command line');
    }
}
