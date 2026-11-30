<?php

use Taphra\Validator;
use Taphra\Router;
use Taphra\Crypt;
use Taphra\Cache\FileCacher;
use Taphra\Cache\CacheStats;
use Taphra\QueryLog;

/**
 * Performance regression tests (P10-1, P10-3).
 *
 * These tests assert that core framework operations stay under defined
 * time and memory budgets. They are NOT in the default phpunit.xml
 * test-suite matrix so they do not slow down CI.
 *
 * Run:
 *   php vendor/bin/phpunit --configuration test/phpunit.xml --testsuite benchmark
 *
 * Budgets (conservative — adjust for your hardware):
 *   - Framework bootstrap peak memory  < 6 MB  (PHP process total)
 *   - Validator (200 iterations)       < 50 ms
 *   - Router resolve (200 iterations)  < 20 ms
 *   - Crypt round-trip (100 iterations)< 200 ms
 *   - Cache write+read (200 iterations)< 100 ms
 *   - QueryLog (1000 records)          < 20 ms
 *   - N+1 detection (1000 queries)     < 5 ms
 */
class PerformanceTest extends \PHPUnit\Framework\TestCase
{
    private const VALIDATOR_ITERS = 200;
    private const ROUTER_ITERS    = 200;
    private const CRYPT_ITERS     = 100;
    private const CACHE_ITERS     = 200;
    private const QUERYLOG_ITERS  = 1000;

    // ── Memory budget ──────────────────────────────────────────────────────

    public function testBootstrapPeakMemoryUnder12Mb(): void
    {
        // PHPUnit itself uses ~4 MB; the combined process budget is 12 MB.
        // A production Hello World process (no PHPUnit overhead) stays under 6 MB.
        $peakMb = memory_get_peak_usage(true) / (1024 * 1024);
        $this->assertLessThan(
            12.0,
            $peakMb,
            "Peak memory {$peakMb} MB exceeds 12 MB budget (PHPUnit process)"
        );
    }

    // ── Validator ──────────────────────────────────────────────────────────

    public function testValidatorThroughput(): void
    {
        $data  = [
            'email'    => 'user@example.com',
            'age'      => '25',
            'role'     => 'admin',
            'password' => 'secret123',
        ];
        $rules = [
            'email'    => 'required|email',
            'age'      => 'required|integer|min:18|max:120',
            'role'     => 'required|in:admin,editor,viewer',
            'password' => 'required|min:8',
        ];

        $t0 = microtime(true);
        for ($i = 0; $i < self::VALIDATOR_ITERS; $i++) {
            Validator::make($data, $rules)->validate();
        }
        $elapsedMs = (microtime(true) - $t0) * 1000;

        $this->assertLessThan(
            50,
            $elapsedMs,
            sprintf(
                'Validator %d iterations took %.1f ms (budget 50 ms)',
                self::VALIDATOR_ITERS,
                $elapsedMs
            )
        );
    }

    // ── Router ─────────────────────────────────────────────────────────────

    public function testRouterResolveThroughput(): void
    {
        $router = Router::getInstance();
        $router->addRoute('GET', '/perf/test', 'Perf/index');
        $router->addRoute('GET', '/perf/item/:id', 'Perf/show/%1');
        $get = $ctrl = $action = $args = null;

        // Static route
        $t0 = microtime(true);
        for ($i = 0; $i < self::ROUTER_ITERS; $i++) {
            $router->resolveRoute('/perf/test', $get, $ctrl, $action, $args, 'GET');
        }
        $staticMs = (microtime(true) - $t0) * 1000;

        // Parametric route
        $t0 = microtime(true);
        for ($i = 0; $i < self::ROUTER_ITERS; $i++) {
            $router->resolveRoute('/perf/item/42', $get, $ctrl, $action, $args, 'GET');
        }
        $paramMs = (microtime(true) - $t0) * 1000;

        $this->assertLessThan(
            20,
            $staticMs,
            sprintf('Router static resolveRoute %d iters took %.1f ms (budget 20 ms)', self::ROUTER_ITERS, $staticMs)
        );

        $this->assertLessThan(
            20,
            $paramMs,
            sprintf('Router parametric resolveRoute %d iters took %.1f ms (budget 20 ms)', self::ROUTER_ITERS, $paramMs)
        );
    }

    // ── Crypt ──────────────────────────────────────────────────────────────

    public function testCryptRoundTripThroughput(): void
    {
        $plain = str_repeat('The quick brown fox jumps. ', 4); // ~100 chars
        $key   = str_repeat('benchmark-key-32', 2); // Crypt needs at least 32 bytes

        $t0 = microtime(true);
        for ($i = 0; $i < self::CRYPT_ITERS; $i++) {
            $ct = Crypt::encrypt($plain, $key);
            Crypt::decrypt($ct, $key);
        }
        $elapsedMs = (microtime(true) - $t0) * 1000;

        $this->assertLessThan(
            200,
            $elapsedMs,
            sprintf('Crypt round-trip %d iters took %.1f ms (budget 200 ms)', self::CRYPT_ITERS, $elapsedMs)
        );
    }

