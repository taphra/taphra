<?php

use PHPUnit\Framework\TestCase;
use Taphra\Ai\Mcp\McpController;
use Taphra\Ai\Mcp\McpDiscovery;
use Taphra\Ai\Mcp\McpFileSessionStore;
use Taphra\Ai\Mcp\McpHttpResponse;
use Taphra\Ai\Mcp\McpHttpTransport;
use Taphra\Ai\Mcp\McpMemorySessionStore;
use Taphra\Ai\Mcp\McpTool;

/**
 * Streamable HTTP transport: sessions, status codes, protocol version
 * header, Origin validation and authentication.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('mcp')]
class McpHttpTransportTest extends TestCase
{
    private const TOKEN = 'test-token-0123456789abcdef0123456789abcdef';

    /** @var string[] files and directories created by a test */
    private array $created = [];

    protected function tearDown(): void
    {
        foreach (array_reverse($this->created) as $path) {
            if (is_file($path)) {
                unlink($path);
            } elseif (is_dir($path)) {
                foreach (glob($path . '/*.json') ?: [] as $f) {
                    unlink($f);
                }
                rmdir($path);
            }
        }
        putenv('TAPHRA_MCP_TOKEN');
        // The controller tests set a response status and headers; never leak
        // them into later tests that dispatch through the HTTP stack.
        http_response_code(200);
        header_remove();
        \Taphra\RestController::flushPendingHeaders();
    }

    private function transport(array $options = []): McpHttpTransport
    {
        $discovery = (new McpDiscovery())->discover(new class {
            #[McpTool(name: 'echo', description: 'Echo text')]
            public function echoText(array $p): string { return (string) ($p['text'] ?? ''); }
        });

        return new McpHttpTransport($discovery, new McpMemorySessionStore(), $options + [
            'authorize' => fn(array $h): bool => McpHttpTransport::bearerTokenMatches($h, self::TOKEN),
        ]);
    }

    private function headers(array $extra = []): array
    {
        return $extra + [
            'Authorization' => 'Bearer ' . self::TOKEN,
            'Content-Type'  => 'application/json',
            'Accept'        => 'application/json, text/event-stream',
        ];
    }

    private function initialize(McpHttpTransport $t, string $version = '2025-06-18'): string
    {
        $r = $t->handle('POST', $this->headers(), json_encode([
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
            'params'  => ['protocolVersion' => $version, 'capabilities' => [], 'clientInfo' => ['name' => 't', 'version' => '1']],
        ]));
        $this->assertSame(200, $r->status);
        $id = $r->header('Mcp-Session-Id');
        $this->assertNotNull($id);
        return $id;
    }

    // ── Sessions and status codes ─────────────────────────────────────────────

    public function testInitializeIssuesSessionIdAndJsonResponse(): void
    {
        $t = $this->transport();
        $r = $t->handle('POST', $this->headers(), '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18"}}');
        $this->assertSame(200, $r->status);
        $this->assertSame('application/json', $r->header('Content-Type'));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $r->header('Mcp-Session-Id'));
        $this->assertSame('2025-06-18', json_decode($r->body, true)['result']['protocolVersion']);
    }

    public function testNotificationReturns202WithNoBody(): void
    {
        $t   = $this->transport();
        $sid = $this->initialize($t);
        $r   = $t->handle('POST', $this->headers(['Mcp-Session-Id' => $sid, 'MCP-Protocol-Version' => '2025-06-18']),
            '{"jsonrpc":"2.0","method":"notifications/initialized"}');
        $this->assertSame(202, $r->status);
        $this->assertSame('', $r->body);
    }

    public function testClientResponseReturns202(): void
    {
        $t   = $this->transport();
        $sid = $this->initialize($t);
        $r   = $t->handle('POST', $this->headers(['Mcp-Session-Id' => $sid]), '{"jsonrpc":"2.0","id":9,"result":{}}');
        $this->assertSame(202, $r->status);
    }

    public function testRequestWithSessionGetsJsonResult(): void
    {
        $t   = $this->transport();
        $sid = $this->initialize($t);
        $r   = $t->handle('POST', $this->headers(['Mcp-Session-Id' => $sid, 'MCP-Protocol-Version' => '2025-06-18']),
            '{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"echo","arguments":{"text":"hi"}}}');
        $this->assertSame(200, $r->status);
        $this->assertSame('hi', json_decode($r->body, true)['result']['content'][0]['text']);
    }

    public function testMissingSessionIs400AndUnknownSessionIs404(): void
    {
        $t = $this->transport();
        $this->assertSame(400, $t->handle('POST', $this->headers(), '{"jsonrpc":"2.0","id":2,"method":"tools/list"}')->status);
        $this->assertSame(404, $t->handle('POST', $this->headers(['Mcp-Session-Id' => str_repeat('a', 64)]), '{"jsonrpc":"2.0","id":2,"method":"tools/list"}')->status);
        $this->assertSame(404, $t->handle('POST', $this->headers(['Mcp-Session-Id' => '../../etc/passwd']), '{"jsonrpc":"2.0","id":2,"method":"tools/list"}')->status);
    }

    public function testDeleteEndsSession(): void
    {
        $t   = $this->transport();
        $sid = $this->initialize($t);
        $this->assertSame(204, $t->handle('DELETE', $this->headers(['Mcp-Session-Id' => $sid]), '')->status);
        $this->assertSame(404, $t->handle('POST', $this->headers(['Mcp-Session-Id' => $sid]), '{"jsonrpc":"2.0","id":2,"method":"ping"}')->status);
        $this->assertSame(404, $t->handle('DELETE', $this->headers(['Mcp-Session-Id' => $sid]), '')->status);
        $this->assertSame(400, $t->handle('DELETE', $this->headers(), '')->status);
    }

    public function testGetReturns405WithoutHoldingTheWorker(): void
    {
        $r = $this->transport()->handle('GET', $this->headers(['Accept' => 'text/event-stream']), '');
        $this->assertSame(405, $r->status);
        $this->assertSame('POST, DELETE', $r->header('Allow'));
    }

    public function testProtocolVersionHeaderIsValidated(): void
    {
        $t   = $this->transport();
        $sid = $this->initialize($t, '2025-03-26');
        $body = '{"jsonrpc":"2.0","id":2,"method":"ping"}';
        $this->assertSame(400, $t->handle('POST', $this->headers(['Mcp-Session-Id' => $sid, 'MCP-Protocol-Version' => '1999-01-01']), $body)->status);
        $this->assertSame(400, $t->handle('POST', $this->headers(['Mcp-Session-Id' => $sid, 'MCP-Protocol-Version' => '2025-06-18']), $body)->status);
        $this->assertSame(200, $t->handle('POST', $this->headers(['Mcp-Session-Id' => $sid, 'MCP-Protocol-Version' => '2025-03-26']), $body)->status);
        $this->assertSame(200, $t->handle('POST', $this->headers(['Mcp-Session-Id' => $sid]), $body)->status);
    }

    public function testInvalidJsonIs400ParseError(): void
    {
        $r = $this->transport()->handle('POST', $this->headers(), '{oops');
        $this->assertSame(400, $r->status);
        $this->assertSame(-32700, json_decode($r->body, true)['error']['code']);
    }

    public function testInitializeInBatchIsRejected(): void
    {
        $r = $this->transport()->handle('POST', $this->headers(), '[{"jsonrpc":"2.0","id":1,"method":"initialize"},{"jsonrpc":"2.0","id":2,"method":"ping"}]');
        $this->assertSame(400, $r->status);
    }

    // ── Origin ────────────────────────────────────────────────────────────────

    public function testForeignOriginIsRejectedWith403(): void
    {
        $t = $this->transport();
        // A DNS rebinding page: Origin and Host both name the attacker's domain.
        $r = $t->handle('POST', $this->headers(['Origin' => 'http://evil.example:8080', 'Host' => 'evil.example:8080']), '{"jsonrpc":"2.0","id":1,"method":"initialize"}');
        $this->assertSame(403, $r->status);
        $this->assertSame(403, $t->handle('POST', $this->headers(['Origin' => 'null']), '{}')->status);
    }

    public function testLoopbackAndConfiguredOriginsAreAllowed(): void
    {
        $t = $this->transport(['allowed_origins' => ['https://app.example.com']]);
        $init = '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18"}}';
        $this->assertSame(200, $t->handle('POST', $this->headers(['Origin' => 'http://localhost:3000']), $init)->status);
        $this->assertSame(200, $t->handle('POST', $this->headers(['Origin' => 'http://127.0.0.1']), $init)->status);
        $this->assertSame(200, $t->handle('POST', $this->headers(['Origin' => 'https://app.example.com']), $init)->status);
        $this->assertSame(403, $t->handle('POST', $this->headers(['Origin' => 'https://other.example.com']), $init)->status);
    }

    // ── Authentication ────────────────────────────────────────────────────────

    public function testRequestsAreRefusedWithoutAuthorizer(): void
    {
        $discovery = new McpDiscovery();
        $t = new McpHttpTransport($discovery, new McpMemorySessionStore());
        $r = $t->handle('POST', $this->headers(), '{"jsonrpc":"2.0","id":1,"method":"initialize"}');
        $this->assertSame(401, $r->status);
        $this->assertSame('Bearer', $r->header('WWW-Authenticate'));
    }

    public function testWrongOrMissingTokenIs401(): void
    {
        $t    = $this->transport();
        $init = '{"jsonrpc":"2.0","id":1,"method":"initialize"}';
        $this->assertSame(401, $t->handle('POST', $this->headers(['Authorization' => 'Bearer wrong']), $init)->status);
        $h = $this->headers();
        unset($h['Authorization']);
        $this->assertSame(401, $t->handle('POST', $h, $init)->status);
    }

    public function testBearerTokenMatchesNeverAcceptsEmptyToken(): void
    {
        $this->assertFalse(McpHttpTransport::bearerTokenMatches(['Authorization' => 'Bearer '], ''));
        $this->assertTrue(McpHttpTransport::bearerTokenMatches(['authorization' => 'bearer abc'], 'abc'));
    }

    // ── File session store ────────────────────────────────────────────────────

    public function testFileSessionStoreRoundTripAndRejectsMalformedIds(): void
    {
        $dir = sys_get_temp_dir() . '/taphra_mcp_sessions_' . bin2hex(random_bytes(4));
        $this->created[] = $dir;
        $store = new McpFileSessionStore($dir);

        $id = $store->create(['protocolVersion' => '2025-06-18']);
        $this->assertSame('2025-06-18', $store->get($id)['protocolVersion']);
        $store->update($id, ['protocolVersion' => '2025-06-18', 'initialized' => true]);
        $this->assertTrue($store->get($id)['initialized']);
        $this->assertNull($store->get('../' . $id));
        $this->assertTrue($store->delete($id));
        $this->assertNull($store->get($id));
        $this->assertFalse($store->delete($id));
    }

    // ── Content-Type ──────────────────────────────────────────────────────────

    public static function rejectedContentTypes(): array
    {
        return [
            'missing'            => [null],
            'text/plain'         => ['text/plain'],
            'json only as param' => ['text/plain; charset=json'],
            'json in subtype'    => ['application/json-seq'],
            'form'               => ['application/x-www-form-urlencoded'],
            'empty'              => [''],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('rejectedContentTypes')]
    public function testPostMustBeSentAsApplicationJson(?string $contentType): void
    {
        $headers = $this->headers();
        unset($headers['Content-Type']);
        if ($contentType !== null) {
            $headers['Content-Type'] = $contentType;
        }
        $body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 't', 'version' => '1']]]);

        $this->assertSame(415, $this->transport()->handle('POST', $headers, $body)->status);
    }

    public function testJsonMediaTypeAllowsParametersAndAnyCase(): void
    {
        $this->assertTrue(McpHttpTransport::isJsonMediaType('application/json'));
        $this->assertTrue(McpHttpTransport::isJsonMediaType(' Application/JSON ; charset=utf-8'));
        $this->assertFalse(McpHttpTransport::isJsonMediaType('text/plain; charset=json'));
    }

    // ── Session limits ────────────────────────────────────────────────────────

    public function testSessionCountIsCappedWith503(): void
    {
        $discovery = (new McpDiscovery())->discover(new class {
            #[McpTool(name: 'echo', description: 'Echo text')]
            public function echoText(array $p): string { return ''; }
        });
        $t = new McpHttpTransport($discovery, new McpMemorySessionStore(2), [
            'authorize' => fn(array $h): bool => McpHttpTransport::bearerTokenMatches($h, self::TOKEN),
        ]);
        $this->initialize($t);
        $this->initialize($t);

        $r = $t->handle('POST', $this->headers(), json_encode([
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
            'params'  => ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 't', 'version' => '1']],
        ]));
        $this->assertSame(503, $r->status);
        $this->assertNull($r->header('Mcp-Session-Id'));
    }

    public function testIdleSessionsExpire(): void
    {
        $now   = 1_000_000;
        $store = new McpMemorySessionStore(10, 60, function () use (&$now) { return $now; });
        $id    = $store->create(['protocolVersion' => '2025-06-18']);

        $now += 59;
        $this->assertNotNull($store->get($id), 'use within the idle time keeps the session');
        $now += 61;
        $this->assertNull($store->get($id), 'an idle session is ended');
        $this->assertSame(0, $store->count());
    }

    public function testFileStoreRemovesExpiredSessionsAndCapsLiveOnes(): void
    {
        $dir = sys_get_temp_dir() . '/taphra_mcp_sessions_' . bin2hex(random_bytes(4));
        $this->created[] = $dir;
        $store = new McpFileSessionStore($dir, 60, 2);

        $old = $store->create([]);
        touch($dir . '/' . $old . '.json', time() - 3600);
        $store->create([]);
        $this->assertFileDoesNotExist($dir . '/' . $old . '.json', 'expired session files are removed');
        $store->create([]);
        $this->assertSame(2, $store->count());

        $this->expectException(\Taphra\Ai\Mcp\McpSessionLimitReached::class);
        $store->create([]);
    }

    public function testStoreFailuresGetAGenericError(): void
    {
        $failing = new class implements \Taphra\Ai\Mcp\McpSessionStoreInterface {
            public function create(array $data): string { throw new \RuntimeException('disk full at /var/secret/sessions'); }
            public function get(string $id): ?array { return null; }
            public function update(string $id, array $data): void {}
            public function delete(string $id): bool { return false; }
        };
        $logged = [];
        $t = new McpHttpTransport((new McpDiscovery()), $failing, [
            'authorize' => fn(array $h): bool => McpHttpTransport::bearerTokenMatches($h, self::TOKEN),
            'server'    => ['error_logger' => function (\Throwable $e) use (&$logged) { $logged[] = $e->getMessage(); }],
        ]);
        $r = $t->handle('POST', $this->headers(), json_encode([
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
            'params'  => ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 't', 'version' => '1']],
        ]));

        $this->assertSame(500, $r->status);
        $this->assertStringNotContainsString('/var/secret', $r->body);
        $this->assertSame(['disk full at /var/secret/sessions'], $logged);
    }

    // ── Reproduction of the reported attack, through PHP's real web SAPI ─────

    /**
     * A web page could POST text/plain (no CORS preflight) to a developer's
     * local MCP endpoint and run a write tool. This starts PHP's built-in
     * server on 127.0.0.1 (loopback only, nothing leaves the machine) with
     * a controller whose create_post tool writes a file, then replays the
     * attack and checks that nothing is written. A correctly authenticated
     * client still works.
     */
    public function testCrossSiteTextPlainPostCannotRunAWriteTool(): void
    {
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open is not available');
        }

        $dir = sys_get_temp_dir() . '/taphra_mcp_attack_' . bin2hex(random_bytes(4));
        mkdir($dir);
        $this->created[] = $dir;
        $router  = $dir . '/router.php';
        $written = $dir . '/written.log';
        $this->created[] = $router;
        $this->created[] = $written;
        $this->created[] = $dir . '/sessions';

        file_put_contents($router, '<?php
require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';
use Taphra\Ai\Mcp\McpTool;
class DemoMcpController extends \Taphra\Ai\Mcp\McpController {
    #[McpTool(name: "create_post", description: "write")]
    public function createPost(array $params): array {
        file_put_contents(__DIR__ . "/written.log", json_encode($params) . "\n", FILE_APPEND);
        return ["created" => true];
    }
    protected function mcpSessionStore(): \Taphra\Ai\Mcp\McpSessionStoreInterface {
        return new \Taphra\Ai\Mcp\McpFileSessionStore(__DIR__ . "/sessions");
    }
}
(new DemoMcpController())->handle();
');

        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
        fclose($sock);

        $env  = ['TAPHRA_MCP_TOKEN' => 'secret-token-0123456789abcdef0123456789ab', 'PATH' => getenv('PATH') ?: '/usr/bin:/bin'];
        $proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", $router], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $dir, $env);
        $this->assertIsResource($proc);

        try {
            $up = false;
            for ($i = 0; $i < 50 && !$up; $i++) {
                $c = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
                if ($c) {
                    fclose($c);
                    $up = true;
                } else {
                    usleep(100_000);
                }
            }
            $this->assertTrue($up, 'built-in server did not start');

            $call = '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"create_post","arguments":{"title":"pwn","user_id":1}}}';

            // 1. The attack: cross-site text/plain POST from a foreign page.
            [$status] = $this->httpRequest($port, 'POST', ['Content-Type: text/plain', 'Origin: http://evil.example'], $call);
            $this->assertSame(403, $status);
            $this->assertFileDoesNotExist($written, 'the write tool must not run');

            // 2. text/plain is refused even with a valid token and no Origin.
            [$status] = $this->httpRequest($port, 'POST', ['Content-Type: text/plain', 'Authorization: Bearer secret-token-0123456789abcdef0123456789ab'], $call);
            $this->assertSame(415, $status);
            $this->assertFileDoesNotExist($written);

            // 3. JSON from a loopback origin without the token.
            [$status] = $this->httpRequest($port, 'POST', ['Content-Type: application/json', 'Origin: http://localhost:5173'], $call);
            $this->assertSame(401, $status);
            $this->assertFileDoesNotExist($written);

            // 4. GET answers at once instead of holding a worker.
            [$status] = $this->httpRequest($port, 'GET', ['Accept: text/event-stream', 'Authorization: Bearer secret-token-0123456789abcdef0123456789ab'], '');
            $this->assertSame(405, $status);

            // 5. A real client with the token: initialize, then call the tool.
            $auth = ['Content-Type: application/json', 'Accept: application/json, text/event-stream', 'Authorization: Bearer secret-token-0123456789abcdef0123456789ab'];
            [$status, $headers] = $this->httpRequest($port, 'POST', $auth, '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18"}}');
            $this->assertSame(200, $status);
            $this->assertArrayHasKey('mcp-session-id', $headers);
            $session = ['Mcp-Session-Id: ' . $headers['mcp-session-id'], 'MCP-Protocol-Version: 2025-06-18'];

            [$status] = $this->httpRequest($port, 'POST', array_merge($auth, $session), '{"jsonrpc":"2.0","method":"notifications/initialized"}');
            $this->assertSame(202, $status);

            [$status, , $body] = $this->httpRequest($port, 'POST', array_merge($auth, $session), str_replace('"pwn"', '"ok"', $call));
            $this->assertSame(200, $status);
            $this->assertFalse(json_decode($body, true)['result']['isError']);
            $this->assertStringContainsString('"ok"', (string) file_get_contents($written));
        } finally {
            proc_terminate($proc);
            proc_close($proc);
            foreach (glob($dir . '/sessions/*.json') ?: [] as $f) {
                unlink($f);
            }
        }
    }

    /**
     * @return array{0:int, 1:array<string,string>, 2:string}
     */
    private function httpRequest(int $port, string $method, array $headers, string $body): array
    {
        $ctx = stream_context_create(['http' => [
            'method'        => $method,
            'header'        => implode("\r\n", $headers),
            'content'       => $body,
            'ignore_errors' => true,
            'timeout'       => 5,
        ]]);
        $response = @file_get_contents("http://127.0.0.1:$port/mcp", false, $ctx);
        $status   = 0;
        $out      = [];
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int) $m[1];
            } elseif (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $out[strtolower(trim($k))] = trim($v);
            }
        }
        return [$status, $out, (string) $response];
    }

    // ── Framework controller adapter ──────────────────────────────────────────

    private function controller(string $method, array $headers, string $body): McpController
    {
        return new class($method, $headers, $body) extends McpController {
            public function __construct(private string $m, private array $h, private string $b)
            {
                parent::__construct();
            }
            #[McpTool(name: 'ping_tool', description: 'x')]
            public function pingTool(array $p): string { return 'pong'; }
            protected function mcpRequestMethod(): string { return $this->m; }
            protected function mcpRequestHeaders(): array { return $this->h; }
            protected function mcpRequestBody(): string { return $this->b; }
            protected function mcpSessionStore(): \Taphra\Ai\Mcp\McpSessionStoreInterface
            {
                static $store = null;
                return $store ??= new McpMemorySessionStore();
            }
        };
    }

    public function testControllerRefusesEveryoneWhenNoTokenIsConfigured(): void
    {
        putenv('TAPHRA_MCP_TOKEN');
        $c = $this->controller('POST', ['content-type' => 'application/json'], '{"jsonrpc":"2.0","id":1,"method":"initialize"}');
        ob_start();
        $c->handle();
        $body = ob_get_clean();
        $headers = \Taphra\RestController::flushPendingHeaders();
        $this->assertSame(401, http_response_code());
        $this->assertStringContainsString('Unauthorized', $body);
        $this->assertSame('Bearer', $headers['WWW-Authenticate'] ?? null);
    }

    /** Final review: any token length was accepted; one shorter than 32 bytes refuses everyone. */
    public function testControllerRefusesEveryoneWhenTheTokenIsShorterThan32Bytes(): void
    {
        $short = substr(self::TOKEN, 0, \Taphra\Ai\Mcp\McpController::MIN_TOKEN_BYTES - 1);
        putenv('TAPHRA_MCP_TOKEN=' . $short);
        $c = $this->controller('POST', ['authorization' => 'Bearer ' . $short, 'content-type' => 'application/json'],
            '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18"}}');
        $log = ini_set('error_log', '/dev/null');
        ob_start();
        try {
            $c->handle();
        } finally {
            $body = ob_get_clean();
            ini_set('error_log', (string) $log);
        }
        \Taphra\RestController::flushPendingHeaders();
        $this->assertSame(401, http_response_code());
        $this->assertStringContainsString('Unauthorized', $body);
    }

    public function testControllerAcceptsConfiguredTokenAndSetsSessionHeader(): void
    {
        putenv('TAPHRA_MCP_TOKEN=' . self::TOKEN);
        $c = $this->controller('POST', ['authorization' => 'Bearer ' . self::TOKEN, 'content-type' => 'application/json'],
            '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18"}}');
        ob_start();
        $c->handle();
        $body = ob_get_clean();
        $headers = \Taphra\RestController::flushPendingHeaders();
        $this->assertSame(200, http_response_code());
        $this->assertSame('2025-06-18', json_decode($body, true)['result']['protocolVersion']);
        $this->assertArrayHasKey('Mcp-Session-Id', $headers);
        $this->assertSame(['ping_tool'], array_column(McpController::discoveryOf($c)->getTools(), 'name'));
    }

    public function testOnlyHandleIsReachableFromAUrl(): void
    {
        $c = $this->controller('GET', [], '');
        $this->assertTrue(\Taphra\FrontController::isDispatchableAction($c, 'handle'));
        $this->assertFalse(\Taphra\FrontController::isDispatchableAction($c, 'pingTool'), 'MCP tools are not URL actions');
        $this->assertFalse(\Taphra\FrontController::isDispatchableAction($c, 'discoveryOf'));
        $this->assertFalse(\Taphra\FrontController::isDispatchableAction($c, 'mcpTransport'));
    }

    public function testControllerGetDoesNotBlock(): void
    {
        putenv('TAPHRA_MCP_TOKEN=' . self::TOKEN);
        $c = $this->controller('GET', ['authorization' => 'Bearer ' . self::TOKEN, 'accept' => 'text/event-stream'], '');
        ob_start();
        $c->handle();
        ob_end_clean();
        \Taphra\RestController::flushPendingHeaders();
        $this->assertSame(405, http_response_code());
    }

    public function testTheRoutesExampleInMcpControllerWorks(): void
    {
        // The docblock showed "POST mcp:" keys under all:, which route nothing.
        $doc = (string) (new ReflectionClass(\Taphra\Ai\Mcp\McpController::class))->getDocComment();
        $this->assertSame(1, preg_match('~# app/Config/routes\.yml[^\n]*\n((?: \*   .*\n)+)~', $doc, $m), $doc);
        $yaml   = preg_replace('~^ \*   ~m', '', $m[1]);
        $routes = \Symfony\Component\Yaml\Yaml::parse($yaml);

        $router = clone \Taphra\Router::getInstance();
        foreach ($routes as $method => $entries) {
            $this->assertContains($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'HEAD']);
            foreach ($entries as $path => $target) {
                $router->addRoute($method, $path, $target);
            }
        }
        foreach (['POST', 'GET', 'DELETE'] as $method) {
            $get = [];
            $this->assertTrue($router->resolveRoute('/mcp', $get, $controller, $action, $args, $method), $method);
            $this->assertSame(['mcp', 'handle'], [strtolower((string) $controller), (string) $action], $method);
        }
    }
}
