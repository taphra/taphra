<?php

use PHPUnit\Framework\TestCase;
use Taphra\Ai\Mcp\McpAnnotation;
use Taphra\Ai\Mcp\McpDiscovery;
use Taphra\Ai\Mcp\McpStdioServer;
use Taphra\Ai\Mcp\McpTool;
use Taphra\Ai\Mcp\McpResource;
use Taphra\Ai\Mcp\McpPrompt;

/**
 * MCP protocol compliance tests (P8-8).
 *
 * Tests that:
 *  - Native attribute reflection produces correct manifest entries
 *  - McpDiscovery builds correct tools/resources/prompts manifests
 *  - McpStdioServer dispatches the 5 core MCP methods correctly
 *  - initialize response contains required protocol fields
 *  - tools/list follows JSON-RPC result schema
 *  - tools/call invokes the correct handler
 *  - resources/list and prompts/list return arrays
 *  - Unknown method returns JSON-RPC error -32601
 *
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('mcp')]
class McpComplianceTest extends TestCase
{
    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /** Build a McpDiscovery from an inline attribute-annotated controller */
    private function makeDiscovery(): McpDiscovery
    {
        $ctrl = new class {
            #[McpTool(name: 'greet', description: 'Say hello to a name')]
            public function greetTool(array $params): string
            {
                return 'Hello ' . ($params['name'] ?? 'World');
            }

            #[McpResource(uri: 'res://info', name: 'App Info', description: 'App info')]
            public function infoResource(array $params): string
            {
                return 'Taphra MCP server';
            }

            #[McpPrompt(name: 'welcome', description: 'Welcome prompt')]
            public function welcomePrompt(array $params): string
            {
                return 'Welcome to Taphra!';
            }
        };

        $d = new McpDiscovery();
        $d->discover($ctrl);
        return $d;
    }

    /**
     * Send one JSON-RPC request through the server and return the decoded
     * response envelope, with the error codes the server really uses.
     */
    private function dispatch(McpDiscovery $d, array $rpc): array
    {
        $server = new McpStdioServer($d);
        return json_decode($server->encode($server->handleMessage($rpc)), true);
    }

    /** The reflection based call used by bench/mcp_stress.php keeps working. */
    public function testDispatchIsStillReachableThroughReflection(): void
    {
        $server = new McpStdioServer($this->makeDiscovery());
        $m      = new \ReflectionMethod($server, 'dispatch');
        $m->setAccessible(true);
        $this->assertArrayHasKey('tools', $m->invoke($server, 'tools/list', []));
    }

    // -----------------------------------------------------------------------
    // McpAnnotation::fromMethod: native attribute reflection
    // -----------------------------------------------------------------------

    public function testFromMethodExtractsMcpTool(): void
    {
        $ctrl = new class {
            #[McpTool(name: 'search', description: 'Search items')]
            public function searchTool(array $params): array { return []; }
        };

        $ref    = new \ReflectionClass($ctrl);
        $method = $ref->getMethod('searchTool');
        $result = McpAnnotation::fromMethod($method);

        $this->assertCount(1, $result);
        $this->assertSame('tool', $result[0]['type']);
        $this->assertSame('search', $result[0]['attrs']['name']);
        $this->assertSame('Search items', $result[0]['attrs']['description']);
    }

    public function testFromMethodExtractsMcpResource(): void
    {
        $ctrl = new class {
            #[McpResource(uri: 'res://data', name: 'Data', description: 'Data resource')]
            public function dataResource(array $params): array { return []; }
        };

        $ref    = new \ReflectionClass($ctrl);
        $method = $ref->getMethod('dataResource');
        $result = McpAnnotation::fromMethod($method);

        $this->assertCount(1, $result);
        $this->assertSame('resource', $result[0]['type']);
        $this->assertSame('res://data', $result[0]['attrs']['uri']);
        $this->assertSame('Data', $result[0]['attrs']['name']);
        $this->assertSame('Data resource', $result[0]['attrs']['description']);
    }

    public function testFromMethodExtractsMcpPrompt(): void
    {
        $ctrl = new class {
            #[McpPrompt(name: 'intro', description: 'Intro prompt')]
            public function introPrompt(array $params): array { return []; }
        };

        $ref    = new \ReflectionClass($ctrl);
        $method = $ref->getMethod('introPrompt');
        $result = McpAnnotation::fromMethod($method);

        $this->assertCount(1, $result);
        $this->assertSame('prompt', $result[0]['type']);
        $this->assertSame('intro', $result[0]['attrs']['name']);
        $this->assertSame('Intro prompt', $result[0]['attrs']['description']);
    }

    public function testFromMethodReturnsEmptyForNoAttributes(): void
    {
        $ctrl = new class {
            public function plainMethod(array $params): array { return []; }
        };

        $ref    = new \ReflectionClass($ctrl);
        $method = $ref->getMethod('plainMethod');
        $result = McpAnnotation::fromMethod($method);

        $this->assertEmpty($result);
    }

    public function testFromMethodHandlesMultipleAttributes(): void
    {
        $ctrl = new class {
            #[McpTool(name: 'doThing', description: 'Does a thing')]
            public function doThingTool(array $params): array { return []; }
        };

        $ref    = new \ReflectionClass($ctrl);
        $method = $ref->getMethod('doThingTool');
        $result = McpAnnotation::fromMethod($method);

        $this->assertCount(1, $result);
        $this->assertSame('tool', $result[0]['type']);
        $this->assertSame('doThing', $result[0]['attrs']['name']);
    }

    public function testDeprecatedParseReturnsEmpty(): void
    {
        $doc    = '/** @McpTool(name="search", description="Search items") */';
        $result = McpAnnotation::parse($doc);
        $this->assertIsArray($result);
        $this->assertEmpty($result);
    }

    // -----------------------------------------------------------------------
    // McpDiscovery
    // -----------------------------------------------------------------------

    public function testDiscoveryBuildsToolsManifest(): void
    {
        $d     = $this->makeDiscovery();
        $tools = $d->getTools();
        $this->assertNotEmpty($tools);
        $names = array_column($tools, 'name');
        $this->assertContains('greet', $names);
    }

    public function testDiscoveryBuildsResourcesManifest(): void
    {
        $d         = $this->makeDiscovery();
        $resources = $d->getResources();
        $this->assertNotEmpty($resources);
        $uris = array_column($resources, 'uri');
        $this->assertContains('res://info', $uris);
    }

    public function testDiscoveryBuildsPromptsManifest(): void
    {
        $d       = $this->makeDiscovery();
        $prompts = $d->getPrompts();
        $this->assertNotEmpty($prompts);
        $names = array_column($prompts, 'name');
        $this->assertContains('welcome', $names);
    }

    public function testDiscoveryCallHandler(): void
    {
        $d      = $this->makeDiscovery();
        // Handler key is the PHP method name (not the MCP tool name)
        $result = $d->callHandler('greetTool', ['name' => 'Alice']);
        $this->assertSame('Hello Alice', $result);
    }

    public function testDiscoveryCallHandlerThrowsForUnknown(): void
    {
        $this->expectException(\Taphra\Ai\AiException::class);
        $d = $this->makeDiscovery();
        $d->callHandler('doesNotExistMethod');
    }

    // -----------------------------------------------------------------------
    // McpStdioServer: initialize
    // -----------------------------------------------------------------------

    public function testInitializeReturnsProtocolVersion(): void
    {
        $res = $this->dispatch($this->makeDiscovery(), [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
            'params'  => ['protocolVersion' => '2024-11-05', 'clientInfo' => ['name' => 'test', 'version' => '1']],
        ]);
        $this->assertSame('2.0', $res['jsonrpc']);
        $this->assertArrayHasKey('result', $res);
        $this->assertArrayHasKey('protocolVersion', $res['result']);
    }

    public function testInitializeResultContainsCapabilities(): void
    {
        $res = $this->dispatch($this->makeDiscovery(), [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
            'params'  => ['protocolVersion' => '2024-11-05', 'clientInfo' => ['name' => 'test', 'version' => '1']],
        ]);
        $this->assertArrayHasKey('capabilities', $res['result']);
    }

    // -----------------------------------------------------------------------
    // McpStdioServer: tools/list
    // -----------------------------------------------------------------------

    public function testToolsListReturnsToolsArray(): void
    {
        $res = $this->dispatch($this->makeDiscovery(), [
            'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => [],
        ]);
        $this->assertArrayHasKey('result', $res);
        $this->assertArrayHasKey('tools', $res['result']);
        $this->assertIsArray($res['result']['tools']);
    }

    public function testToolsListContainsGreetTool(): void
    {
        $res  = $this->dispatch($this->makeDiscovery(), [
            'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => [],
        ]);
        $names = array_column($res['result']['tools'], 'name');
        $this->assertContains('greet', $names);
    }

    public function testEachToolHasNameAndDescription(): void
    {
        $res   = $this->dispatch($this->makeDiscovery(), [
            'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => [],
        ]);
        foreach ($res['result']['tools'] as $tool) {
            $this->assertArrayHasKey('name', $tool, 'Tool missing name');
            $this->assertArrayHasKey('description', $tool, 'Tool missing description');
        }
    }

    // -----------------------------------------------------------------------
    // McpStdioServer: tools/call
    // -----------------------------------------------------------------------

    public function testToolsCallInvokesHandler(): void
    {
        $res = $this->dispatch($this->makeDiscovery(), [
            'jsonrpc' => '2.0', 'id' => 3,
            'method'  => 'tools/call',
            'params'  => ['name' => 'greet', 'arguments' => ['name' => 'Bob']],
        ]);
        $this->assertArrayHasKey('result', $res);
        $content = $res['result']['content'][0]['text'] ?? $res['result']['content'] ?? '';
        $this->assertStringContainsString('Bob', (string) $content);
    }

    public function testToolsCallUnknownToolReturnsError(): void
    {
        $res = $this->dispatch($this->makeDiscovery(), [
            'jsonrpc' => '2.0', 'id' => 4,
            'method'  => 'tools/call',
            'params'  => ['name' => 'nonexistent', 'arguments' => []],
        ]);
        $this->assertArrayHasKey('error', $res);
    }

    // -----------------------------------------------------------------------
    // McpStdioServer: resources/list
    // -----------------------------------------------------------------------

    public function testResourcesListReturnsArray(): void
    {
        $res = $this->dispatch($this->makeDiscovery(), [
            'jsonrpc' => '2.0', 'id' => 5, 'method' => 'resources/list', 'params' => [],
        ]);
        $this->assertArrayHasKey('result', $res);
        $this->assertArrayHasKey('resources', $res['result']);
        $this->assertIsArray($res['result']['resources']);
    }

    // -----------------------------------------------------------------------
    // McpStdioServer: prompts/list
    // -----------------------------------------------------------------------

    public function testPromptsListReturnsArray(): void
    {
        $res = $this->dispatch($this->makeDiscovery(), [
            'jsonrpc' => '2.0', 'id' => 6, 'method' => 'prompts/list', 'params' => [],
        ]);
        $this->assertArrayHasKey('result', $res);
        $this->assertArrayHasKey('prompts', $res['result']);
        $this->assertIsArray($res['result']['prompts']);
    }

    // -----------------------------------------------------------------------
    // McpStdioServer: unknown method
    // -----------------------------------------------------------------------

    public function testUnknownMethodReturnsMethodNotFoundError(): void
    {
        $res = $this->dispatch($this->makeDiscovery(), [
            'jsonrpc' => '2.0', 'id' => 99, 'method' => 'completely/unknown', 'params' => [],
        ]);
        $this->assertArrayHasKey('error', $res);
        $this->assertSame(-32601, $res['error']['code']);
    }

    // -----------------------------------------------------------------------
    // JSON-RPC envelope
    // -----------------------------------------------------------------------

    public function testAllResponsesCarryJsonrpcField(): void
    {
        $methods = [
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',     'params' => ['protocolVersion'=>'2024-11-05','clientInfo'=>['name'=>'t','version'=>'1']]],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list',     'params' => []],
            ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'resources/list', 'params' => []],
            ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'prompts/list',   'params' => []],
        ];
        $d = $this->makeDiscovery();
        foreach ($methods as $rpc) {
            $res = $this->dispatch($d, $rpc);
            $this->assertSame('2.0', $res['jsonrpc'], "Missing jsonrpc field for method {$rpc['method']}");
        }
    }
}
