<?php
namespace App\Controllers;

use Taphra\ErrorController;

/**
 * Error responses for this app are JSON. Only errors that escape a
 * controller reach this class (an unknown URL, for example); in
 * development the debug page shows them instead.
 */
class AppErrorController extends ErrorController
{
    /**
     * Answer the error as {"error": ..., "status": ...} JSON with the status
     * resolveHttpCode() works out (500 when unknown) and its standard reason
     * phrase as the error. No error details are sent to the client. In the console the framework's own output (STDERR) is used instead.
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
            header('Content-Type: application/json; charset=utf-8');
        }
        // The standard reason phrase: 401 Unauthorized, 429 Too Many Requests ...
        echo json_encode(['error' => self::reasonPhrase($status), 'status' => $status]);
    }
}
