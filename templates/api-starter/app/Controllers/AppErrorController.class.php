<?php
namespace App\Controllers;

use Taphra\ErrorController;

/**
 * Errors that escape the PSR-15 pipeline (rare: the pipeline turns
 * exceptions into responses itself) are answered as RFC 7807 JSON.
 */
class AppErrorController extends ErrorController
{
    /**
     * Answer the error as application/problem+json with the status
     * resolveHttpCode() works out (500 when unknown) and its standard reason
     * phrase as the title. No error details are sent to the client.
     * In the console the framework's own output (STDERR) is used instead.
     */
    public function onError(array $errorArr): void
    {
        if ($this->runsInConsole()) {
            parent::onError($errorArr);
            return;
        }
        $status = $this->resolveHttpCode($errorArr);
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/problem+json');
        }
        $title = self::reasonPhrase($status);   // 401 Unauthorized, 429 Too Many Requests ...
        echo json_encode(['type' => 'about:blank', 'title' => $title, 'status' => $status, 'detail' => $title]);
    }
}
