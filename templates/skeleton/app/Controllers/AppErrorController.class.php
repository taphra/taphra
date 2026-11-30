<?php
namespace App\Controllers;

use Taphra\ErrorController;

/**
 * Receives the errors the framework relays while display_errors is on.
 */
class AppErrorController extends ErrorController
{
    /**
     * Called with the error details (errno, errstr, context, trace). This
     * override only hands them to the framework, which writes to STDERR in
     * the console, answers JSON to JSON clients and otherwise renders the
     * error404 or error500 view. Change it to report errors your own way.
     */
    public function onError(array $errorArr): void
    {
        parent::onError($errorArr);
    }
}
