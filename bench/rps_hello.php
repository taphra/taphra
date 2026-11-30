<?php
/**
 * Taphra — Hello World RPS Benchmark
 *
 * Starts PHP's built-in server, runs Apache Bench (ab) against two endpoints,
 * and prints a side-by-side comparison of uncached vs cached throughput.
 *
 * Usage:
 *   php bench/rps_hello.php
 *   php bench/rps_hello.php --requests=2000 --concurrency=50 --port=8765
 *
 * Options:
 *   --requests=N     Total requests per scenario  (default: 1000)
 *   --concurrency=N  Concurrent connections        (default: 10)
 *   --port=N         Port for the built-in server  (default: 8765)
 *
 * Requirements:
 *   ab  — Apache Bench, ships with apache2-utils:
 *         sudo apt install apache2-utils   # Debian/Ubuntu
 *         brew install httpd               # macOS
 */

// ── CLI options ────────────────────────────────────────────────────────────

$opts        = getopt('', ['requests:', 'concurrency:', 'port:']);
$REQUESTS    = max(1, (int) ($opts['requests']    ?? 1000));
$CONCURRENCY = max(1, (int) ($opts['concurrency'] ?? 10));
$PORT        = (int) ($opts['port'] ?? 8765);

// ── Preflight ──────────────────────────────────────────────────────────────

$ab = trim((string) shell_exec('which ab 2>/dev/null'));
if ($ab === '') {
    fwrite(STDERR, "Error: 'ab' not found.\n");
    fwrite(STDERR, "  Ubuntu/Debian: sudo apt install apache2-utils\n");
    fwrite(STDERR, "  macOS:         brew install httpd\n");
    exit(1);
}

$serverScript = realpath(__DIR__ . '/rps_hello_server.php');
if (!$serverScript) {
    fwrite(STDERR, "Error: bench/rps_hello_server.php not found.\n");
    exit(1);
}

// ── Start built-in server ──────────────────────────────────────────────────

// Kill any leftover process holding the port (e.g. a previous run that crashed).
shell_exec("fuser -k {$PORT}/tcp > /dev/null 2>&1 || true");
usleep(200_000);

$devNull = ['file', '/dev/null', 'w'];
$proc = proc_open(
    sprintf('php -S 127.0.0.1:%d %s', $PORT, escapeshellarg($serverScript)),
    [0 => $devNull, 1 => $devNull, 2 => $devNull],
    $pipes
);

if (!is_resource($proc)) {
    fwrite(STDERR, "Error: failed to start built-in server.\n");
    exit(1);
}

$serverPid = proc_get_status($proc)['pid'] ?? null;

// Wait up to 4 s for readiness.
$ready    = false;
$deadline = microtime(true) + 4.0;
while (microtime(true) < $deadline) {
    $ctx  = stream_context_create(['http' => ['timeout' => 1, 'ignore_errors' => true]]);
    $body = @file_get_contents("http://127.0.0.1:{$PORT}/bench/ping", false, $ctx);
    if ($body === 'ok') { $ready = true; break; }
    usleep(100_000);
}

if (!$ready) {
    if ($serverPid) { posix_kill($serverPid, SIGTERM); }
    fwrite(STDERR, "Error: server on port {$PORT} did not become ready.\n");
    exit(1);
}

// Evict any stale bench cache entry from a previous run.
@file_get_contents("http://127.0.0.1:{$PORT}/bench/cache-clear");

// ── Run ab ─────────────────────────────────────────────────────────────────

/**
 * Run ab and extract the key metrics from its output.
 *
 * Returns an array with keys: rps, mean_ms, p50_ms, p95_ms, p99_ms, p100_ms
 */
