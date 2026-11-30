<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Taphra\Auth\JwtAuth;

/**
 * JwtAuth with firebase/php-jwt (6.10 and 7.x share the API it uses:
 * JWT::encode(), JWT::decode() and Key). Skipped when the package is not
 * installed, as in this repository's default dependencies.
 */
#[Group('unit')]
class JwtAuthFirebaseTest extends TestCase
{
    private const SECRET = 'a-secret-of-at-least-thirty-two-bytes!';

    protected function setUp(): void
    {
        if (!class_exists(\Firebase\JWT\JWT::class)) {
            $this->markTestSkipped('firebase/php-jwt is not installed');
        }
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_AUTHORIZATION']);
    }

    public function testIssuedTokenIsReadBack(): void
    {
        $token = (new JwtAuth(['secret' => self::SECRET, 'ttl' => 60]))->issue(['sub' => 42, 'role' => 'editor']);

        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        $auth = new JwtAuth(['secret' => self::SECRET]);

        $this->assertTrue($auth->check());
        $this->assertSame(42, $auth->user('sub'));
        $this->assertSame('editor', $auth->user('role'));
        $this->assertNotEmpty($auth->user('jti'));
    }

    public function testIssuedTokensAreAccessTokens(): void
    {
        $token = (new JwtAuth(['secret' => self::SECRET]))->issue(['sub' => 42]);
        $this->assertSame('access', \Taphra\Auth\Jwt::decode($token, self::SECRET)['token_use'] ?? null);
    }

    public function testARefreshTokenDoesNotAuthenticate(): void
    {
        foreach ([['token_use' => 'refresh'], ['_type' => 'refresh']] as $marker) {
            $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . \Taphra\Auth\Jwt::encode(['sub' => 42] + $marker, self::SECRET);
            $auth = new JwtAuth(['secret' => self::SECRET]);
            $this->assertFalse($auth->check(), json_encode($marker));
            $this->assertNull($auth->user());
        }

        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . \Taphra\Auth\Jwt::encode(['sub' => 42], self::SECRET);
        $this->assertTrue((new JwtAuth(['secret' => self::SECRET]))->check(), 'a token issued without token_use');
    }

    public function testATokenSignedWithAnotherSecretOrExpiredIsRefused(): void
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . (new JwtAuth(['secret' => str_repeat('b', 32)]))->issue(['sub' => 1]);
        $this->assertFalse((new JwtAuth(['secret' => self::SECRET]))->check());

        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . (new JwtAuth(['secret' => self::SECRET, 'ttl' => -120]))->issue(['sub' => 1]);
        $this->assertFalse((new JwtAuth(['secret' => self::SECRET]))->check());
    }
}
