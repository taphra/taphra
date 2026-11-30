<?php
namespace App\Controllers;

use Taphra\Config;

/**
 * The HTTP endpoint (MCP Streamable HTTP) for every capability controller
 * registered below, and a liveness probe.
 *
 *   POST   /mcp     JSON-RPC messages; initialize returns an Mcp-Session-Id
 *   GET    /mcp     405: this server opens no server-initiated stream
 *   DELETE /mcp     ends the session named in the Mcp-Session-Id header
 *   GET    /health  {"status":"ok"}
 *
 * Every /mcp request is refused (401) until TAPHRA_MCP_TOKEN (32 bytes or
 * more; composer create-project writes one to .env) is set; clients
 * send it as "Authorization: Bearer <token>". `php taphra mcp:serve` (stdio)
 * finds every MCP controller in this folder by itself and needs no token.
 */
class McpController extends AppMcpController
{
    /**
     * Register the capability controllers this endpoint serves. Add a
     * discover() line for each new MCP controller you want /mcp to offer.
     */
    public function __construct()
    {
        parent::__construct();

        // The capability controllers this endpoint serves.
        $this->discovery->discover(new PostsMcpController());
    }

    /** The name clients see, the same one `php taphra mcp:serve` reports. */
    protected function mcpServerOptions(): array
    {
        return ['name' => (string) Config::get('app.app_name')];
    }

    /**
     * GET /health (routes.yml): answers {"status": "ok"} without a token, for
     * load balancers and container health checks.
     */
    public function health(): string
    {
        return $this->json(['status' => 'ok']);
    }
}