    // ── Cache ──────────────────────────────────────────────────────────────

    public function testFileCacherThroughput(): void
    {
        if (!defined('APP_FILECACHE_PATH') || !is_writable(APP_FILECACHE_PATH)) {
            $this->markTestSkipped('APP_FILECACHE_PATH not writable');
        }

        $cacher = new FileCacher();
        $dummy  = false;

        $t0 = microtime(true);
        for ($i = 0; $i < self::CACHE_ITERS; $i++) {
            $cacher->write("perf_key_$i", str_repeat('v', 200), 60);
            $cacher->read("perf_key_$i", $dummy);
        }
        $elapsedMs = (microtime(true) - $t0) * 1000;

        $this->assertLessThan(
            100,
            $elapsedMs,
            sprintf('FileCacher write+read %d iters took %.1f ms (budget 100 ms)', self::CACHE_ITERS, $elapsedMs)
        );
    }

    // ── QueryLog ───────────────────────────────────────────────────────────

    public function testQueryLogRecordThroughput(): void
    {
        QueryLog::enable();
        QueryLog::reset();

        $t0 = microtime(true);
        for ($i = 0; $i < self::QUERYLOG_ITERS; $i++) {
            QueryLog::record("SELECT * FROM users WHERE id = $i", 1.5 + ($i % 10));
        }
        $recordMs = (microtime(true) - $t0) * 1000;

        $this->assertLessThan(
            20,
            $recordMs,
            sprintf('QueryLog::record %d iters took %.1f ms (budget 20 ms)', self::QUERYLOG_ITERS, $recordMs)
        );

        // N+1 detection should be fast too
        $t0 = microtime(true);
        QueryLog::detectNPlusOne(3);
        $n1Ms = (microtime(true) - $t0) * 1000;

        $this->assertLessThan(
            5,
            $n1Ms,
            sprintf('QueryLog::detectNPlusOne over %d queries took %.2f ms (budget 5 ms)', self::QUERYLOG_ITERS, $n1Ms)
        );

        QueryLog::reset();
    }

    // ── CacheStats ─────────────────────────────────────────────────────────

    public function testCacheStatsSummaryThroughput(): void
    {
        CacheStats::reset();

        for ($i = 0; $i < 500; $i++) {
            CacheStats::recordRead('TestBackend', $i % 3 !== 0);
            CacheStats::recordWrite('TestBackend');
        }

        $t0   = microtime(true);
        $sum  = CacheStats::summary();
        $sumMs = (microtime(true) - $t0) * 1000;

        $this->assertLessThan(1, $sumMs, 'CacheStats::summary() took > 1 ms');
        $this->assertArrayHasKey('ratio', $sum);
        $this->assertGreaterThan(0, $sum['hits']);

        CacheStats::reset();
    }

    // ── QueryLog N+1 detection accuracy ────────────────────────────────────

    public function testQueryLogDetectsNPlusOne(): void
    {
        QueryLog::enable();
        QueryLog::reset();

        // Simulate a classic N+1: 1 list query + N per-row queries
        QueryLog::record('SELECT * FROM posts LIMIT 10', 2.0);
        for ($i = 1; $i <= 10; $i++) {
            QueryLog::record("SELECT * FROM comments WHERE post_id = $i", 1.0);
        }

        $suspects = QueryLog::detectNPlusOne(3);

        $this->assertNotEmpty($suspects);
        $this->assertSame('SELECT * FROM comments WHERE post_id = ?', $suspects[0]['pattern']);
        $this->assertSame(10, $suspects[0]['count']);

        QueryLog::reset();
    }

    // ── CacheStats hit ratio accuracy ─────────────────────────────────────

    public function testCacheStatsHitRatioAccuracy(): void
    {
        CacheStats::reset();

        // 3 hits, 1 miss = 75 % hit ratio
        CacheStats::recordRead('Bench', true);
        CacheStats::recordRead('Bench', true);
        CacheStats::recordRead('Bench', true);
        CacheStats::recordRead('Bench', false);
        CacheStats::recordWrite('Bench');

        $sum = CacheStats::summary();

        $this->assertSame(3, $sum['hits']);
        $this->assertSame(1, $sum['misses']);
        $this->assertSame(1, $sum['writes']);
        $this->assertEqualsWithDelta(0.75, $sum['ratio'], 0.001);

        CacheStats::reset();
    }
}
