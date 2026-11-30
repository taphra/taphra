<?php

use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;
use Taphra\Auth\Services;
use Taphra\Auth\Totp;

class TotpFixArrayCache implements CacheInterface
{
    public array $data = [];
    public function get(string $key, mixed $default = null): mixed { return $this->data[$key] ?? $default; }
    public function set(string $key, mixed $value, \DateInterval|int|null $ttl = null): bool { $this->data[$key] = $value; return true; }
    public function delete(string $key): bool { unset($this->data[$key]); return true; }
    public function clear(): bool { $this->data = []; return true; }
    public function getMultiple(iterable $keys, mixed $default = null): iterable { return []; }
    public function setMultiple(iterable $values, \DateInterval|int|null $ttl = null): bool { return true; }
    public function deleteMultiple(iterable $keys): bool { return true; }
    public function has(string $key): bool { return isset($this->data[$key]); }
}

/**
 * The real file cache, pausing the calling Fiber after each get(): two
 * Fibers then interleave like two requests checking the same code at once.
 */
class TotpFixInterleavedFileCache extends \Taphra\Cache\FileCacher
{
    public function get(mixed $key, mixed $default = null): mixed
    {
        $value = parent::get($key, $default);
        if (Fiber::getCurrent() !== null) {
            Fiber::suspend();
        }
        return $value;
    }
}

/** An in-memory cache with add(), recording the TTL of every claim. */
class TotpFixAddingCache extends TotpFixArrayCache implements \Taphra\Cache\AddIfAbsentInterface
{
    public array $addTtls = [];
    public function add(string $key, mixed $value, int $ttl = 0): bool
    {
        $this->addTtls[] = $ttl;
        if (array_key_exists($key, $this->data)) {
            return false;
        }
        $this->data[$key] = $value;
        return true;
    }
}

/**
 * A base32 secret typed or stored in lower case decoded to the wrong key:
 * the letters were filtered out before the input was upper-cased.
 *
 * Review F05: replay protection read the last used code, then wrote it, so
 * two requests sending the same code at the same moment were both accepted.
 * The code is now claimed with an atomic add().
 */
class TotpFixTest extends TestCase
{
    /** RFC 4226 test secret "12345678901234567890" in base32. */
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    protected function setUp(): void
    {
        Services::setCache(new TotpFixArrayCache());
        Totp::setAttemptLimiter(null);
    }

    protected function tearDown(): void
    {
        Services::reset();
        Totp::setAttemptLimiter(null);
    }

    public function testALowercaseSecretGivesTheSameCodes(): void
    {
        // RFC 4226 appendix D: counter 1 gives 287082.
        $this->assertSame('287082', Totp::generate(self::SECRET, 1));
        foreach ([1, 37037036, 41152263] as $counter) {
            $this->assertSame(Totp::generate(self::SECRET, $counter), Totp::generate(strtolower(self::SECRET), $counter));
        }
        // Grouped in fours, as authenticator apps show it.
        $this->assertSame('287082', Totp::generate(strtolower(implode(' ', str_split(self::SECRET, 4))), 1));
    }

    public function testTwoInterleavedVerificationsOfOneCodeAcceptItOnce(): void
    {
        $cache = new TotpFixInterleavedFileCache();
        Services::setCache($cache);
        $secret = Totp::generateSecret();
        $code   = Totp::generate($secret);

        $a = new Fiber(fn() => Totp::verify($secret, $code));
        $b = new Fiber(fn() => Totp::verify($secret, $code));
        $a->start();   // both read "no code used yet" before either records one
        $b->start();
        while (!$a->isTerminated() || !$b->isTerminated()) {
            foreach ([$a, $b] as $fiber) {
                if (!$fiber->isTerminated()) {
                    $fiber->resume();
                }
            }
        }
        $this->assertSame(1, (int) $a->getReturn() + (int) $b->getReturn(), json_encode([$a->getReturn(), $b->getReturn()]));
        $this->assertFalse(Totp::verify($secret, $code), 'and a later replay is refused');
    }

