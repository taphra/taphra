<?php
/**
 * Taphra Benchmark Runner (P10-1, P10-3)
 *
 * Measures framework bootstrap cost, memory per simulated request, and
 * throughput (iterations/second) for common scenarios.
 *
 * Usage:
 *   php bench/bench.php
 *   php bench/bench.php --iterations=500
 *   php bench/bench.php --scenario=bootstrap
 *   php bench/bench.php --scenario=validator
 *   php bench/bench.php --scenario=sqlite
 *   php bench/bench.php --scenario=cache
 *   php bench/bench.php --scenario=all   (default)
 */

$opts = getopt('', ['iterations:', 'scenario:']);
$ITERATIONS = (int) ($opts['iterations'] ?? 200);
$SCENARIO   = $opts['scenario'] ?? 'all';

// ── Bootstrap the framework ────────────────────────────────────────────────

$_origCwd = getcwd();
chdir(__DIR__ . '/../test/fixtures/app/Static');
require_once './indexcommon.php';
chdir($_origCwd);

// Silence Taphra's own error handlers — bench output must be clean
restore_error_handler();
restore_exception_handler();

// ── Helpers ────────────────────────────────────────────────────────────────

function bench_run(string $name, int $n, ?callable $setup, callable $fn): void
{
    // Warm-up: 10 % of iterations (min 5)
    $warmup = max(5, (int) ($n * 0.1));
    if ($setup !== null) { $setup(); }
    for ($i = 0; $i < $warmup; $i++) { $fn(); }

    // Measure
    $memBefore = memory_get_usage(true);
    $t0        = hrtime(true);
    for ($i = 0; $i < $n; $i++) { $fn(); }
    $elapsed   = hrtime(true) - $t0;
    $memAfter  = memory_get_usage(true);
    $memPeak   = memory_get_peak_usage(true);

    $elapsedMs = $elapsed / 1e6;
    $perMs     = $elapsedMs / $n;
    $opsPerSec = (int) ($n / ($elapsedMs / 1000));
    $memDelta  = ($memAfter - $memBefore);
    $memPeakKb = number_format($memPeak / 1024, 1);

    printf(
        "%-38s  %6d iter  %8.3f ms/op  %8d ops/s  mem Δ %+d bytes  peak %s KB\n",
        $name,
        $n,
        $perMs,
        $opsPerSec,
        $memDelta,
        $memPeakKb
    );
}

$hr = str_repeat('─', 120);

// ── Scenarios ──────────────────────────────────────────────────────────────

$all = ['bootstrap', 'validator', 'router', 'crypt', 'cache', 'sqlite'];

if ($SCENARIO !== 'all' && !in_array($SCENARIO, $all, true)) {
    fwrite(STDERR, "Unknown scenario: $SCENARIO. Choose from: " . implode(', ', $all) . ", all\n");
    exit(1);
}

$run = ($SCENARIO === 'all')
    ? $all
    : [$SCENARIO];

echo "\nTaphra Benchmark — PHP " . PHP_VERSION . "\n$hr\n";
printf("%-38s  %6s       %12s  %12s  %18s  %s\n",
    'Scenario', 'Iters', 'ms/op', 'ops/sec', 'Memory Δ', 'Peak');
echo $hr . "\n";

// ── 1. Bootstrap cost (already paid — measure routing only) ───────────────

if (in_array('bootstrap', $run, true)) {
    $router = \Taphra\Router::getInstance();
    $router->addRoute('GET', '/bench/bootstrap', 'Bench/index');
    $get = $ctrl = $action = $args = null;
    bench_run('Router::resolveRoute (cached)', $ITERATIONS, null, function () use ($router, &$get, &$ctrl, &$action, &$args) {
        $router->resolveRoute('/bench/bootstrap', $get, $ctrl, $action, $args, 'GET');
    });
}

// ── 2. Validator ──────────────────────────────────────────────────────────

if (in_array('validator', $run, true)) {
    $data  = ['email' => 'user@example.com', 'age' => '25', 'role' => 'admin', 'password' => 'secret123'];
    $rules = ['email' => 'required|email', 'age' => 'required|integer|min:18|max:120', 'role' => 'required|in:admin,editor,viewer', 'password' => 'required|min:8'];

    bench_run('Validator::make + validate (pass)', $ITERATIONS, null, function () use ($data, $rules) {
        \Taphra\Validator::make($data, $rules)->validate();
    });

    $badData = ['email' => 'notvalid', 'age' => '10', 'role' => 'hacker', 'password' => 'abc'];
    bench_run('Validator::make + validate (fail)', $ITERATIONS, null, function () use ($badData, $rules) {
        $v = \Taphra\Validator::make($badData, $rules)->validate();
        $v->errors();
    });
}

// ── 3. Router ─────────────────────────────────────────────────────────────

if (in_array('router', $run, true)) {
    $router = \Taphra\Router::getInstance();
    $router->addRoute('GET', '/bench/test', 'Bench/index');
    $router->addRoute('GET', '/bench/item/:id', 'Bench/show/%1');
    $get = $ctrl = $action = $args = null;

    bench_run('Router::resolveRoute (static)', $ITERATIONS, null, function () use ($router, &$get, &$ctrl, &$action, &$args) {
        $router->resolveRoute('/bench/test', $get, $ctrl, $action, $args, 'GET');
    });

    bench_run('Router::resolveRoute (parametric)', $ITERATIONS, null, function () use ($router, &$get, &$ctrl, &$action, &$args) {
        $router->resolveRoute('/bench/item/42', $get, $ctrl, $action, $args, 'GET');
    });
}

// ── 4. Crypt (sodium) ─────────────────────────────────────────────────────

