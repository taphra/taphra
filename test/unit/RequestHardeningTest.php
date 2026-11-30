<?php

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Taphra\ApiResource;
use Taphra\Config;
use Taphra\DataStoreRow;
use Taphra\ErrorHandling;
use Taphra\Http\JsonBodyMiddleware;
use Taphra\Http\SecurityHeadersMiddleware;
use Taphra\Logger;
use Taphra\Request;
use Taphra\RequestState;

class RequestHardeningCsrfController extends \Taphra\Controller
{
    protected $autoVerifyCsrf = true;
}

class RequestHardeningUserResource extends ApiResource
{
    public function transform(array $row): array
    {
        return ['id' => $row['id'], 'name' => $row['name']];
    }
}

/**
 * CSRF verbs (H2), worker reset (H5), modes and debug page secrets (M1),
 * session cookies (M2), client IP (M4), security headers (L1), url() (L3),
 * JSON content types (L4), error statuses (L5), ApiResource rows, logging.
 */
#[Group('unit')]
class RequestHardeningTest extends TestCase
{
    private array $server;
    private mixed $mode;

    protected function setUp(): void
    {
        $this->server = $_SERVER;
        $this->mode   = $GLOBALS['APP_MODE'] ?? null;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        $GLOBALS['APP_MODE'] = $this->mode;
        Config::set('app.trusted_proxies', []);
        Config::set('app.base_url', '');
        Config::set('app.logging.level', '');
    }

    // ── H2: CSRF on every unsafe method ───────────────────────────────────────

    public function testCsrfIsCheckedForEveryMethodButTheSafeOnes(): void
    {
        foreach (['POST', 'PUT', 'PATCH', 'DELETE', 'PURGE', 'LINK'] as $method) {
            $_SERVER['REQUEST_METHOD'] = $method;
            try {
                (new RequestHardeningCsrfController())->beforeAction();
                $this->fail("$method ran without a CSRF token");
            } catch (\Taphra\Exceptions\ForbiddenException $e) {
                $this->addToAssertionCount(1);
            }
        }
        foreach (['GET', 'HEAD', 'OPTIONS'] as $method) {
            $_SERVER['REQUEST_METHOD'] = $method;
            (new RequestHardeningCsrfController())->beforeAction();
            $this->addToAssertionCount(1);
        }
    }

    // ── L4: JSON content types ────────────────────────────────────────────────

    public function testJsonContentTypeIsMatchedExactly(): void
    {
        $this->assertTrue(Request::isJsonContentType('application/json'));
        $this->assertTrue(Request::isJsonContentType('Application/JSON; charset=utf-8'));
        $this->assertTrue(Request::isJsonContentType('application/problem+json'));
        $this->assertFalse(Request::isJsonContentType('text/plain; x=application/json'));
        $this->assertFalse(Request::isJsonContentType('text/plain'));
        $this->assertFalse(Request::isJsonContentType(''));
    }

    public function testJsonBodyMiddlewareIgnoresAJsonNameInsideAnotherType(): void
    {
        $factory = new Psr17Factory();
        $request = (new ServerRequest('POST', '/x', ['Content-Type' => 'text/plain; a=application/json']))
            ->withBody($factory->createStream('{"role":"admin"}'));
        $seen = null;
        (new JsonBodyMiddleware())->process($request, new class ($seen) implements RequestHandlerInterface {
            public function __construct(private mixed &$seen) {}
            public function handle(ServerRequestInterface $r): ResponseInterface { $this->seen = $r->getParsedBody(); return (new Psr17Factory())->createResponse(); }
        });

        $this->assertNull($seen);
    }

    // ── H5: per-request reset for workers ─────────────────────────────────────

