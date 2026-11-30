<?php

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Taphra\Auth\JwtMiddleware;
use Taphra\Http\AuthMiddleware;
use Taphra\Http\RoutePath;

/**
 * The path a request is checked on is the path it is dispatched on (C2), and
 * path checks match whole segments.
 */
#[Group('unit')]
class RequestPathSecurityTest extends TestCase
{
    private function request(string $uri, array $query = [], array $server = []): ServerRequestInterface
    {
        return (new ServerRequest('GET', $uri, [], null, '1.1', $server + ['SCRIPT_NAME' => '/index.php']))
            ->withQueryParams($query);
    }

    /** A handler that records the request it got and answers 200. */
    private function recorder(?ServerRequestInterface &$seen): RequestHandlerInterface
    {
        return new class ($seen) implements RequestHandlerInterface {
            public function __construct(private ?ServerRequestInterface &$seen) {}
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->seen = $request;
                return (new Psr17Factory())->createResponse(200);
            }
        };
    }

    // ── RoutePath ─────────────────────────────────────────────────────────────

    public function testTheRouteComesFromTheRequestUriNotFromAClientUu(): void
    {
        $this->assertSame('login', RoutePath::resolve('/login?__Uu__=admin/users/delete/5', '/index.php', 'admin/users/delete/5'));
        $this->assertSame('users/5', RoutePath::resolve('/users/5', '/index.php', 'users/5'));
    }

    public function testUuIsUsedOnlyWhenTheUriNamesNoRoute(): void
    {
        $this->assertSame('users/5', RoutePath::resolve('/index.php?__Uu__=users/5', '/index.php', 'users/5'));
        $this->assertSame('users/5', RoutePath::resolve('/', '/index.php', 'users/5'));
        $this->assertSame('users/5', RoutePath::resolve(null, '', 'users/5'), 'CLI: no request URI');
        $this->assertSame('', RoutePath::resolve('/', '/index.php', null));
    }

    public function testBaseFolderFrontScriptAndOddSegmentsAreResolved(): void
    {
        $this->assertSame('posts/7', RoutePath::resolve('/blog/posts/7', '/blog/index.php', null));
        $this->assertSame('posts/7', RoutePath::resolve('/blog/index.php/posts/7', '/blog/index.php', null));
        $this->assertSame('admin/users', RoutePath::resolve('/login/../admin//users/', '/index.php', null));
        $this->assertSame('admin/users', RoutePath::resolve('/admin%2Fusers', '/index.php', null));
        $this->assertSame('a/b', RoutePath::resolve('/a%5Cb', '/index.php', null), 'a backslash never reaches a class name');
    }

    public function testIsUnderMatchesWholeSegments(): void
    {
        $this->assertTrue(RoutePath::isUnder('login', '/login'));
        $this->assertTrue(RoutePath::isUnder('login/reset', '/login'));
        $this->assertTrue(RoutePath::isUnder('login', 'login/'));
        $this->assertFalse(RoutePath::isUnder('loginanything', '/login'));
        $this->assertFalse(RoutePath::isUnder('admin/login', '/login'));
        $this->assertTrue(RoutePath::isUnder('anything', '/'));
    }

    // ── AuthMiddleware ────────────────────────────────────────────────────────

    public function testAClientUuCannotRideOnAPublicPath(): void
    {
        // GET /login?__Uu__=admin/users/delete/5: the check lets /login through,
        // and /login (not the admin action) is what gets dispatched.
        $seen     = null;
        $response = (new AuthMiddleware(['/login']))->process(
            $this->request('/login?__Uu__=admin/users/delete/5', ['__Uu__' => 'admin/users/delete/5']),
            $this->recorder($seen)
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('login', RoutePath::fromRequest($seen));
    }

    public function testPublicPathsMatchWholeSegments(): void
    {
        $seen = null;
        $mw   = new AuthMiddleware(['/login']);

        $this->assertSame(401, $mw->process($this->request('/loginanything'), $this->recorder($seen))->getStatusCode());
        $this->assertSame(401, $mw->process($this->request('/', ['__Uu__' => 'admin/users']), $this->recorder($seen))->getStatusCode());
        $this->assertSame(200, $mw->process($this->request('/login/reset'), $this->recorder($seen))->getStatusCode());
    }

    public function testJwtExclusionsMatchWholeSegmentsOfTheDispatchedPath(): void
    {
        $seen = null;
        $mw   = new JwtMiddleware(str_repeat('k', 32), ['/api/auth']);

        $this->assertSame(200, $mw->process($this->request('/api/auth/login'), $this->recorder($seen))->getStatusCode());
        $this->assertSame(401, $mw->process($this->request('/api/authx'), $this->recorder($seen))->getStatusCode());
        $this->assertSame(401, $mw->process(
            $this->request('/api/users', ['__Uu__' => 'api/auth/login']),
            $this->recorder($seen)
        )->getStatusCode(), 'a client __Uu__ naming an excluded path changes nothing');
    }

    public function testAClientSentJwtParameterIsNeverTakenForAVerifiedToken(): void
    {
        // ?_jwt[sub]=1 on an excluded path used to reach controllers that read
        // $_REQUEST['_jwt'], as if a token had been verified.
        $secret = str_repeat('k', 32);
        $mw     = new JwtMiddleware($secret, ['/api/auth']);
        $seen   = null;
        $_REQUEST['_jwt'] = ['sub' => 1];
        $_GET['_jwt']     = ['sub' => 1];
        try {
            $mw->process($this->request('/api/auth/login', ['_jwt' => ['sub' => 1]]), $this->recorder($seen));
            $this->assertArrayNotHasKey('_jwt', $_REQUEST);
            $this->assertArrayNotHasKey('_jwt', $_GET);
            $this->assertNull(JwtMiddleware::payload());

            $token = \Taphra\Auth\Jwt::encode(['sub' => 7], $secret);
            $mw->process($this->request('/api/users')->withHeader('Authorization', 'Bearer ' . $token), $this->recorder($seen));
            $this->assertSame(7, JwtMiddleware::payload()['sub'] ?? null);
            $this->assertSame(7, $seen->getAttribute('jwt_payload')['sub'] ?? null);
        } finally {
            JwtMiddleware::reset();
            unset($_REQUEST['_jwt'], $_GET['_jwt']);
        }
    }
}
