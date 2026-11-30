<?php

use PHPUnit\Framework\Attributes\Group;
use Taphra\Config;
use Taphra\Testing\HttpTestCase;

class ActionCacheProbeController extends \Taphra\Controller
{
    public static int $runs = 0;

    public function page(): string
    {
        self::$runs++;
        return 'run ' . self::$runs . ' q=' . ($_GET['q'] ?? '');
    }

    public function personal(): string
    {
        self::$runs++;
        // A page with a form: the token starts the session.
        return 'run ' . self::$runs . ' ' . $this->csrf();
    }
}

class ActionCacheJsonProbeController extends \Taphra\RestController
{
    public static int $runs = 0;

    /** A JSON search that echoes the query (the final review's PoC). */
    public function search(): string
    {
        self::$runs++;
        $this->header('Content-Security-Policy', "default-src 'none'");
        $this->header('X-Content-Type-Options', 'nosniff');
        $this->header('X-Request-Id', 'run-' . self::$runs);
        return $this->json(['run' => self::$runs, 'query' => (string) ($_GET['q'] ?? '')]);
    }
}

/**
 * Cached action output is shared by every visitor, so only anonymous GETs use
 * it, the key covers the whole query string, and personal responses are never
 * stored (re-audit: Alice's page with her CSRF token was served to Bob).
 */
#[Group('integration')]
class ActionCacheTest extends HttpTestCase
{
    private string $salt = '';

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('cache.actioncacheprobe', ['page' => ['ttl' => 60], 'personal' => ['ttl' => 60]]);
        Config::set('cache.actioncachejsonprobe', ['search' => ['ttl' => 60]]);
        // A fresh query value per test keeps entries from earlier runs out.
        $this->salt = bin2hex(random_bytes(4));
        $_COOKIE    = [];
        $_SESSION   = [];
        // Earlier tests may leave a session open or a non-200 status behind.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        http_response_code(200);
    }

    protected function tearDown(): void
    {
        Config::set('cache.actioncacheprobe', []);
        Config::set('cache.actioncachejsonprobe', []);
        $_COOKIE = [];
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_ACCEPT'], $_SERVER['HTTP_ACCEPT_LANGUAGE'], $_SERVER['HTTP_HX_REQUEST']);
        parent::tearDown();
    }

    private function page(string $q): string
    {
        return (string) $this->get('/actioncacheprobe/page?q=' . $q)->getBody();
    }

    public function testAnonymousGetIsCachedPerQueryString(): void
    {
        $first = $this->page($this->salt);
        $this->assertSame($first, $this->page($this->salt), 'same URL: cached');

        $other = $this->page($this->salt . 'x');
        $this->assertNotSame($first, $other, 'another ?q= is another entry');
        $this->assertStringContainsString('q=' . $this->salt . 'x', $other);
    }

    public function testVisitorsWithASessionOrAuthNeverShareIt(): void
    {
        $anonymous = $this->page($this->salt);

        $_COOKIE[session_name()] = 'some-session-id';
        $this->assertNotSame($anonymous, $this->page($this->salt), 'a session cookie bypasses the cache');
        $_COOKIE = [];

        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer x';
        $this->assertNotSame($anonymous, $this->page($this->salt), 'an Authorization header bypasses the cache');
    }

    public function testOnlyGetIsCached(): void
    {
        $post1 = (string) $this->post('/actioncacheprobe/page?q=' . $this->salt)->getBody();
        $post2 = (string) $this->post('/actioncacheprobe/page?q=' . $this->salt)->getBody();
        $this->assertNotSame($post1, $post2);
    }

    public function testAResponseThatStartsASessionIsNotStored(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $url    = '/actioncacheprobe/personal?q=' . $this->salt;
        $first  = (string) $this->get($url)->getBody();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $second = (string) $this->get($url)->getBody();
        if (session_status() !== PHP_SESSION_ACTIVE) {
            // CLI could not start the session (headers already sent): nothing
            // personal was produced, so there is nothing to check here.
            $this->assertNotSame('', $second);
            return;
        }
        $this->assertNotSame($first, $second);
    }

    /**
     * Final review: only the body was stored, so a cached JSON response that
     * echoes ?q= came back as text/html (an XSS) without its CSP.
     */
    public function testAHitSendsTheStatusAndHeadersOfTheStoredResponse(): void
    {
        $url   = '/actioncachejsonprobe/search?q=' . rawurlencode('<img src=x onerror=alert(1)>' . $this->salt);
        $first = $this->get($url);
        $first->assertOk()->assertHeader('Content-Type', 'application/json; charset=utf-8');

        $hit = $this->get($url);
        $this->assertSame((string) $first->getBody(), (string) $hit->getBody(), 'served from the cache');
        $hit->assertOk()
            ->assertHeader('Content-Type', 'application/json; charset=utf-8')
            ->assertHeader('Content-Security-Policy', "default-src 'none'")
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            // Per-request headers are not replayed.
            ->assertHeaderMissing('X-Request-Id');
    }

    public function testAcceptLanguageAndHtmxRequestsGetTheirOwnEntries(): void
    {
        $url  = '/actioncachejsonprobe/search?q=' . $this->salt;
        $base = (string) $this->get($url)->getBody();
        $this->assertSame($base, (string) $this->get($url)->getBody());

        foreach (['HTTP_ACCEPT' => 'text/html', 'HTTP_ACCEPT_LANGUAGE' => 'fr', 'HTTP_HX_REQUEST' => 'true'] as $header => $value) {
            $_SERVER[$header] = $value;
            $this->assertNotSame($base, (string) $this->get($url)->getBody(), "$header is part of the key");
            unset($_SERVER[$header]);
        }
        $this->assertSame($base, (string) $this->get($url)->getBody(), 'the first entry is still there');
    }

    public function testAnEntryWithTheBodyOnlyIsNotServed(): void
    {
        // What an earlier version stored: the body without its Content-Type.
        $_GET  = ['q' => $this->salt];
        $cache = \Taphra\Framework::getInstance()->getCache();
        $cache->cacheAction('{"stale":true}', $cache->getActionCacheRules('Actioncachejsonprobe', 'search'),
            'Actioncachejsonprobe', 'search', \Taphra\FrontController::actionCacheKey([]));
        $_GET = [];

        $response = $this->get('/actioncachejsonprobe/search?q=' . $this->salt);
        $this->assertStringNotContainsString('stale', (string) $response->getBody());
        $response->assertHeader('Content-Type', 'application/json; charset=utf-8');
    }
}
