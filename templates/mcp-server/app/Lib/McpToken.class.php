<?php
namespace App\Lib;

/**
 * The token HTTP clients of /mcp send as "Authorization: Bearer <token>":
 * TAPHRA_MCP_TOKEN in the environment or in .env (which app/bootstrap.php
 * reads). The framework refuses every HTTP request while it is missing or
 * shorter than 32 bytes. The stdio server (php taphra mcp:serve) needs none.
 */
final class McpToken
{
    /**
     * Composer post-create-project-cmd: append a new random TAPHRA_MCP_TOKEN
     * to .env unless it has one.
     */
    public static function writeToEnv($event = null): void
    {
        $env     = getcwd() . DIRECTORY_SEPARATOR . '.env';
        $content = is_file($env) ? (string) file_get_contents($env) : '';
        if (preg_match('/^TAPHRA_MCP_TOKEN=\S/m', $content) === 1) {
            return;
        }
        $line = 'TAPHRA_MCP_TOKEN=' . bin2hex(random_bytes(32));
        if (preg_match('/^TAPHRA_MCP_TOKEN=.*$/m', $content) === 1) {
            $content = (string) preg_replace('/^TAPHRA_MCP_TOKEN=.*$/m', $line, $content, 1);
        } else {
            $content .= ($content !== '' && !str_ends_with($content, "\n") ? "\n" : '') . $line . "\n";
        }
        file_put_contents($env, $content);
        @chmod($env, 0600);
        if ($event !== null && method_exists($event, 'getIO')) {
            $event->getIO()->write('  <info>✓</info> TAPHRA_MCP_TOKEN written to .env (the bearer token for /mcp)');
        }
    }
}