function run_ab(string $url, int $requests, int $concurrency): array
{
    // -k  keep-alive, -q  quiet (suppress progress dots)
    $cmd = sprintf(
        'ab -n %d -c %d -q %s 2>&1',
        $requests,
        $concurrency,
        escapeshellarg($url)
    );
    $out = shell_exec($cmd) ?? '';

    $get = function (string $pattern) use ($out): ?float {
        if (preg_match($pattern, $out, $m)) {
            return (float) $m[1];
        }
        return null;
    };

    // ab percentile table format:  "  50%     10"  or " 100%    112 (longest request)"
    return [
        'rps'     => $get('/Requests per second:\s+([\d.]+)/'),
        'mean_ms' => $get('/Time per request:\s+([\d.]+)\s+\[ms\] \(mean\)/'),
        'p50_ms'  => $get('/\s+50%\s+([\d]+)/'),
        'p66_ms'  => $get('/\s+66%\s+([\d]+)/'),
        'p75_ms'  => $get('/\s+75%\s+([\d]+)/'),
        'p80_ms'  => $get('/\s+80%\s+([\d]+)/'),
        'p90_ms'  => $get('/\s+90%\s+([\d]+)/'),
        'p95_ms'  => $get('/\s+95%\s+([\d]+)/'),
        'p98_ms'  => $get('/\s+98%\s+([\d]+)/'),
        'p99_ms'  => $get('/\s+99%\s+([\d]+)/'),
        'p100_ms' => $get('/\s+100%\s+([\d]+)/'),
        'raw'     => $out,
    ];
}

$baseUrl = "http://127.0.0.1:{$PORT}";

echo "\nWarming up... ";
// Prime opcodes and OS disk cache before the timed run.
shell_exec(sprintf('ab -n 50 -c 5 -q %s > /dev/null 2>&1', escapeshellarg("{$baseUrl}/bench/hello")));
shell_exec(sprintf('ab -n 50 -c 5 -q %s > /dev/null 2>&1', escapeshellarg("{$baseUrl}/bench/hello-cached")));
echo "done\n\n";

echo "Running uncached... ";
$uncached = run_ab("{$baseUrl}/bench/hello",        $REQUESTS, $CONCURRENCY);
echo "done\n";

// Re-prime the cache between scenarios (warm-up may have evicted it).
@file_get_contents("{$baseUrl}/bench/hello-cached");

echo "Running cached...   ";
$cached   = run_ab("{$baseUrl}/bench/hello-cached", $REQUESTS, $CONCURRENCY);
echo "done\n";

// ── Results ────────────────────────────────────────────────────────────────

$w = 72;
function hr2(int $w): void { echo str_repeat('─', $w) . "\n"; }

$phpVer = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;

echo "\n";
echo "Taphra — Hello World RPS  (PHP {$phpVer}, ab)\n";
hr2($w);
printf("  %-28s  %12s  %12s\n", '', 'No cache', 'Cached');
hr2($w);

$row = function (string $label, ?float $a, ?float $b, string $unit = '') use ($w): void {
    $fmt = function (?float $v, string $u): string {
        return $v !== null ? number_format($v, $u === 'ms' ? 1 : 0) . $u : '—';
    };
    printf("  %-28s  %12s  %12s\n", $label, $fmt($a, $unit), $fmt($b, $unit));
};

$row('Requests per second',    $uncached['rps'],     $cached['rps'],     '');
$row('Time per request (mean)', $uncached['mean_ms'], $cached['mean_ms'], ' ms');
hr2($w);
echo "  Percentile latency (ms)\n";
$row('  50th',  $uncached['p50_ms'],  $cached['p50_ms'],  ' ms');
$row('  75th',  $uncached['p75_ms'],  $cached['p75_ms'],  ' ms');
$row('  90th',  $uncached['p90_ms'],  $cached['p90_ms'],  ' ms');
$row('  95th',  $uncached['p95_ms'],  $cached['p95_ms'],  ' ms');
$row('  99th',  $uncached['p99_ms'],  $cached['p99_ms'],  ' ms');
$row('  100th', $uncached['p100_ms'], $cached['p100_ms'], ' ms');
hr2($w);

if ($uncached['rps'] && $cached['rps']) {
    $speedup = $cached['rps'] / $uncached['rps'];
    printf("  Cache effect: %+.0f req/s  (%.2fx)\n",
        $cached['rps'] - $uncached['rps'], $speedup);
    hr2($w);
}

echo "\n";
printf("  ab -n %d -c %d  |  PHP built-in server (single-process)\n",
    $REQUESTS, $CONCURRENCY);
echo "  For multi-worker numbers: nginx + PHP-FPM + opcache, then:\n";
printf("    ab -n %d -c %d http://your-server/bench/hello\n", $REQUESTS, $CONCURRENCY);
echo "\n";

// ── Tear down ──────────────────────────────────────────────────────────────

if ($serverPid) { posix_kill($serverPid, 15); }   // 15 = SIGTERM
proc_close($proc);