    public function testWorkerResetForgetsTheLastRequestsJwtUser(): void
    {
        $ref    = new ReflectionClass(\Taphra\Auth\JwtAuth::class);
        $driver = $ref->newInstanceWithoutConstructor(); // firebase/php-jwt is optional
        $ref->getProperty('currentUser')->setValue($driver, ['id' => 1, 'role' => 'admin']);
        $ref->getProperty('resolved')->setValue($driver, true);
        \Taphra\Auth::setDriver($driver);
        \Taphra\Http\ErrorBag::setCurrent(new \Taphra\Http\ErrorBag(['email' => ['bad']]));
        $nonce = \Taphra\Security::nonce();

        RequestState::reset();

        $this->assertNull($ref->getProperty('currentUser')->getValue($driver));
        $this->assertFalse($ref->getProperty('resolved')->getValue($driver));
        $this->assertFalse(\Taphra\Http\ErrorBag::getCurrent()->has('email'));
        $this->assertNotSame($nonce, \Taphra\Security::nonce());
        \Taphra\Auth::setDriver(new \Taphra\Auth\SessionAuth());
    }

    /**
     * Final review: session_write_close() keeps session_id(), so in a worker
     * the next visitor's session_start() (no cookie) opened the previous
     * visitor's session: Auth::check() was true for an anonymous request.
     */
    #[RunInSeparateProcess]
    public function testWorkerResetStartsTheNextVisitorWithoutTheLastSessionId(): void
    {
        $dir = sys_get_temp_dir() . '/tphr-sess-' . bin2hex(random_bytes(4));
        mkdir($dir);
        ini_set('session.save_path', $dir);
        try {
            $_COOKIE = [];
            \Taphra\Auth::login(['id' => 1, 'name' => 'alice-admin']);
            $alice = session_id();
            $this->assertNotSame('', $alice);

            RequestState::reset();
            $_COOKIE = [];   // the next request: a new visitor, no cookie

            $this->assertFalse(\Taphra\Auth::check());
            $this->assertNull(\Taphra\Auth::user('name'));
            $this->assertNotSame($alice, session_id());
        } finally {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            array_map('unlink', glob($dir . '/*') ?: []);
            rmdir($dir);
        }
    }

    public function testWorkerResetDropsRequestListenersAndTheRequestsLocale(): void
    {
        // A request's Event::on() listener ran again in every later request,
        // and the locale LocaleMiddleware picked stayed for the next visitor.
        \Taphra\Event::flush();
        $boot = new ReflectionProperty(\Taphra\L10n::class, 'bootLocale');
        $boot->setValue(null, null);
        $locale = \Taphra\L10n::locale();
        \Taphra\Event::on('app.booted-listener', static fn () => null);
        RequestState::reset();   // first request: boot state recorded

        \Taphra\Event::on('request.listener', static fn () => null);
        \Taphra\L10n::setLocale($locale === 'fr' ? 'de' : 'fr');
        RequestState::reset();   // next request

        try {
            $this->assertSame(['app.booted-listener'], \Taphra\Event::registered());
            $this->assertSame($locale, \Taphra\L10n::locale());
        } finally {
            \Taphra\Event::flush();
            \Taphra\L10n::setLocale($locale);
            $boot->setValue(null, null);
        }
    }

    public function testRememberMeCookieIsSecureBehindATrustedHttpsProxy(): void
    {
        // It read only $_SERVER['HTTPS'], so behind a TLS-terminating proxy the
        // remember-me cookie went out without the Secure flag.
        $options = new ReflectionMethod(\Taphra\Auth\SessionAuth::class, 'cookieOptions');
        $auth    = new \Taphra\Auth\SessionAuth();
        $server  = $_SERVER;
        $proxies = \Taphra\Config::get('app.trusted_proxies', []);
        try {
            unset($_SERVER['HTTPS']);
            $_SERVER['SERVER_PORT']            = '80';
            $_SERVER['REMOTE_ADDR']            = '10.0.0.2';
            $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';

            \Taphra\Config::set('app.trusted_proxies', []);
            $this->assertFalse($options->invoke($auth, 0)['secure'], 'an untrusted header is ignored');

            \Taphra\Config::set('app.trusted_proxies', ['10.0.0.0/8']);
            $this->assertTrue($options->invoke($auth, 0)['secure']);
        } finally {
            $_SERVER = $server;
            \Taphra\Config::set('app.trusted_proxies', $proxies);
        }
    }

