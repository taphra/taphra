<?php
/**
 * MCP Server Stress Test (P10-5)
 *
 * Directly calls McpDiscovery and McpStdioServer dispatch() under load,
 * without needing a running stdio server process.
 *
 * Usage:
 *   php bench/mcp_stress.php
 *   php bench/mcp_stress.php --iterations=1000
 */

$opts       = getopt('', ['iterations:']);
$ITERATIONS = (int) ($opts['iterations'] ?? 500);

// ── Bootstrap ──────────────────────────────────────────────────────────────

$_origCwd = getcwd();
chdir(__DIR__ . '/../test/fixtures/app/Static');
require_once './indexcommon.php';
chdir($_origCwd);
restore_error_handler();
restore_exception_handler();

// ── Minimal MCP controller for the stress test ────────────────────────────

/**
 * Inline test controller — no file I/O needed.
 */
class BenchMcpController extends \Taphra\Ai\Mcp\McpController
{
    #[\Taphra\Ai\Mcp\McpTool(name: 'echo_tool', description: 'Returns the input unchanged')]
    public function echoTool(array $params): array
    {
        return ['echo' => $params['text'] ?? ''];
    }

    #[\Taphra\Ai\Mcp\McpTool(name: 'add_numbers', description: 'Adds two integers')]
    public function addNumbersTool(array $params): array
    {
        return ['result' => (int) ($params['a'] ?? 0) + (int) ($params['b'] ?? 0)];
    }

    #[\Taphra\Ai\Mcp\McpResource(uri: 'bench://data', name: 'Bench Data', description: 'Static benchmark payload')]
    public function benchDataResource(array $params): array
    {
        return [
            'uri'      => 'bench://data',
            'mimeType' => 'application/json',
            'text'     => json_encode(['rows' => range(1, 10)]),
        ];
    }
}

// ── Discovery ─────────────────────────────────────────────────────────────

$discovery = new \Taphra\Ai\Mcp\McpDiscovery();
$discovery->discover(new BenchMcpController());
$server    = new \Taphra\Ai\Mcp\McpStdioServer($discovery);

// Access the private dispatch() method via reflection
$dispatchRef = new \ReflectionMethod($server, 'dispatch');
$dispatchRef->setAccessible(true);

// ── Helpers ────────────────────────────────────────────────────────────────

function mcp_bench(string $name, int $n, callable $fn): void
{
    // Warm-up
    for ($i = 0; $i < max(5, (int) ($n * 0.05)); $i++) { $fn(); }

    $t0 = hrtime(true);
    for ($i = 0; $i < $n; $i++) { $fn(); }
    $elapsed = hrtime(true) - $t0;

    $elapsedMs = $elapsed / 1e6;
    $perUs     = ($elapsed / 1e3) / $n;
    $opsPerSec = (int) ($n / ($elapsedMs / 1000));

    printf("%-40s  %6d iter  %8.2f µs/op  %8d ops/s\n", $name, $n, $perUs, $opsPerSec);
}

$hr = str_repeat('─', 90);
echo "\nTaphra MCP Stress Test — PHP " . PHP_VERSION . "\n$hr\n";
printf("%-40s  %6s       %12s  %12s\n", 'Scenario', 'Iters', 'µs/op', 'ops/sec');
echo $hr . "\n";

// ── Benchmarks ────────────────────────────────────────────────────────────

// 1. Manifest retrieval (tools/list data)
mcp_bench('McpDiscovery::getTools()', $ITERATIONS, function () use ($discovery) {
    $discovery->getTools();
});

// 2. Dispatch: tools/list
mcp_bench('dispatch tools/list', $ITERATIONS, function () use ($dispatchRef, $server) {
    $dispatchRef->invoke($server, 'tools/list', []);
});

// 3. Dispatch: tools/call (echo_tool)
mcp_bench('dispatch tools/call echo_tool', $ITERATIONS, function () use ($dispatchRef, $server) {
    $dispatchRef->invoke($server, 'tools/call', [
        'name'      => 'echo_tool',
        'arguments' => ['text' => 'hello world'],
    ]);
});

// 4. Dispatch: tools/call (add_numbers)
mcp_bench('dispatch tools/call add_numbers', $ITERATIONS, function () use ($dispatchRef, $server) {
    $dispatchRef->invoke($server, 'tools/call', [
        'name'      => 'add_numbers',
        'arguments' => ['a' => 7, 'b' => 13],
    ]);
});

// 5. Dispatch: resources/list
mcp_bench('dispatch resources/list', $ITERATIONS, function () use ($dispatchRef, $server) {
    $dispatchRef->invoke($server, 'resources/list', []);
});

// 6. Dispatch: resources/read
mcp_bench('dispatch resources/read bench://data', $ITERATIONS, function () use ($dispatchRef, $server) {
    $dispatchRef->invoke($server, 'resources/read', ['uri' => 'bench://data']);
});

// 7. Full JSON-RPC round-trip (encode → dispatch → encode response)
mcp_bench('Full JSON-RPC round-trip (echo_tool)', $ITERATIONS, function () use ($dispatchRef, $server) {
    $rpc    = json_encode([
        'jsonrpc' => '2.0',
        'id'      => 1,
        'method'  => 'tools/call',
        'params'  => ['name' => 'echo_tool', 'arguments' => ['text' => 'stress']],
    ]);
    $parsed = json_decode($rpc, true);
    $result = $dispatchRef->invoke($server, $parsed['method'], $parsed['params']);
    json_encode(['jsonrpc' => '2.0', 'id' => $parsed['id'], 'result' => $result]);
});

echo $hr . "\n";
echo "Peak memory: " . number_format(memory_get_peak_usage(true) / 1024, 1) . " KB\n\n";
