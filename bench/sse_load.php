<?php
/**
 * AI Streaming SSE Load Test (P10-4)
 *
 * Tests concurrent SSE connection handling for the AI streaming endpoint.
 * Uses PHP's built-in stream_socket_client() to open multiple parallel
 * connections without requiring curl or external tools.
 *
 * Prerequisites:
 *   1. A running Taphra app at APP_URL (start with: php -S localhost:8080 -t app/Static)
 *   2. A working AI provider configured in app/Config/ai.yml
 *   3. A /chat/send POST endpoint that returns SSE (see Tutorial 3)
 *
 * Usage:
 *   php bench/sse_load.php --url=http://localhost:8080/chat/send --concurrency=5 --requests=20
 *   php bench/sse_load.php --url=http://localhost:8080/chat/send --concurrency=10 --timeout=30
 *
 * Output:
 *   - Time to first SSE event per connection
 *   - Total streaming duration per connection
 *   - Errors / timeouts
 *   - Aggregate stats
 */

$opts = getopt('', ['url:', 'concurrency:', 'requests:', 'timeout:', 'message:']);

$url         = $opts['url']         ?? 'http://localhost:8080/chat/send';
$concurrency = (int) ($opts['concurrency'] ?? 5);
$requests    = (int) ($opts['requests']    ?? 20);
$timeout     = (int) ($opts['timeout']     ?? 30);
$message     = $opts['message']     ?? 'What is 2 + 2?';

// ── Parse URL ─────────────────────────────────────────────────────────────

$parsed = parse_url($url);
if (!$parsed || !isset($parsed['host'])) {
    fwrite(STDERR, "Invalid URL: $url\n");
    exit(1);
}

$host    = $parsed['host'];
$port    = $parsed['port'] ?? ($parsed['scheme'] === 'https' ? 443 : 80);
$path    = ($parsed['path'] ?? '/') . (isset($parsed['query']) ? '?' . $parsed['query'] : '');
$isHttps = $parsed['scheme'] === 'https';
$target  = ($isHttps ? 'ssl://' : '') . $host . ':' . $port;

$body    = 'message=' . urlencode($message);
$request = "POST $path HTTP/1.1\r\n"
         . "Host: $host:$port\r\n"
         . "Content-Type: application/x-www-form-urlencoded\r\n"
         . "Content-Length: " . strlen($body) . "\r\n"
         . "Accept: text/event-stream\r\n"
         . "Connection: close\r\n"
         . "\r\n"
         . $body;

// ── Result collector ───────────────────────────────────────────────────────

$results = [];

// ── Load test ─────────────────────────────────────────────────────────────

$hr = str_repeat('─', 80);
echo "\nTaphra SSE Load Test\n$hr\n";
printf("URL:         %s\n", $url);
printf("Message:     %s\n", $message);
printf("Concurrency: %d concurrent connections\n", $concurrency);
printf("Total:       %d requests\n", $requests);
printf("Timeout:     %d s per connection\n", $timeout);
echo $hr . "\n";

$dispatched = 0;
$sockets    = [];    // ['socket'=>resource, 'id'=>int, 't0'=>float, 'ttff'=>null|float, 'done'=>false, 'error'=>null]

