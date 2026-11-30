<?php
namespace App\Controllers;

use Taphra\Ai\Mcp\McpController as BaseMcpController;

/**
 * Base class for the app's MCP endpoint (McpController, /mcp): each subclass
 * has a handle() action, so it is an endpoint of its own. Put your own
 * authorizeMcp() check here. Capability classes (PostsMcpController) extend
 * Controller instead and are registered in McpController.
 */
abstract class AppMcpController extends BaseMcpController
{
}
