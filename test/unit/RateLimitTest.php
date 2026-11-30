<?php

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Taphra\Cache\AbstractCacher;
use Taphra\Http\RateLimitMiddleware;
use Taphra\RateLimiter;

/**
 * A cacher that never expires anything (like FileCacher or Redis given a
 * TTL of 0): the limiter must end its windows by itself.
 */
class NeverExpiringTestCacher extends AbstractCacher
{
    public array $data = [];
    public array $ttls = [];

    public function __construct(mixed $config = '') {}

    public function write(mixed $key, mixed $value, mixed $ttl = 0): bool
    {
        $this->data[$key] = $value;
        $this->ttls[$key] = $ttl;
        return true;
    }

    public function read(mixed $key, bool &$found): mixed
    {
        $found = array_key_exists($key, $this->data);
        return $found ? $this->data[$key] : false;
    }

    public function delete(mixed $key): bool
    {
        unset($this->data[$key]);
        return true;
    }

    public function clear(mixed $app = ''): bool
    {
        $this->data = [];
        return true;
    }

    /** Move every stored window end into the past. */
    public function expireWindows(): void
    {
        foreach ($this->data as $k => $v) {
            if (is_array($v) && isset($v['reset'])) {
                $this->data[$k]['reset'] = time() - 1;
            }
        }
    }
}

