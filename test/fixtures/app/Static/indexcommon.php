<?php

use Taphra\Config;
use Taphra\ErrorHandling;
use Taphra\PrettyErrorsHandler;
use Taphra\TaphraString;
use Taphra\TaphraTimer;

error_reporting(E_ALL);

function _app_error_relayer($errorArr) {
    if (ini_get('display_errors')) {
        $base      = TaphraString::studlyCaps(APP_HANDLE) . 'ErrorController';
        $appErrCls = (defined('APP_NAMESPACE') && APP_NAMESPACE)
            ? APP_NAMESPACE . '\\Controllers\\' . $base
            : $base;
        (new $appErrCls())->onError($errorArr);
    }
    tphr_log($errorArr['errstr'], $errorArr['errno'], 'Framework');
}

define('SEP',        DIRECTORY_SEPARATOR);
define('APP_HANDLE', basename(realpath(__DIR__ . SEP . '..')));
define('APP_PATH',   realpath(__DIR__ . SEP . '..' . SEP));
// The fixture app lives in test/fixtures/app/ of the framework repository.
define('TPHR_PATH',  realpath(dirname(__DIR__, 4) . SEP . 'taphra'));
define('ROOT_PATH',  realpath(__DIR__ . SEP . '..' . SEP . '..' . SEP));

define('TPHR_PRODUCTION',  'prod');
define('TPHR_STAGING',     'stg');
define('TPHR_DEVELOPMENT', 'dev');
define('DEFAULT_CACHING_METHOD', 'file');
define('DEFAULT_MODE', TPHR_DEVELOPMENT);

define('APP_MDL_PATH',       APP_PATH . SEP . 'Models');
define('APP_CONFIG_PATH',    APP_PATH . SEP . 'Config');
define('APP_CTRL_PATH',      APP_PATH . SEP . 'Controllers');
define('APP_LYT_PATH',       APP_PATH . SEP . 'Layouts');
define('APP_TR_PATH',        APP_PATH . SEP . 'Translations');
define('APP_VIEW_PATH',      APP_PATH . SEP . 'Views');
define('APP_EMAIL_PATH',     APP_VIEW_PATH . SEP . 'Emails');
define('APP_ELEMENT_PATH',   APP_PATH . SEP . 'Elements');
define('APP_TMP_PATH',       APP_PATH . SEP . 'tmp');
define('APP_FILECACHE_PATH', APP_PATH . SEP . 'tmp' . SEP . 'Filecache');

if (!file_exists(TPHR_PATH . '/bootstrap.php')) {
    die('Framework path not found or inaccessible.');
}

require_once TPHR_PATH . SEP . 'bootstrap.php';
require_once realpath(APP_PATH . SEP . 'bootstrap.php');

ini_set('display_errors', Config::get('app.display_errors', 0));
ini_set('error_reporting', E_ALL);

if (getMode() === TPHR_PRODUCTION) {
    set_error_handler([ErrorHandling::class, 'customErrorHandler']);
    // In worker mode (FrankenPHP) the shutdown function is registered once
    // at worker boot. Registering it per-request would stack N copies.
    if (!defined('TPHR_WORKER_MODE')) {
        register_shutdown_function([ErrorHandling::class, 'handleShutdown']);
    }
    set_exception_handler([ErrorHandling::class, 'uncaughtExceptionHandler']);
} else {
    PrettyErrorsHandler::getInstance()->register();
}

// Only check in development — stat syscall on every request is wasteful in prod
if (getMode() === TPHR_DEVELOPMENT && !is_writable(APP_TMP_PATH)) {
    echo 'Temporary folder ' . APP_TMP_PATH . ' not writable.';
    die();
}

TaphraTimer::start('__request__');

// Opt-in request logging for `php taphra debug:request` (set logging.log_requests: true in app.yml)
if (getMode() !== TPHR_PRODUCTION && Config::get('app.logging.log_requests', false)) {
    register_shutdown_function(function () {
        \Taphra\Http\RequestLogMiddleware::writeEntry(
            $_SERVER['REQUEST_METHOD'] ?? 'GET',
            $_SERVER['REQUEST_URI']    ?? '/',
            http_response_code() ?: 200,
            round((microtime(true) - ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true))) * 1000, 2),
            array_filter($_SERVER, fn($k) => str_starts_with($k, 'HTTP_'), ARRAY_FILTER_USE_KEY)
        );
    });
}