if (in_array('crypt', $run, true)) {
    $plain = 'The quick brown fox jumps over the lazy dog. Repeat to fill a realistic payload.';
    $key   = 'benchmark-secret-key';

    bench_run('Crypt::encrypt (sodium)', $ITERATIONS, null, function () use ($plain, $key) {
        \Taphra\Crypt::encrypt($plain, $key);
    });

    $ct = \Taphra\Crypt::encrypt($plain, $key);
    bench_run('Crypt::decrypt (sodium)', $ITERATIONS, null, function () use ($ct, $key) {
        \Taphra\Crypt::decrypt($ct, $key);
    });
}

// ── 5. Cache (FileCacher) ─────────────────────────────────────────────────

if (in_array('cache', $run, true)) {
    $cacher = new \Taphra\Cache\FileCacher();

    bench_run('FileCacher::write (100 byte value)', $ITERATIONS, null, function () use ($cacher) {
        $cacher->write('bench_key_' . rand(1, 50), str_repeat('x', 100), 60);
    });

    // Prime the cache first
    $cacher->write('bench_read_key', str_repeat('v', 200), 3600);
    $dummy = false;
    bench_run('FileCacher::read (hit)', $ITERATIONS, null, function () use ($cacher, &$dummy) {
        $cacher->read('bench_read_key', $dummy);
    });

    bench_run('FileCacher::read (miss)', $ITERATIONS, null, function () use ($cacher, &$dummy) {
        $cacher->read('bench_nonexistent_' . rand(1000, 9999), $dummy);
    });
}

// ── 6. SQLite DataStore ───────────────────────────────────────────────────

if (in_array('sqlite', $run, true)) {
    if (!extension_loaded('pdo_sqlite')) {
        echo str_pad('SQLite DataStore (skipped — pdo_sqlite not loaded)', 80) . "\n";
    } else {
        // Create in-memory SQLite database
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE bench_posts (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT, body TEXT)');
        for ($i = 0; $i < 100; $i++) {
            $pdo->exec("INSERT INTO bench_posts (title, body) VALUES ('Post $i', 'Body text for post $i that is somewhat realistic.')");
        }

        $queryFn = function () use ($pdo) {
            $stmt = $pdo->query('SELECT * FROM bench_posts WHERE id = ' . rand(1, 100));
            $stmt->fetchAll(\PDO::FETCH_ASSOC);
            $stmt->closeCursor();
        };

        bench_run('SQLite SELECT by PK (raw PDO)', $ITERATIONS, null, $queryFn);

        $insertFn = function () use ($pdo) {
            static $c = 0;
            $pdo->exec("INSERT INTO bench_posts (title, body) VALUES ('Bench " . (++$c) . "', 'payload')");
        };

        bench_run('SQLite INSERT (raw PDO)', $ITERATIONS, null, $insertFn);

        $sqFn = function () use ($pdo) {
            $conn = new class($pdo) extends \Taphra\SqlDatabaseConnection {
                public function __construct(\PDO $pdo) {
                    $this->pdoInstance = $pdo;
                    $this->typeId      = \Taphra\DatabaseConnection::CONNTYPE_SQLITE;
                }
            };
            $q = new \Taphra\SqlQuery($conn);
            $q->select('*')->from('bench_posts')->where('id = 1');
            // Don't execute — just test query builder cost
            $q->toString();
        };

        bench_run('SqlQuery builder (toString only)', $ITERATIONS, null, $sqFn);
    }
}

// ── Memory profile (P10-3 target: < 2 MB peak for simple controller) ──────

echo "\n$hr\n";
echo "Memory profile\n$hr\n";
$peakMb = memory_get_peak_usage(true) / (1024 * 1024);
$curMb  = memory_get_usage(true) / (1024 * 1024);

printf("  Peak memory (this process):    %.2f MB\n", $peakMb);
printf("  Current memory (this process): %.2f MB\n", $curMb);

// Framework bootstrap cost (before any app code runs) is measured as
// the memory consumed after require_once indexcommon.php. We can't
// measure it here precisely, but we can report the post-bench peak.
if ($peakMb <= 2.0) {
    printf("  Target (< 2 MB for Hello World): PASS\n");
} else {
    printf("  Target (< 2 MB for Hello World): over budget (%.2f MB used)\n", $peakMb);
    printf("  Note: benchmark process runs ALL scenarios — production footprint is lower.\n");
}

// ── CacheStats summary ────────────────────────────────────────────────────

if (in_array('cache', $run, true)) {
    echo "\n$hr\n";
    echo "Cache Stats\n$hr\n";
    $stats = \Taphra\Cache\CacheStats::summary();
    printf("  Hits: %d  Misses: %d  Writes: %d  Ratio: %s\n",
        $stats['hits'],
        $stats['misses'],
        $stats['writes'],
        $stats['ratio'] !== null ? number_format($stats['ratio'] * 100, 1) . '%' : 'n/a'
    );
}

// ── QueryLog summary ──────────────────────────────────────────────────────

\Taphra\QueryLog::enable();
$qlStats = \Taphra\QueryLog::stats();
if ($qlStats['count'] > 0) {
    echo "\n$hr\n";
    echo "Query Log\n$hr\n";
    $qs = \Taphra\QueryLog::stats();
    printf("  Queries: %d  Total: %.3f ms  Max: %.3f ms  Slow (>100ms): %d\n",
        $qs['count'], $qs['total_ms'], $qs['max_ms'], $qs['slow_count']
    );

    $n1 = \Taphra\QueryLog::detectNPlusOne(3);
    if ($n1) {
        echo "  N+1 suspects:\n";
        foreach ($n1 as $g) {
            printf("    [%dx] %s\n", $g['count'], $g['pattern']);
        }
    }
}

echo "\n";
