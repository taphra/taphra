<?php

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Taphra\Http\ClockworkMiddleware;

/** Stands in for Clockwork's storage: find() gives the stored profile or null. */
class ClockworkFixStorage
{
    public function __construct(private array $profiles) {}
    public function find(string $id): ?object
    {
        return $this->profiles[$id] ?? null;
    }
}

/** Stands in for \Clockwork\Clockwork, which the test image does not install. */
class ClockworkFixClockwork
{
    public function __construct(private ClockworkFixStorage $storage) {}
    public function getStorage(): ClockworkFixStorage
    {
        return $this->storage;
    }
}

/**
 * GET /__clockwork/<id> called toJson() on what the storage found, and the
 * storage finds null for an unknown id: a fatal error instead of a 404.
 */
class ClockworkMiddlewareFixTest extends TestCase
{
    private function middleware(array $profiles): ClockworkMiddleware
    {
        $mw = (new ReflectionClass(ClockworkMiddleware::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(ClockworkMiddleware::class, 'clockwork'))
            ->setValue($mw, new ClockworkFixClockwork(new ClockworkFixStorage($profiles)));
        return $mw;
    }

    private function noHandler(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new LogicException('The profile endpoint must not reach the app.');
            }
        };
    }

    public function testAnUnknownProfileIdGivesA404(): void
    {
        $response = $this->middleware([])->process(new ServerRequest('GET', '/__clockwork/no-such-id'), $this->noHandler());
        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('application/json', $response->getHeaderLine('Content-Type'));
        $this->assertIsArray(json_decode((string) $response->getBody(), true));
    }

    public function testAKnownProfileIdIsServed(): void
    {
        $profile = new class {
            public function toJson(): string { return '{"id":"abc"}'; }
        };
        $response = $this->middleware(['abc' => $profile])->process(new ServerRequest('GET', '/__clockwork/abc'), $this->noHandler());
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('{"id":"abc"}', (string) $response->getBody());
    }
}