class RateLimitTest extends TestCase
{
    private function handler(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200);
            }
        };
    }

    public function testMiddlewareWindowResetsAfterItEnds(): void
    {
        $cache = new NeverExpiringTestCacher();
        $mw    = new RateLimitMiddleware($cache, 3, 60);
        $req   = new ServerRequest('GET', '/', [], null, '1.1', ['REMOTE_ADDR' => '203.0.113.9']);

        $codes = [];
        for ($i = 0; $i < 4; $i++) {
            $codes[] = $mw->process($req, $this->handler())->getStatusCode();
        }
        $this->assertSame([200, 200, 200, 429], $codes);

        $cache->expireWindows();
        $this->assertSame(200, $mw->process($req, $this->handler())->getStatusCode());
    }

    public function testMiddlewareNeverWritesANoExpiryTtl(): void
    {
        $cache = new NeverExpiringTestCacher();
        $mw    = new RateLimitMiddleware($cache, 5, 30);
        $req   = new ServerRequest('GET', '/', [], null, '1.1', ['REMOTE_ADDR' => '203.0.113.10']);
        for ($i = 0; $i < 3; $i++) {
            $mw->process($req, $this->handler());
        }
        foreach ($cache->ttls as $ttl) {
            $this->assertGreaterThan(0, $ttl);
            $this->assertLessThanOrEqual(30, $ttl);
        }
    }

    public function testRetryAfterIsTheTimeLeftInTheWindow(): void
    {
        $cache = new NeverExpiringTestCacher();
        $mw    = new RateLimitMiddleware($cache, 1, 120);
        $req   = new ServerRequest('GET', '/', [], null, '1.1', ['REMOTE_ADDR' => '203.0.113.11']);
        $mw->process($req, $this->handler());
        $res = $mw->process($req, $this->handler());

        $this->assertSame(429, $res->getStatusCode());
        $retry = (int) $res->getHeaderLine('Retry-After');
        $this->assertGreaterThanOrEqual(1, $retry);
        $this->assertLessThanOrEqual(120, $retry);
    }

    public function testOldBareCountEntriesDoNotLockClientsOut(): void
    {
        $cache   = new NeverExpiringTestCacher();
        $limiter = RateLimiter::using($cache, 'api', 2, 60);
        // Earlier versions stored a bare count with no expiry.
        $cache->data['ratelimiter_api_' . md5('1.2.3.4')] = 999;

        $this->assertFalse($limiter->tooManyAttempts('1.2.3.4'));
        $this->assertSame(1, $limiter->hit('1.2.3.4'));
    }

    public function testLimiterCountsResetsAndReportsRemaining(): void
    {
        $cache   = new NeverExpiringTestCacher();
        $limiter = RateLimiter::using($cache, 'login', 2, 60);

        $this->assertSame(2, $limiter->remaining('k'));
        $this->assertSame(0, $limiter->availableIn('k'));
        $limiter->hit('k');
        $limiter->hit('k');
        $this->assertTrue($limiter->tooManyAttempts('k'));
        $this->assertSame(0, $limiter->remaining('k'));
        $this->assertGreaterThan(0, $limiter->availableIn('k'));

        $cache->expireWindows();
        $this->assertFalse($limiter->tooManyAttempts('k'));
        $this->assertSame(1, $limiter->hit('k'));

        $limiter->clear('k');
        $this->assertSame(2, $limiter->remaining('k'));
    }

    public function testFileCacherWindowEndsOnTime(): void
    {
        if (!defined('APP_FILECACHE_PATH')) {
            $this->markTestSkipped('No file cache path');
        }
        $limiter = RateLimiter::using(new \Taphra\Cache\FileCacher(), 'unit' . bin2hex(random_bytes(4)), 1, 1);
        $limiter->hit('x');
        $this->assertTrue($limiter->tooManyAttempts('x'));
        sleep(2);
        $this->assertFalse($limiter->tooManyAttempts('x'));
        $limiter->clear('x');
    }

    public function testMiddlewareCountsEachClientBehindATrustedProxy(): void
    {
        // Behind a proxy every request has the proxy's REMOTE_ADDR: all
        // clients used to share one limit.
        $saved = \Taphra\Config::get('app.trusted_proxies', []);
        \Taphra\Config::set('app.trusted_proxies', ['10.0.0.0/8']);
        try {
            $mw    = new RateLimitMiddleware(new NeverExpiringTestCacher(), 1, 60);
            $alice = new ServerRequest('GET', '/', [], null, '1.1', ['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_FOR' => '198.51.100.1']);
            $bob   = new ServerRequest('GET', '/', [], null, '1.1', ['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_FOR' => '198.51.100.2']);

            $this->assertSame(200, $mw->process($alice, $this->handler())->getStatusCode());
            $this->assertSame(200, $mw->process($bob, $this->handler())->getStatusCode(), 'Bob has his own limit');
            $this->assertSame(429, $mw->process($alice, $this->handler())->getStatusCode());
        } finally {
            \Taphra\Config::set('app.trusted_proxies', $saved);
        }

        // Without trusted proxies the header is ignored (a client cannot pick its key).
        $mw    = new RateLimitMiddleware(new NeverExpiringTestCacher(), 1, 60);
        $spoof = new ServerRequest('GET', '/', [], null, '1.1', ['REMOTE_ADDR' => '203.0.113.5', 'HTTP_X_FORWARDED_FOR' => '198.51.100.9']);
        $mw->process($spoof, $this->handler());
        $again = new ServerRequest('GET', '/', [], null, '1.1', ['REMOTE_ADDR' => '203.0.113.5', 'HTTP_X_FORWARDED_FOR' => '198.51.100.10']);
        $this->assertSame(429, $mw->process($again, $this->handler())->getStatusCode());
    }

    public function testMiddlewareAcceptsAKeyResolver(): void
    {
        $mw  = new RateLimitMiddleware(new NeverExpiringTestCacher(), 1, 60, fn (ServerRequestInterface $r): string => $r->getHeaderLine('X-Api-Key'));
        $one = new ServerRequest('GET', '/', ['X-Api-Key' => 'one'], null, '1.1', ['REMOTE_ADDR' => '203.0.113.6']);
        $two = new ServerRequest('GET', '/', ['X-Api-Key' => 'two'], null, '1.1', ['REMOTE_ADDR' => '203.0.113.6']);

        $this->assertSame(200, $mw->process($one, $this->handler())->getStatusCode());
        $this->assertSame(200, $mw->process($two, $this->handler())->getStatusCode());
        $this->assertSame(429, $mw->process($one, $this->handler())->getStatusCode());
    }

    public function testAttemptCountsAndChecksInOneStep(): void
    {
        $limiter = RateLimiter::using(new NeverExpiringTestCacher(), 'att', 2, 60);
        $this->assertTrue($limiter->attempt('k'));
        $this->assertTrue($limiter->attempt('k'));
        $this->assertFalse($limiter->attempt('k'));
        $limiter->clear('k');
        $this->assertTrue($limiter->attempt('k'));
    }

    /**
     * Final review: the login and message limits of api-starter, ai-chat and
     * the make:auth controllers checked tooManyAttempts() and counted with
     * hit() later, so parallel requests all passed the check (30 of 30 with
     * a limit of 5 in the race proof). They use attempt(), which counts and
     * checks in one step. (check-api-starter.sh sends parallel logins too.)
     */
    public function testShippedLoginAndMessageLimitsCountAndCheckInOneStep(): void
    {
        $root  = dirname(__DIR__, 2);
        $files = array_merge(
            glob($root . '/templates/*/app/Controllers/*.php') ?: [],
            [$root . '/taphra/src/Console/Commands/MakeAuthCommand.php']
        );
        $users = 0;
        foreach ($files as $file) {
            $src = (string) file_get_contents($file);
            if (!str_contains($src, 'RateLimiter')) {
                continue;
            }
            $users++;
            $name = substr($file, strlen($root) + 1);
            $this->assertStringNotContainsString('tooManyAttempts(', $src, "$name checks before it counts");
            $this->assertDoesNotMatchRegularExpression('~->hit\(~', $src, "$name counts after the check");
            $this->assertStringContainsString('->attempt(', $src, $name);
        }
        $this->assertGreaterThanOrEqual(3, $users, 'api-starter, ai-chat and make:auth');
    }
}
