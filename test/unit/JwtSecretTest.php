<?php

use PHPUnit\Framework\TestCase;
use Taphra\Auth\Jwt;
use Taphra\Auth\JwtAuth;
use Taphra\Auth\JwtMiddleware;
use Taphra\TaphraException;

/**
 * HMAC JWT secrets must be at least 32 bytes: an empty or short secret lets
 * anyone forge tokens.
 */
class JwtSecretTest extends TestCase
{
    private const GOOD = 'a-32-byte-secret-for-unit-tests!';

    public static function weakSecrets(): array
    {
        return [[''], ['secret'], [str_repeat('k', 31)]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('weakSecrets')]
    public function testDecodeRefusesWeakSecret(string $secret): void
    {
        $token = Jwt::encode(['sub' => 1], self::GOOD);
        $this->expectException(InvalidArgumentException::class);
        Jwt::decode($token, $secret);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('weakSecrets')]
    public function testEncodeRefusesWeakSecret(string $secret): void
    {
        $this->expectException(InvalidArgumentException::class);
        Jwt::encode(['sub' => 1], $secret);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('weakSecrets')]
    public function testMiddlewareRefusesWeakSecret(string $secret): void
    {
        $this->expectException(InvalidArgumentException::class);
        new JwtMiddleware($secret);
    }

    public function testTokenSignedWithEmptySecretIsNotAccepted(): void
    {
        // A forged token signed with '' must never decode.
        $h = rtrim(strtr(base64_encode('{"typ":"JWT","alg":"HS256"}'), '+/', '-_'), '=');
        $b = rtrim(strtr(base64_encode('{"sub":1,"role":"admin"}'), '+/', '-_'), '=');
        $s = rtrim(strtr(base64_encode(hash_hmac('sha256', "$h.$b", '', true)), '+/', '-_'), '=');
        $this->expectException(InvalidArgumentException::class);
        Jwt::decode("$h.$b.$s", '');
    }

    public function testRoundTripWithAStrongSecret(): void
    {
        $this->assertSame(7, Jwt::decode(Jwt::encode(['sub' => 7], self::GOOD), self::GOOD)['sub']);
        $this->assertInstanceOf(JwtMiddleware::class, new JwtMiddleware(self::GOOD));
    }

    public function testJwtAuthNeedsFirebaseOrAStrongSecret(): void
    {
        if (!class_exists('\\Firebase\\JWT\\JWT')) {
            try {
                new JwtAuth(['secret' => self::GOOD]);
                $this->fail('JwtAuth must refuse to start without firebase/php-jwt');
            } catch (TaphraException $e) {
                $this->assertStringContainsString('composer require firebase/php-jwt', $e->getMessage());
            }
            return;
        }
        $this->expectException(TaphraException::class);
        new JwtAuth(['secret' => 'short']);
    }
}