    public function testTheClaimLastsForTheWholeAcceptanceWindow(): void
    {
        $cache = new TotpFixAddingCache();
        Services::setCache($cache);
        $secret = Totp::generateSecret();
        $this->assertTrue(Totp::verify($secret, Totp::generate($secret), 2));
        $this->assertSame([5, 180], $cache->addTtls, 'the 5 s verification lock, then the claim: 5 steps of 30 s are accepted, plus one');
        $this->assertFalse(Totp::verify($secret, Totp::generate($secret), 2));
    }

    /**
     * Run verifications interleaved at every cache read, started and resumed
     * in the order given, and return the steps accepted, in the order accepted.
     *
     * @param array<string, int> $steps name => step whose code is sent
     * @return list<int>
     */
    private static function interleave(string $secret, array $steps): array
    {
        $accepted = [];
        $fibers   = [];
        foreach ($steps as $name => $step) {
            $fibers[$name] = new Fiber(function () use ($secret, $step, &$accepted): void {
                if (Totp::verify($secret, Totp::generate($secret, $step))) {
                    $accepted[] = $step;
                }
            });
        }
        foreach ($fibers as $fiber) {
            $fiber->start();
        }
        do {
            $running = false;
            foreach ($fibers as $fiber) {
                if (!$fiber->isTerminated()) {
                    $fiber->resume();
                    $running = true;
                }
            }
        } while ($running);
        return $accepted;
    }

    /**
     * Review F14: two different valid codes verified at the same time both
     * read the last used step; the newer finished first and the older then
     * wrote its older step back, so a code between them was accepted too.
     */
    public function testConcurrentCodesNeverMoveTheLastUsedStepBackwards(): void
    {
        Services::setCache(new TotpFixInterleavedFileCache());
        $t = intdiv(time(), 30);
        foreach ([['older' => $t - 1, 'newer' => $t + 1], ['newer' => $t + 1, 'older' => $t - 1]] as $order) {
            $secret   = Totp::generateSecret();
            $accepted = self::interleave($secret, $order);
            foreach ([$t - 1, $t, $t + 1] as $step) {
                if (Totp::verify($secret, Totp::generate($secret, $step))) {
                    $accepted[] = $step;
                }
            }
            $sorted = $accepted;
            sort($sorted);
            $this->assertSame($sorted, $accepted, 'accepted in order ' . json_encode($accepted));
            $this->assertSame(count($accepted), count(array_unique($accepted)), json_encode($accepted));
        }
    }

    public function testAVerificationRunningForTheSameSecretRefusesTheCode(): void
    {
        $cache  = new TotpFixAddingCache();
        Services::setCache($cache);
        $secret = Totp::generateSecret();
        $lock   = 'tphr_totp_used_' . hash('sha256', $secret) . '_lock';
        $cache->data[$lock] = 'held-by-another-request';
        $this->assertFalse(Totp::verify($secret, Totp::generate($secret)), 'fails closed while the lock is held');
        $this->assertSame('held-by-another-request', $cache->data[$lock], 'and leaves the other lock alone');

        unset($cache->data[$lock]);
        $this->assertTrue(Totp::verify($secret, Totp::generate($secret)));
        $this->assertArrayNotHasKey($lock, $cache->data, 'its own lock is released');
    }

    public function testACacheWithoutAddStillRefusesASequentialReplay(): void
    {
        $secret = Totp::generateSecret();
        $code   = Totp::generate($secret);
        $this->assertTrue(Totp::verify($secret, $code));
        $this->assertFalse(Totp::verify($secret, $code));
    }

    public function testALowercaseSecretVerifiesTheCurrentCode(): void
    {
        $secret = Totp::generateSecret();
        $this->assertTrue(Totp::verify(strtolower($secret), Totp::generate($secret)));
    }
}
