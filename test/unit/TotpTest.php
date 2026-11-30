<?php

use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;
use Taphra\Auth\Services;
use Taphra\Auth\Totp;
use Taphra\AttemptLimiterInterface;

class TotpArrayCache implements CacheInterface
{
    public array $data = [];
    public bool $down = false;
    private function check(): void { if ($this->down) { throw new RuntimeException('cache down'); } }
    public function get(string $key, mixed $default = null): mixed { $this->check(); return $this->data[$key] ?? $default; }
    public function set(string $key, mixed $value, \DateInterval|int|null $ttl = null): bool { $this->check(); $this->data[$key] = $value; return true; }
    public function delete(string $key): bool { unset($this->data[$key]); return true; }
    public function clear(): bool { $this->data = []; return true; }
    public function getMultiple(iterable $keys, mixed $default = null): iterable { return []; }
    public function setMultiple(iterable $values, \DateInterval|int|null $ttl = null): bool { return true; }
    public function deleteMultiple(iterable $keys): bool { return true; }
    public function has(string $key): bool { return isset($this->data[$key]); }
}

class TotpCountingLimiter implements AttemptLimiterInterface
{
    public array $hits = [];
    public function __construct(private int $max) {}
    public function tooManyAttempts(string $key): bool { return ($this->hits[$key] ?? 0) >= $this->max; }
    public function hit(string $key): int { return $this->hits[$key] = ($this->hits[$key] ?? 0) + 1; }
    public function clear(string $key): void { unset($this->hits[$key]); }
}

class TotpTest extends TestCase
{
    private TotpArrayCache $cache;

    protected function setUp(): void
    {
        $this->cache = new TotpArrayCache();
        Services::setCache($this->cache);
        Totp::setAttemptLimiter(null);
    }

    protected function tearDown(): void
    {
        Services::reset();
        Totp::setAttemptLimiter(null);
    }

    public function testValidCodeIsAcceptedOnceThenReplayIsRejected(): void
    {
        $secret = Totp::generateSecret();
        $code   = Totp::generate($secret);
        $this->assertTrue(Totp::verify($secret, $code));
        $this->assertFalse(Totp::verify($secret, $code));
    }

    public function testFailsClosedWhenTheCacheCannotBeRead(): void
    {
        $secret = Totp::generateSecret();
        $this->cache->down = true;
        $this->assertFalse(Totp::verify($secret, Totp::generate($secret)));
    }

    public function testFailsClosedWhenTheCodeCannotBeRecorded(): void
    {
        $secret = Totp::generateSecret();
        $cache = new class extends TotpArrayCache {
            public function set(string $key, mixed $value, \DateInterval|int|null $ttl = null): bool { return false; }
        };
        Services::setCache($cache);
        $this->assertFalse(Totp::verify($secret, Totp::generate($secret)));
    }

    public function testAttemptLimiterBlocksAfterTooManyWrongCodes(): void
    {
        $secret  = Totp::generateSecret();
        $limiter = new TotpCountingLimiter(3);
        Totp::setAttemptLimiter($limiter);

        $good  = Totp::generate($secret);
        $wrong = $good === '000000' ? '111111' : '000000';
        for ($i = 0; $i < 3; $i++) {
            $this->assertFalse(Totp::verify($secret, $wrong));
        }
        // Limit reached: even the right code is refused now.
        $this->assertFalse(Totp::verify($secret, $good));

        $limiter->hits = [];
        $this->assertTrue(Totp::verify($secret, $good));
        $this->assertSame([], $limiter->hits, 'a correct code clears the count');
    }

    public function testRateLimiterImplementsTheLimiterInterface(): void
    {
        $this->assertTrue(is_subclass_of(\Taphra\RateLimiter::class, AttemptLimiterInterface::class));
    }
}