    // ── M1: modes and the debug page ──────────────────────────────────────────

    public function testUnknownOrMissingAppEnvMeansProduction(): void
    {
        $this->assertSame(TPHR_DEVELOPMENT, modeFromEnvironment('dev', false));
        $this->assertSame(TPHR_DEVELOPMENT, modeFromEnvironment('Development', false));
        $this->assertSame(TPHR_STAGING, modeFromEnvironment('staging', false));
        $this->assertSame(TPHR_STAGING, modeFromEnvironment('stg', false));
        $this->assertSame(TPHR_PRODUCTION, modeFromEnvironment('production', false));
        $this->assertSame(TPHR_PRODUCTION, modeFromEnvironment('prod', false));
        $this->assertSame(TPHR_PRODUCTION, modeFromEnvironment(false, false));
        $this->assertSame(TPHR_PRODUCTION, modeFromEnvironment('', false));
        $this->assertSame(TPHR_PRODUCTION, modeFromEnvironment('qa-box', false));
        $this->assertSame(TPHR_PRODUCTION, modeFromEnvironment('dev', '1'), 'IS_PRODUCTION wins');
    }

    public function testDebugPageHidesSecrets(): void
    {
        $_SERVER['DB_PASSWORD'] = 'hunter2';
        $_SERVER['APP_KEY']     = 'base64:abc';
        $_SERVER['PATH']        = '/usr/bin';
        $handler = new \Whoops\Handler\PrettyPageHandler();

        \Taphra\PrettyErrorsHandler::hideSecrets($handler);
        $hidden = (new ReflectionProperty($handler, 'blacklist'))->getValue($handler);

        $this->assertContains('DB_PASSWORD', $hidden['_SERVER']);
        $this->assertContains('APP_KEY', $hidden['_SERVER']);
        $this->assertNotContains('PATH', $hidden['_SERVER']);

        $masked = \Taphra\Http\WhoopsMiddleware::maskSecrets(['email' => ['smtp' => ['password' => 'x', 'host' => 'h']], 'hash_salt' => 's']);
        $this->assertSame(['email' => ['smtp' => ['password' => '***', 'host' => 'h']], 'hash_salt' => '***'], $masked);
    }

    // ── M4: client IP ─────────────────────────────────────────────────────────

    public function testClientIpIgnoresForwardedHeadersWithoutTrustedProxies(): void
    {
        $_SERVER['REMOTE_ADDR']          = '203.0.113.9';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4';
        $_SERVER['HTTP_CLIENT_IP']       = '5.6.7.8';

        $this->assertSame('203.0.113.9', Request::clientIP());
    }

    public function testClientIpBehindATrustedProxy(): void
    {
        Config::set('app.trusted_proxies', ['10.0.0.0/8', '2001:db8::/32']);
        $_SERVER['REMOTE_ADDR']          = '10.1.2.3';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '6.6.6.6, 198.51.100.7, 10.9.9.9';

        // The last address that is not a trusted proxy: 6.6.6.6 was sent by the client.
        $this->assertSame('198.51.100.7', Request::clientIP());

        $_SERVER['REMOTE_ADDR'] = '192.0.2.1'; // not a trusted proxy
        $this->assertSame('192.0.2.1', Request::clientIP());

        $this->assertTrue(Request::ipInRanges('2001:db8::1', ['2001:db8::/32']));
        $this->assertFalse(Request::ipInRanges('2001:db9::1', ['2001:db8::/32']));
    }

    // ── L1: security headers ──────────────────────────────────────────────────

