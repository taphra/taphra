<?php

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * The api-starter and mcp-server error controllers titled every status but
 * 403, 404 and 405 "Internal Server Error", a 401 or a 429 included. Each
 * test loads one starter's App\Controllers\AppErrorController, so each runs
 * in its own process.
 */
class AppErrorControllerFixTest extends TestCase
{
    /** @return array<string, mixed> the JSON the controller printed for an uncaught HttpException with $status */
    private static function answer(object $controller, int $status): array
    {
        ob_start();
        $controller->onError(['errno' => $status, 'errstr' => 'Exception: refused', 'context' => [], 'trace' => '']);
        return (array) json_decode((string) ob_get_clean(), true);
    }

    #[RunInSeparateProcess]
    public function testApiStarterTitlesEachStatusWithItsReasonPhrase(): void
    {
        require_once dirname(__DIR__, 2) . '/templates/api-starter/app/Controllers/AppErrorController.class.php';
        $controller = new class extends \App\Controllers\AppErrorController {
            protected function runsInConsole(): bool { return false; }
        };
        foreach ([401 => 'Unauthorized', 404 => 'Not Found', 422 => 'Unprocessable Entity', 429 => 'Too Many Requests', 503 => 'Service Unavailable'] as $status => $title) {
            $problem = self::answer($controller, $status);
            $this->assertSame($status, $problem['status']);
            $this->assertSame($title, $problem['title'], "status $status");
            $this->assertSame($title, $problem['detail']);
        }
    }

    #[RunInSeparateProcess]
    public function testMcpServerNamesEachStatusWithItsReasonPhrase(): void
    {
        require_once dirname(__DIR__, 2) . '/templates/mcp-server/app/Controllers/AppErrorController.class.php';
        $controller = new class extends \App\Controllers\AppErrorController {
            protected function runsInConsole(): bool { return false; }
        };
        foreach ([401 => 'Unauthorized', 429 => 'Too Many Requests', 500 => 'Internal Server Error'] as $status => $title) {
            $error = self::answer($controller, $status);
            $this->assertSame(['error' => $title, 'status' => $status], $error, "status $status");
        }
    }
}
