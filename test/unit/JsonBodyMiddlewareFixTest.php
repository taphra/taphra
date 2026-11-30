<?php

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Taphra\Http\JsonBodyMiddleware;

class JsonBodyFixHandler implements RequestHandlerInterface
{
    public ?ServerRequestInterface $request = null;
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->request = $request;
        return new Response(200);
    }
}

/**
 * A JSON body that is a bare scalar (5, "text", true) reached withParsedBody(),
 * which only takes an array or an object: the client got a 500.
 */
class JsonBodyMiddlewareFixTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function scalarBodies(): array
    {
        return ['number' => ['5'], 'string' => ['"text"'], 'true' => ['true'], 'false' => ['false'], 'null' => ['null']];
    }

    #[DataProvider('scalarBodies')]
    public function testAScalarJsonBodyIsLeftUnparsed(string $body): void
    {
        $handler  = new JsonBodyFixHandler();
        $request  = new ServerRequest('POST', '/api/items', ['Content-Type' => 'application/json'], $body);
        $response = (new JsonBodyMiddleware())->process($request, $handler);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNull($handler->request->getParsedBody());
    }

    public function testAnObjectOrArrayBodyIsStillParsed(): void
    {
        foreach (['{"a":1}' => ['a' => 1], '[1,2]' => [1, 2]] as $body => $expected) {
            $handler = new JsonBodyFixHandler();
            (new JsonBodyMiddleware())->process(new ServerRequest('POST', '/api/items', ['Content-Type' => 'application/json'], (string) $body), $handler);
            $this->assertSame($expected, $handler->request->getParsedBody());
        }
    }
}
