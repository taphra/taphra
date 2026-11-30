<?php

use PHPUnit\Framework\TestCase;
use Taphra\Ai\Mcp\McpDiscovery;
use Taphra\Ai\Mcp\McpPrompt;
use Taphra\Ai\Mcp\McpResource;
use Taphra\Ai\Mcp\McpServer;
use Taphra\Ai\Mcp\McpStdioServer;
use Taphra\Ai\Mcp\McpTool;

/**
 * Spec compliance of the MCP server core and the stdio transport
 * (handshake revisions 2025-11-25, 2025-06-18, 2025-03-26, 2024-11-05).
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('mcp')]
class McpServerProtocolTest extends TestCase
{
    private function discovery(): McpDiscovery
    {
        $ctrl = new class {
            #[McpTool(name: 'greet', description: 'Say hello', title: 'Greeter',
                inputSchema: ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
                outputSchema: ['type' => 'object', 'properties' => ['greeting' => ['type' => 'string']]],
                annotations: ['readOnlyHint' => true])]
            public function greet(array $p): array { return ['greeting' => 'Hello ' . ($p['name'] ?? 'World')]; }

            #[McpTool(name: 'plain', description: 'Returns text')]
            public function plain(array $p): string { return "line one\nline two"; }

            #[McpTool(name: 'boom', description: 'Always fails')]
            public function boom(array $p): array { throw new \PDOException('SQLSTATE[42S02]: table secret_db.users missing at /srv/app/x.php'); }

            #[McpTool(name: 'invalid', description: 'Rejects its input')]
            public function invalid(array $p): array { throw new \Taphra\Ai\Mcp\McpToolException('title is required'); }

            #[McpResource(uri: 'res://broken', name: 'Broken', description: 'Fails')]
            public function broken(array $p): string { throw new \RuntimeException('cannot open /etc/secret.conf'); }

            #[McpTool(name: 'noisy', description: 'Prints to stdout')]
            public function noisy(array $p): string { echo "stray output"; return 'ok'; }

            #[McpTool(name: 'full', description: 'Returns a full MCP result')]
            public function full(array $p): array { return ['content' => [['type' => 'text', 'text' => 'custom']], 'isError' => false]; }

            #[McpResource(uri: 'res://info', name: 'Info', description: 'Info text', mimeType: 'text/plain')]
            public function info(array $p): string { return 'Taphra'; }

            #[McpResource(uri: 'res://template-shape', name: 'Shape', description: 'Template style')]
            public function shape(array $p): array { return ['contents' => [['type' => 'text', 'text' => '[1,2]']]]; }

            #[McpResource(uri: 'res://data', name: 'Data', description: 'Array data')]
            public function data(array $p): array { return ['a' => 1]; }

            #[McpPrompt(name: 'welcome', description: 'Welcome prompt')]
            public function welcome(array $p): string { return 'Welcome!'; }

            #[McpPrompt(name: 'summarise', description: 'Template style prompt',
                arguments: [['name' => 'id', 'description' => 'Post id', 'required' => true]])]
            public function summarise(array $p): array
            {
                return ['messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Summarise ' . $p['id']]]]]];
            }
        };

        return (new McpDiscovery())->discover($ctrl);
    }

    private function request(McpServer $s, string $method, array $params = [], int|string $id = 1): array
    {
        $r = $s->handleMessage(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params]);
        $this->assertIsArray($r);
        return json_decode($s->encode($r), true);
    }

    // ── Notifications and responses ───────────────────────────────────────────

    public function testNotificationsGetNoResponse(): void
    {
        $s = new McpServer($this->discovery());
        $this->assertNull($s->handleMessage(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']));
        $this->assertNull($s->handleMessage(['jsonrpc' => '2.0', 'method' => 'notifications/cancelled', 'params' => ['requestId' => 1]]));
        // Even an unknown notification must not be answered.
        $this->assertNull($s->handleMessage(['jsonrpc' => '2.0', 'method' => 'no/such/thing']));
        $this->assertTrue($s->isInitialized());
    }

    public function testClientResponsesGetNoResponse(): void
    {
        $s = new McpServer($this->discovery());
        $this->assertNull($s->handleMessage(['jsonrpc' => '2.0', 'id' => 5, 'result' => []]));
        $this->assertNull($s->handleMessage(['jsonrpc' => '2.0', 'id' => 6, 'error' => ['code' => 1, 'message' => 'x']]));
    }

    // ── Error codes ───────────────────────────────────────────────────────────

    public function testPingReturnsEmptyObject(): void
    {
        $s    = new McpServer($this->discovery());
        $json = $s->handleJson('{"jsonrpc":"2.0","id":7,"method":"ping"}');
        $this->assertSame('{"jsonrpc":"2.0","id":7,"result":{}}', $json);
    }

    public function testUnknownMethodIsMethodNotFound(): void
    {
        $r = $this->request(new McpServer($this->discovery()), 'completely/unknown');
        $this->assertSame(-32601, $r['error']['code']);
    }

    public function testServerDiscoverProbeGetsMethodNotFound(): void
    {
        $r = $this->request(new McpServer($this->discovery()), 'server/discover');
        $this->assertSame(-32601, $r['error']['code']);
    }

    public function testParseErrorAndInvalidRequest(): void
    {
        $s = new McpServer($this->discovery());
        $parse = json_decode($s->handleJson('{not json'), true);
        $this->assertSame(-32700, $parse['error']['code']);
        $this->assertNull($parse['id']);

        $invalid = json_decode($s->handleJson('{"id":3,"method":"ping"}'), true);
        $this->assertSame(-32600, $invalid['error']['code']);
        $this->assertSame(3, $invalid['id']);
    }

    public function testBatchReturnsArrayOfResponsesAndSkipsNotifications(): void
    {
        $s = new McpServer($this->discovery());
        $out = json_decode($s->handleJson('[{"jsonrpc":"2.0","id":1,"method":"ping"},{"jsonrpc":"2.0","method":"notifications/initialized"},{"jsonrpc":"2.0","id":2,"method":"ping"}]'), true);
        $this->assertCount(2, $out);
        $this->assertSame([1, 2], array_column($out, 'id'));
    }

    // ── initialize ────────────────────────────────────────────────────────────

    public static function versions(): array
    {
        return [['2025-11-25'], ['2025-06-18'], ['2025-03-26'], ['2024-11-05']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('versions')]
    public function testInitializeEchoesSupportedVersion(string $version): void
    {
        $s = new McpServer($this->discovery());
        $r = $this->request($s, 'initialize', ['protocolVersion' => $version, 'capabilities' => [], 'clientInfo' => ['name' => 't', 'version' => '1']]);
        $this->assertSame($version, $r['result']['protocolVersion']);
        $this->assertSame($version, $s->protocolVersion());
    }

    public function testInitializeAnswersLatestForUnknownVersion(): void
    {
        $r = $this->request(new McpServer($this->discovery()), 'initialize', ['protocolVersion' => '1999-01-01']);
        $this->assertSame(McpServer::LATEST_PROTOCOL_VERSION, $r['result']['protocolVersion']);
    }

    public function testInitializeCapabilitiesAndServerInfo(): void
    {
        $s    = new McpServer($this->discovery(), ['name' => 'demo', 'version' => '2.0', 'instructions' => 'Use greet.']);
        $r    = $this->request($s, 'initialize', ['protocolVersion' => '2025-06-18']);
        $caps = $r['result']['capabilities'];
        $this->assertSame(['listChanged' => false], $caps['tools']);
        $this->assertArrayHasKey('resources', $caps);
        $this->assertArrayHasKey('prompts', $caps);
        $this->assertSame(['name' => 'demo', 'version' => '2.0'], $r['result']['serverInfo']);
        $this->assertSame('Use greet.', $r['result']['instructions']);
    }

    public function testEmptyServerDeclaresEmptyCapabilitiesObject(): void
    {
        $s    = new McpServer(new McpDiscovery());
        $json = $s->handleJson('{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18"}}');
        $this->assertStringContainsString('"capabilities":{}', $json);
    }

    // ── tools ─────────────────────────────────────────────────────────────────

    public function testToolsListCarriesSchemasTitleAndAnnotations(): void
    {
        $r     = $this->request(new McpServer($this->discovery()), 'tools/list');
        $tools = array_column($r['result']['tools'], null, 'name');
        $this->assertSame('Greeter', $tools['greet']['title']);
        $this->assertSame('object', $tools['greet']['outputSchema']['type']);
        $this->assertTrue($tools['greet']['annotations']['readOnlyHint']);
        $this->assertSame('object', $tools['plain']['inputSchema']['type']);
        $this->assertArrayNotHasKey('_handler', $tools['greet']);
    }

    public function testToolsCallAssocResultHasStructuredContentAndText(): void
    {
        $r = $this->request(new McpServer($this->discovery()), 'tools/call', ['name' => 'greet', 'arguments' => ['name' => 'Ada']]);
        $this->assertFalse($r['result']['isError']);
        $this->assertSame(['greeting' => 'Hello Ada'], $r['result']['structuredContent']);
        $this->assertSame('{"greeting":"Hello Ada"}', $r['result']['content'][0]['text']);
    }

    public function testToolsCallWithOldProtocolOmitsStructuredContent(): void
    {
        $s = new McpServer($this->discovery());
        $this->request($s, 'initialize', ['protocolVersion' => '2024-11-05']);
        $r = $this->request($s, 'tools/call', ['name' => 'greet', 'arguments' => []]);
        $this->assertArrayNotHasKey('structuredContent', $r['result']);
        $tools = $this->request($s, 'tools/list')['result']['tools'];
        $this->assertArrayNotHasKey('outputSchema', $tools[0]);
    }

    public function testToolHandlerExceptionBecomesGenericIsErrorResultAndIsLogged(): void
    {
        $logged = [];
        $s = new McpServer($this->discovery(), ['error_logger' => function (\Throwable $e) use (&$logged) { $logged[] = $e->getMessage(); }]);
        $r = $this->request($s, 'tools/call', ['name' => 'boom']);

        $this->assertArrayNotHasKey('error', $r);
        $this->assertTrue($r['result']['isError']);
        $this->assertSame(McpServer::GENERIC_TOOL_ERROR, $r['result']['content'][0]['text']);
        $this->assertStringNotContainsString('secret_db', json_encode($r));
        $this->assertSame(['SQLSTATE[42S02]: table secret_db.users missing at /srv/app/x.php'], $logged);
    }

    public function testMcpToolExceptionMessageReachesTheClient(): void
    {
        $logged = [];
        $s = new McpServer($this->discovery(), ['error_logger' => function (\Throwable $e) use (&$logged) { $logged[] = $e; }]);
        $r = $this->request($s, 'tools/call', ['name' => 'invalid']);

        $this->assertTrue($r['result']['isError']);
        $this->assertSame('title is required', $r['result']['content'][0]['text']);
        $this->assertSame([], $logged);
    }

    public function testInternalErrorsDoNotRevealExceptionText(): void
    {
        $logged = [];
        $s = new McpServer($this->discovery(), ['error_logger' => function (\Throwable $e) use (&$logged) { $logged[] = $e->getMessage(); }]);
        $r = $this->request($s, 'resources/read', ['uri' => 'res://broken']);

        $this->assertSame(-32603, $r['error']['code']);
        $this->assertSame(McpServer::GENERIC_INTERNAL_ERROR, $r['error']['message']);
        $this->assertStringNotContainsString('/etc/secret.conf', json_encode($r));
        $this->assertSame(['cannot open /etc/secret.conf'], $logged);
    }

    public function testUnknownToolIsInvalidParams(): void
    {
        $r = $this->request(new McpServer($this->discovery()), 'tools/call', ['name' => 'nope']);
        $this->assertSame(-32602, $r['error']['code']);
    }

    public function testFullMcpResultPassesThrough(): void
    {
        $r = $this->request(new McpServer($this->discovery()), 'tools/call', ['name' => 'full']);
        $this->assertSame('custom', $r['result']['content'][0]['text']);
    }

    public function testCollectionResultIsConvertedToArray(): void
    {
        $ctrl = new class {
            #[McpTool(name: 'rows', description: 'rows')]
            public function rows(array $p): object
            {
                return new class implements \IteratorAggregate {
                    public function toArray(): array { return [['id' => 1], ['id' => 2]]; }
                    public function getIterator(): \Iterator { return new \ArrayIterator($this->toArray()); }
                };
            }
        };
        $s = new McpServer((new McpDiscovery())->discover($ctrl));
        $r = $this->request($s, 'tools/call', ['name' => 'rows']);
        $this->assertSame('[{"id":1},{"id":2}]', $r['result']['content'][0]['text']);
    }

    // ── pagination ────────────────────────────────────────────────────────────

    public function testToolsListPaginatesWithOpaqueCursor(): void
    {
        $s     = new McpServer($this->discovery(), ['page_size' => 2]);
        $first = $this->request($s, 'tools/list');
        $this->assertCount(2, $first['result']['tools']);
        $this->assertArrayHasKey('nextCursor', $first['result']);

        $names  = array_column($first['result']['tools'], 'name');
        $cursor = $first['result']['nextCursor'];
        while ($cursor !== null) {
            $page   = $this->request($s, 'tools/list', ['cursor' => $cursor]);
            $names  = array_merge($names, array_column($page['result']['tools'], 'name'));
            $cursor = $page['result']['nextCursor'] ?? null;
        }
        $this->assertSame(['greet', 'plain', 'boom', 'invalid', 'noisy', 'full'], $names);
    }

    public function testInvalidCursorIsInvalidParams(): void
    {
        $r = $this->request(new McpServer($this->discovery()), 'tools/list', ['cursor' => 'garbage!']);
        $this->assertSame(-32602, $r['error']['code']);
    }

    // ── resources ─────────────────────────────────────────────────────────────

    public function testResourcesReadNormalisesContents(): void
    {
        $s = new McpServer($this->discovery());

        $text = $this->request($s, 'resources/read', ['uri' => 'res://info']);
        $this->assertSame([['uri' => 'res://info', 'mimeType' => 'text/plain', 'text' => 'Taphra']], $text['result']['contents']);

        $shape = $this->request($s, 'resources/read', ['uri' => 'res://template-shape']);
        $this->assertSame([['uri' => 'res://template-shape', 'text' => '[1,2]']], $shape['result']['contents']);

        $data = $this->request($s, 'resources/read', ['uri' => 'res://data']);
        $this->assertSame('application/json', $data['result']['contents'][0]['mimeType']);
        $this->assertSame('{"a":1}', $data['result']['contents'][0]['text']);
    }

    public function testUnknownResourceIsResourceNotFound(): void
    {
        $r = $this->request(new McpServer($this->discovery()), 'resources/read', ['uri' => 'res://missing']);
        $this->assertSame(-32002, $r['error']['code']);
        $this->assertSame('res://missing', $r['error']['data']['uri']);
    }

    public function testResourceTemplatesListIsEmptyList(): void
    {
        $r = $this->request(new McpServer($this->discovery()), 'resources/templates/list');
        $this->assertSame([], $r['result']['resourceTemplates']);
    }

    // ── prompts ───────────────────────────────────────────────────────────────

    public function testPromptsGetUsesContentObjects(): void
    {
        $s = new McpServer($this->discovery());

        $r = $this->request($s, 'prompts/get', ['name' => 'welcome']);
        $this->assertSame([['role' => 'user', 'content' => ['type' => 'text', 'text' => 'Welcome!']]], $r['result']['messages']);

        $r = $this->request($s, 'prompts/get', ['name' => 'summarise', 'arguments' => ['id' => '7']]);
        $this->assertSame(['type' => 'text', 'text' => 'Summarise 7'], $r['result']['messages'][0]['content']);
    }

    public function testPromptsListShowsArgumentsAndMissingArgumentIsInvalidParams(): void
    {
        $s       = new McpServer($this->discovery());
        $prompts = array_column($this->request($s, 'prompts/list')['result']['prompts'], null, 'name');
        $this->assertSame([['name' => 'id', 'description' => 'Post id', 'required' => true]], $prompts['summarise']['arguments']);

        $r = $this->request($s, 'prompts/get', ['name' => 'summarise']);
        $this->assertSame(-32602, $r['error']['code']);

        $r = $this->request($s, 'prompts/get', ['name' => 'unknown']);
        $this->assertSame(-32602, $r['error']['code']);
    }

    // ── stdio transport ───────────────────────────────────────────────────────

    public function testStdioServeAnswersRequestsOnlyAndKeepsStdoutClean(): void
    {
        $in = fopen('php://memory', 'w+');
        fwrite($in, implode("\n", [
            '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18"}}',
            '{"jsonrpc":"2.0","method":"notifications/initialized"}',
            '',
            '{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"noisy"}}',
            '{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"plain"}}',
        ]) . "\n");
        rewind($in);
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');

        (new McpStdioServer($this->discovery()))->serve($in, $out, $err);

        rewind($out);
        $lines = array_values(array_filter(explode("\n", stream_get_contents($out)), 'strlen'));
        $this->assertCount(3, $lines, 'one line per request, none for the notification');
        foreach ($lines as $line) {
            $this->assertIsArray(json_decode($line, true), 'every stdout line is a JSON-RPC message');
        }
        $this->assertSame([1, 2, 3], array_map(fn($l) => json_decode($l, true)['id'], $lines));
        $this->assertSame("line one\nline two", json_decode($lines[2], true)['result']['content'][0]['text']);

        rewind($err);
        $this->assertStringContainsString('stray output', stream_get_contents($err));
    }

    // ── discovery ─────────────────────────────────────────────────────────────

    public function testHandlerKeysDoNotCollideAcrossControllers(): void
    {
        $a = new class {
            #[McpTool(name: 'a_list', description: 'A')]
            public function listItems(array $p): string { return 'from A'; }
        };
        $b = new class {
            #[McpTool(name: 'b_list', description: 'B')]
            public function listItems(array $p): string { return 'from B'; }
        };
        $s = new McpServer((new McpDiscovery())->discover($a)->discover($b));
        $this->assertSame('from A', $this->request($s, 'tools/call', ['name' => 'a_list'])['result']['content'][0]['text']);
        $this->assertSame('from B', $this->request($s, 'tools/call', ['name' => 'b_list'])['result']['content'][0]['text']);
    }

    public function testDuplicateToolNamesFirstWins(): void
    {
        $a = new class {
            #[McpTool(name: 'same', description: 'first')]
            public function one(array $p): string { return 'first'; }
        };
        $b = new class {
            #[McpTool(name: 'same', description: 'second')]
            public function two(array $p): string { return 'second'; }
        };
        $d = (new McpDiscovery())->discover($a)->discover($b);
        $this->assertCount(1, $d->getTools());
        $this->assertNotEmpty($d->skipped());
        $r = $this->request(new McpServer($d), 'tools/call', ['name' => 'same']);
        $this->assertSame('first', $r['result']['content'][0]['text']);
    }

    public function testMergeKeepsHandlersOfAnotherDiscovery(): void
    {
        $inner = (new McpDiscovery())->discover(new class {
            #[McpTool(name: 'inner_tool', description: 'x')]
            public function run(array $p): string { return 'inner'; }
        });
        $outer = (new McpDiscovery())->merge($inner);
        $r = $this->request(new McpServer($outer), 'tools/call', ['name' => 'inner_tool']);
        $this->assertSame('inner', $r['result']['content'][0]['text']);
    }
}
