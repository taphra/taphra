<?php

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Taphra\Http\CorsMiddleware;

class CorsFixHandler implements RequestHandlerInterface
{
    public int $calls = 0;
    public function __construct(private array $headers = []) {}
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->calls++;
        return new Response(200, $this->headers + ['X-Handled' => 'yes']);
    }
}

/**
 * With a list of origins the CORS headers depend on the Origin header, but
 * responses had no Vary: Origin, so a shared cache could hand one origin's
 * answer to another. And every OPTIONS request got the 204 preflight, so an
 * action could never answer a plain OPTIONS.
 */
class CorsMiddlewareFixTest extends TestCase
{
    private function cors(): CorsMiddleware
    {
        return new CorsMiddleware(['origins' => ['https://app.example']]);
    }

    /** @return list<string> the names listed in the response's Vary header, lower-cased */
    private static function vary(ResponseInterface $response): array
    {
        return array_map(fn($v) => strtolower(trim($v)), explode(',', $response->getHeaderLine('Vary')));
    }

    public function testListedOriginsAddVaryOriginForAllowedAndRefusedOrigins(): void
    {
        $allowed = $this->cors()->process(new ServerRequest('GET', '/api', ['Origin' => 'https://app.example']), new CorsFixHandler());
        $this->assertSame('https://app.example', $allowed->getHeaderLine('Access-Control-Allow-Origin'));
        $this->assertContains('origin', self::vary($allowed));

        $refused = $this->cors()->process(new ServerRequest('GET', '/api', ['Origin' => 'https://evil.example']), new CorsFixHandler());
        $this->assertFalse($refused->hasHeader('Access-Control-Allow-Origin'));
        $this->assertContains('origin', self::vary($refused));
    }

    public function testVaryKeepsTheHandlersValuesAndIsNotRepeated(): void
    {
        $response = $this->cors()->process(
            new ServerRequest('GET', '/api', ['Origin' => 'https://app.example']),
            new CorsFixHandler(['Vary' => 'Accept-Encoding'])
        );
        $this->assertSame(['accept-encoding', 'origin'], self::vary($response));

        $again = $this->cors()->process(
            new ServerRequest('GET', '/api', ['Origin' => 'https://app.example']),
            new CorsFixHandler(['Vary' => 'Origin'])
        );
        $this->assertSame(['origin'], self::vary($again));
    }

    public function testTheWildcardDoesNotVaryOnOrigin(): void
    {
        $response = (new CorsMiddleware())->process(new ServerRequest('GET', '/api', ['Origin' => 'https://a.example']), new CorsFixHandler());
        $this->assertSame('*', $response->getHeaderLine('Access-Control-Allow-Origin'));
        $this->assertFalse($response->hasHeader('Vary'));
    }

    public function testOnlyARealPreflightIsAnsweredWith204(): void
    {
        $handler   = new CorsFixHandler();
        $preflight = $this->cors()->process(
            new ServerRequest('OPTIONS', '/api', ['Origin' => 'https://app.example', 'Access-Control-Request-Method' => 'POST']),
            $handler
        );
        $this->assertSame(204, $preflight->getStatusCode());
        $this->assertSame(0, $handler->calls);
        $this->assertSame('https://app.example', $preflight->getHeaderLine('Access-Control-Allow-Origin'));

        $plain = $this->cors()->process(new ServerRequest('OPTIONS', '/api', ['Origin' => 'https://app.example']), $handler);
        $this->assertSame(1, $handler->calls, 'a plain OPTIONS reaches the action');
        $this->assertSame(200, $plain->getStatusCode());
        $this->assertSame('yes', $plain->getHeaderLine('X-Handled'));
        $this->assertSame('https://app.example', $plain->getHeaderLine('Access-Control-Allow-Origin'));
    }
}
