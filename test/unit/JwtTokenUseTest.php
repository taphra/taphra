<?php

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Taphra\Auth\Jwt;
use Taphra\Auth\JwtMiddleware;

/**
 * Access checks take access tokens only: a refresh token (token_use
 * "refresh", or "_type": "refresh" from controllers make:auth wrote before
 * the token_use claim) is good for the refresh endpoint and nothing else.
 */
#[Group('unit')]
class JwtTokenUseTest extends TestCase
{
    private const SECRET = 'a-secret-of-at-least-thirty-two-bytes!';

    protected function tearDown(): void
    {
        JwtMiddleware::reset();
    }

    private function answer(string $token): int
    {
        $request = (new ServerRequest('GET', '/api/users', ['Authorization' => 'Bearer ' . $token], null, '1.1', ['SCRIPT_NAME' => '/index.php']));
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return (new Psr17Factory())->createResponse(200);
            }
        };
        return (new JwtMiddleware(self::SECRET, ['/api/auth']))->process($request, $handler)->getStatusCode();
    }

    public function testTheMiddlewareRefusesRefreshTokens(): void
    {
        $this->assertSame(401, $this->answer(Jwt::encode(['sub' => 7, 'token_use' => 'refresh'], self::SECRET)));
        $this->assertNull(JwtMiddleware::payload());
        $this->assertSame(401, $this->answer(Jwt::encode(['sub' => 7, '_type' => 'refresh'], self::SECRET)), 'older make:auth refresh token');
        $this->assertSame(401, $this->answer(Jwt::encode(['sub' => 7, 'token_use' => 'id'], self::SECRET)), 'any other kind of token');
    }

    public function testTheMiddlewareAcceptsAccessTokensAndTokensThatCannotBeRefreshTokens(): void
    {
        $this->assertSame(200, $this->answer(Jwt::encode(['sub' => 7, 'token_use' => 'access'], self::SECRET)));
        $this->assertSame(7, JwtMiddleware::payload()['sub'] ?? null);
        $this->assertSame(200, $this->answer(Jwt::encode(['sub' => 7, '_type' => 'access'], self::SECRET)), 'older make:auth access token');
        $this->assertSame(200, $this->answer(Jwt::encode(['sub' => 7], self::SECRET)), 'no claim says what it is for');
    }

    public function testTheRefusalSaysWhy(): void
    {
        $request = (new ServerRequest('GET', '/api/users', ['Authorization' => 'Bearer ' . Jwt::encode(['sub' => 7, 'token_use' => 'refresh'], self::SECRET)], null, '1.1', ['SCRIPT_NAME' => '/index.php']));
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new \LogicException('a refresh token reached the handler');
            }
        };
        $body = (string) (new JwtMiddleware(self::SECRET))->process($request, $handler)->getBody();
        $this->assertStringContainsString('not an access token', $body);
    }

    public function testClaimHelpers(): void
    {
        $this->assertTrue(Jwt::isAccessToken(['sub' => 1, 'token_use' => 'access']));
        $this->assertTrue(Jwt::isAccessToken(['sub' => 1]));
        $this->assertTrue(Jwt::isAccessToken(['sub' => 1, '_type' => 'access']));
        $this->assertFalse(Jwt::isAccessToken(['sub' => 1, 'token_use' => 'refresh']));
        $this->assertFalse(Jwt::isAccessToken(['sub' => 1, '_type' => 'refresh']));
        $this->assertFalse(Jwt::isAccessToken(['sub' => 1, 'typ' => 'Refresh']));
        $this->assertFalse(Jwt::isAccessToken(['sub' => 1, 'type' => 'refresh_token']));
        $this->assertFalse(Jwt::isAccessToken(['sub' => 1, 'token_use' => 'access', '_type' => 'refresh']), 'conflicting claims are not an access token');

        $this->assertTrue(Jwt::isRefreshToken(['sub' => 1, 'token_use' => 'refresh']));
        $this->assertTrue(Jwt::isRefreshToken(['sub' => 1, '_type' => 'refresh']));
        $this->assertFalse(Jwt::isRefreshToken(['sub' => 1]));
        $this->assertFalse(Jwt::isRefreshToken(['sub' => 1, 'token_use' => 'access']));
        $this->assertFalse(Jwt::isRefreshToken(['sub' => 1, 'token_use' => 'access', '_type' => 'refresh']));
    }
}