    public function testSecurityHeadersTurnTheXssFilterOffAndAddHstsOnHttps(): void
    {
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $r): ResponseInterface { return (new Psr17Factory())->createResponse(); }
        };
        $mw = new SecurityHeadersMiddleware();

        $plain = $mw->process(new ServerRequest('GET', '/', [], null, '1.1', []), $handler);
        $this->assertSame('0', $plain->getHeaderLine('X-XSS-Protection'));
        $this->assertFalse($plain->hasHeader('Strict-Transport-Security'));

        $https = $mw->process(new ServerRequest('GET', '/', [], null, '1.1', ['HTTPS' => 'on']), $handler);
        $this->assertSame(SecurityHeadersMiddleware::HSTS, $https->getHeaderLine('Strict-Transport-Security'));
    }

    // ── L3: url() ─────────────────────────────────────────────────────────────

    public function testUrlNeedsBaseUrlInProduction(): void
    {
        $_SERVER['HTTP_HOST'] = 'evil.example';
        $GLOBALS['APP_MODE']  = TPHR_PRODUCTION;
        try {
            url('/reset/abc');
            $this->fail('url() trusted the Host header in production');
        } catch (\Taphra\Exceptions\ConfigurationException $e) {
            $this->addToAssertionCount(1);
        }

        Config::set('app.base_url', 'https://app.example');
        $this->assertSame('https://app.example/reset/abc', url('/reset/abc'));
    }

    // ── L5: statuses for uncaught errors ──────────────────────────────────────

    public function testUncaughtErrorStatuses(): void
    {
        $this->assertSame(404, ErrorHandling::httpStatusFor(new \Taphra\Db\RecordNotFoundException('no row')));
        $this->assertSame(404, ErrorHandling::httpStatusFor(new \Taphra\TaphraException("Missing controller class 'X' for route 'X'.")));
        $this->assertSame(405, ErrorHandling::httpStatusFor(new \Taphra\Exceptions\MethodNotAllowedException(['POST'])));
        $this->assertSame(403, ErrorHandling::httpStatusFor(new \Taphra\Exceptions\ForbiddenException()));
        $this->assertSame(500, ErrorHandling::httpStatusFor(new \RuntimeException('boom')));
    }

    // ── ApiResource and DataStoreRow ──────────────────────────────────────────

    public function testApiResourceReadsDataStoreRowsThroughToArray(): void
    {
        $row = new DataStoreRow(['id' => 7, 'name' => 'Ana', 'password' => 'hash'], [], 'UserDataStore', ['id' => 7]);

        $this->assertSame([['id' => 7, 'name' => 'Ana']], RequestHardeningUserResource::collection([$row]));
        $this->assertSame(['id' => 7, 'name' => 'Ana'], RequestHardeningUserResource::make($row)->toArray());
    }

    // ── Logging ───────────────────────────────────────────────────────────────

    public function testProductionDoesNotWriteActionStartAndFinishLines(): void
    {
        $GLOBALS['APP_MODE'] = TPHR_PRODUCTION;
        $this->assertFalse(Logger::shouldLog(Logger::TYPE_MESSAGE));
        $this->assertTrue(Logger::shouldLog(Logger::TYPE_WARNING));
        $this->assertTrue(Logger::shouldLog((string) E_WARNING));

        $GLOBALS['APP_MODE'] = TPHR_DEVELOPMENT;
        $this->assertTrue(Logger::shouldLog(Logger::TYPE_DEBUG));

        Config::set('app.logging.level', 'error');
        $this->assertFalse(Logger::shouldLog(Logger::TYPE_WARNING));
    }

    // ── M2: session cookies ───────────────────────────────────────────────────

    #[RunInSeparateProcess]
    public function testSessionCookiesAreHttpOnlyLaxAndStrict(): void
    {
        $_SERVER['HTTPS'] = 'on';
        \Taphra\Session::applyCookieSettings();
        $params = session_get_cookie_params();

        $this->assertTrue($params['httponly']);
        $this->assertSame('Lax', $params['samesite']);
        $this->assertTrue($params['secure']);
        $this->assertSame('1', ini_get('session.use_strict_mode'));
        $this->assertSame('1', ini_get('session.use_only_cookies'));
    }
}
