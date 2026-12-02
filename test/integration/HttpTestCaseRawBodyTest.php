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

/** Route middleware that checks an HMAC signature of the raw body, as a webhook guard does. */
class RawBodySignatureMiddleware implements \Psr\Http\Server\MiddlewareInterface
{
    /** @var list<string> the bodies it read, in order */
    public static array $seen = [];

    public function process(\Psr\Http\Message\ServerRequestInterface $request, \Psr\Http\Server\RequestHandlerInterface $handler): \Psr\Http\Message\ResponseInterface
    {
        $body = Request::rawBody();
        self::$seen[] = $body;
        if (!hash_equals(hash_hmac('sha256', $body, RawBodyProbeController::SECRET), $request->getHeaderLine('X-Signature'))) {
            return new \Nyholm\Psr7\Response(401, [], 'bad signature');
        }
        return $handler->handle($request);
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
        $router->addRoute('POST', '/raw-signed', 'rawbodyprobe/inspect', '', [RawBodySignatureMiddleware::class]);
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

    public function testRouteMiddlewareReadsTheRawBody(): void
    {
        RawBodySignatureMiddleware::$seen = [];
        $sign = fn (string $body): array => ['X-Signature' => hash_hmac('sha256', $body, RawBodyProbeController::SECRET)];

        $this->postRaw('/raw-signed', 'first payload', 'text/plain', $sign('first payload'))
            ->assertOk()->assertJsonPath('body', 'first payload');
        // A second request: its own body, not the first one's.
        $this->postRaw('/raw-signed', '{"n":2}', 'application/json', $sign('{"n":2}'))
            ->assertOk()->assertJsonPath('body', '{"n":2}');
        // An empty body is signed as the empty string.
        $this->postRaw('/raw-signed', '', 'text/plain', $sign(''))->assertOk()->assertJsonPath('body', '');
        // A signature of another body is refused before the action.
        $this->postRaw('/raw-signed', 'tampered', 'text/plain', $sign('first payload'))
            ->assertUnauthorized()->assertBodyEquals('bad signature');

        $this->assertSame(['first payload', '{"n":2}', '', 'tampered'], RawBodySignatureMiddleware::$seen);
        $this->assertSame('', Request::rawBody(), 'no request is current after the requests');
    }

    public function testPipelineMiddlewareReadsTheRawBody(): void
    {
        $seen = [];
        $this->withMiddleware(new class ($seen) implements \Psr\Http\Server\MiddlewareInterface {
            public function __construct(private array &$seen) {}
            public function process(\Psr\Http\Message\ServerRequestInterface $request, \Psr\Http\Server\RequestHandlerInterface $handler): \Psr\Http\Message\ResponseInterface
            {
                $this->seen[] = Request::rawBody();
                return $handler->handle($request);
            }
        });
        $this->postRaw('/raw-probe', 'signed payload', 'text/plain')->assertOk()->assertJsonPath('body', 'signed payload');
        $this->postRaw('/raw-probe', 'second payload', 'text/plain')->assertOk()->assertJsonPath('body', 'second payload');
        $this->assertSame(['signed payload', 'second payload'], $seen);
    }

    public function testOutsideARequestTheBodyIsPhpInput(): void
    {
        $this->assertSame('', Request::rawBody(), 'php://input is empty on the command line');
    }
}
