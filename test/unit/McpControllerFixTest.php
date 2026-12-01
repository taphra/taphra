<?php

use PHPUnit\Framework\Attributes\Group;
use Taphra\Ai\Mcp\McpController;
use Taphra\Ai\Mcp\McpHttpTransport;
use Taphra\Ai\Mcp\McpMemorySessionStore;
use Taphra\Ai\Mcp\McpSessionStoreInterface;
use Taphra\Ai\Mcp\McpTool;
use Taphra\Router;
use Taphra\Testing\HttpTestCase;

/** The MCP endpoint under test: one tool, a bearer token, sessions in memory. */
class McpFixEndpointController extends McpController
{
    public const TOKEN = 'mcpfix-token-0123456789abcdef0123456789';

    private static ?McpMemorySessionStore $store = null;

    /** Add two numbers. */
    #[McpTool(name: 'mcpfix_add', description: 'Add two numbers')]
    public function add(array $params): array
    {
        return ['sum' => (int) ($params['a'] ?? 0) + (int) ($params['b'] ?? 0)];
    }

    /** Accept "Authorization: Bearer <TOKEN>" only. */
    protected function authorizeMcp(array $headers): bool
    {
        return McpHttpTransport::bearerTokenMatches($headers, self::TOKEN);
    }

    /** One store for the whole test class, so sessions last from one request to the next. */
    protected function mcpSessionStore(): McpSessionStoreInterface
    {
        return self::$store ??= new McpMemorySessionStore();
    }
}

/**
 * Regression tests for #6: an MCP endpoint can be tested with HttpTestCase,
 * as mcp.md says. McpController read the headers from $_SERVER and the body
 * from php://input, which HttpTestCase does not fill, so every request got
 * 401 (no Authorization) or 400 (empty body). It now reads the PSR-7 request
 * that the PSR-15 entry dispatches; the standard entry is unchanged.
 */
#[Group('unit')]
#[Group('mcp')]
class McpControllerFixTest extends HttpTestCase
{
    /** Route POST, GET and DELETE /mcpfix to the endpoint. */
    public static function setUpBeforeClass(): void
    {
        $router = Router::getInstance();
        foreach (['POST', 'GET', 'DELETE'] as $method) {
            $router->addRoute($method, '/mcpfix', 'mcpfixendpoint/handle');
        }
    }

    /** Do not leak a status or headers into later tests. */
    protected function tearDown(): void
    {
        http_response_code(200);
        \Taphra\RestController::flushPendingHeaders();
        parent::tearDown();
    }

    public function testInitializeReachesTheEndpointWithItsHeadersAndBody(): void
    {
        $response = $this->postJson('/mcpfix', $this->initialize(), $this->auth())
            ->assertOk()
            ->assertHeader('Mcp-Session-Id')
            ->assertJsonPath('result.protocolVersion', '2025-11-25');

        $this->assertNotSame('', $response->getHeader('Mcp-Session-Id'));
    }

    public function testAuthorizeMcpSeesTheRequestHeaders(): void
    {
        $this->postJson('/mcpfix', $this->initialize())
            ->assertUnauthorized()
            ->assertJsonPath('error.code', -32001);
        $this->postJson('/mcpfix', $this->initialize(), ['Authorization' => 'Bearer wrong-token'])
            ->assertUnauthorized();
    }

    public function testASessionCallsAToolAndEnds(): void
    {
        $session = $this->postJson('/mcpfix', $this->initialize(), $this->auth())->getHeader('Mcp-Session-Id');
        $headers = $this->auth() + ['Mcp-Session-Id' => $session];

        $this->postJson('/mcpfix', ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $headers)
            ->assertStatus(202);

        $this->postJson('/mcpfix', [
            'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
            'params'  => ['name' => 'mcpfix_add', 'arguments' => ['a' => 2, 'b' => 3]],
        ], $headers)
            ->assertOk()
            ->assertJsonPath('result.structuredContent.sum', 5);

        $this->get('/mcpfix', $headers)->assertStatus(405);
        $this->delete('/mcpfix', [], $headers)->assertStatus(204);
        $this->postJson('/mcpfix', ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list'], $headers)
            ->assertNotFound();
    }

    public function testTheStandardEntryStillReadsTheSuperglobals(): void
    {
        $saved = $_SERVER;
        $_SERVER['REQUEST_METHOD']     = 'POST';
        $_SERVER['CONTENT_TYPE']       = 'application/json';
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . McpFixEndpointController::TOKEN;
        try {
            ob_start();
            (new McpFixEndpointController())->handle();
            $body = (string) ob_get_clean();
        } finally {
            $_SERVER = $saved;
        }

        // Authorized from $_SERVER; php://input is empty on the command line.
        $this->assertSame(400, http_response_code());
        $this->assertStringContainsString('Parse error', $body);
    }

    /** An initialize request. */
    private function initialize(): array
    {
        return ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-11-25']];
    }

    /** The Authorization header the endpoint accepts. */
    private function auth(): array
    {
        return ['Authorization' => 'Bearer ' . McpFixEndpointController::TOKEN];
    }
}