while ($dispatched < $requests || !empty($sockets)) {

    // Open new connections up to concurrency limit
    while (count($sockets) < $concurrency && $dispatched < $requests) {
        $id = ++$dispatched;
        $t0 = microtime(true);

        $ctx = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
        $sock = @stream_socket_client($target, $errno, $errstr, 5, STREAM_CLIENT_CONNECT, $ctx);

        if (!$sock) {
            $results[] = ['id' => $id, 'error' => "connect: $errstr ($errno)", 'ttff_ms' => null, 'total_ms' => null, 'chunks' => 0];
            echo "  [$id] ERROR: $errstr ($errno)\n";
            continue;
        }

        stream_set_blocking($sock, false);
        stream_set_timeout($sock, $timeout);
        fwrite($sock, $request);

        $sockets[] = ['socket' => $sock, 'id' => $id, 't0' => $t0, 'ttff' => null, 'done' => false, 'error' => null, 'chunks' => 0, 'buf' => ''];
        printf("  [%2d] Opened connection\n", $id);
    }

    if (empty($sockets)) {
        break;
    }

    // Poll all open sockets
    $read = array_column($sockets, 'socket');
    $write = null;
    $except = null;
    $changed = @stream_select($read, $write, $except, 0, 100000);   // 100 ms

    if ($changed === false) {
        break;
    }

    foreach ($sockets as $idx => &$conn) {
        if ($conn['done']) {
            continue;
        }
        if (!in_array($conn['socket'], $read, true)) {
            // Check timeout
            if ((microtime(true) - $conn['t0']) > $timeout) {
                $conn['error'] = 'timeout';
                $conn['done']  = true;
                fclose($conn['socket']);
                printf("  [%2d] TIMEOUT after %d s\n", $conn['id'], $timeout);
            }
            continue;
        }

        $chunk = fread($conn['socket'], 8192);
        if ($chunk === false || feof($conn['socket'])) {
            $conn['done'] = true;
            fclose($conn['socket']);

            $totalMs = (microtime(true) - $conn['t0']) * 1000;
            $results[] = [
                'id'       => $conn['id'],
                'error'    => $conn['error'],
                'ttff_ms'  => $conn['ttff'] !== null ? round(($conn['ttff'] - $conn['t0']) * 1000, 1) : null,
                'total_ms' => round($totalMs, 1),
                'chunks'   => $conn['chunks'],
            ];

            printf("  [%2d] Done  — %.0f ms total, %d SSE chunks, TTFF %.0f ms\n",
                $conn['id'],
                $totalMs,
                $conn['chunks'],
                $conn['ttff'] !== null ? ($conn['ttff'] - $conn['t0']) * 1000 : 0
            );
            continue;
        }

        $conn['buf'] .= $chunk;

        // Count SSE data: lines
        $sseLines = preg_match_all('/^data:/m', $conn['buf']);
        if ($sseLines > 0 && $conn['ttff'] === null) {
            $conn['ttff'] = microtime(true);
        }
        $conn['chunks'] = $sseLines;
    }
    unset($conn);

    // Remove completed sockets
    $sockets = array_values(array_filter($sockets, fn ($c) => !$c['done']));
}

// ── Summary ────────────────────────────────────────────────────────────────

echo "\n$hr\nSummary\n$hr\n";

$errors      = array_filter($results, fn ($r) => $r['error'] !== null);
$successful  = array_filter($results, fn ($r) => $r['error'] === null && $r['ttff_ms'] !== null);

$ttffs   = array_column(array_values($successful), 'ttff_ms');
$totals  = array_column(array_values($successful), 'total_ms');

printf("  Total requests:   %d\n", count($results));
printf("  Successful:       %d\n", count($successful));
printf("  Errors/timeouts:  %d\n", count($errors));

if (!empty($ttffs)) {
    sort($ttffs);
    sort($totals);
    $p50_ttff = $ttffs[(int) (count($ttffs) * 0.5)];
    $p95_ttff = $ttffs[(int) (count($ttffs) * 0.95)];
    $p50_tot  = $totals[(int) (count($totals) * 0.5)];
    $p95_tot  = $totals[(int) (count($totals) * 0.95)];

    printf("\n  Time to first SSE event:\n");
    printf("    p50: %.0f ms\n", $p50_ttff);
    printf("    p95: %.0f ms\n", $p95_ttff);
    printf("    min: %.0f ms  max: %.0f ms\n", min($ttffs), max($ttffs));

    printf("\n  Total stream duration:\n");
    printf("    p50: %.0f ms\n", $p50_tot);
    printf("    p95: %.0f ms\n", $p95_tot);
    printf("    min: %.0f ms  max: %.0f ms\n", min($totals), max($totals));
}

if (!empty($errors)) {
    printf("\n  Errors:\n");
    foreach ($errors as $r) {
        printf("    [%2d] %s\n", $r['id'], $r['error']);
    }
}

echo "\n";
