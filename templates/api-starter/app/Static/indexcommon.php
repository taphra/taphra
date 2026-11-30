<?php
/**
 * Shared boot for every entry point: index.php (web), ../../taphra (CLI) and
 * frankenphp-worker.php. Defines the path constants, loads Composer's
 * autoloader and the framework, then the app's own bootstrap.php.
 */

use Composer\InstalledVersions;
use Taphra\Config;
use Taphra\ErrorHandling;
use Taphra\PrettyErrorsHandler;
use Taphra\TaphraString;
use Taphra\TaphraTimer;

error_reporting(E_ALL);

/**
 * Called by the framework with every error it handles. Uncaught exceptions
 * (an unknown URL among them) end the request, so they always get the app's
 * error page (Views/error404 or error500, without details in production);
 * warnings and notices only show while display_errors is on.
 */
function _app_error_relayer($errorArr) {
    $endsRequest = str_starts_with((string) ($errorArr['errstr'] ?? ''), 'Exception: ')
        || in_array($errorArr['errno'] ?? 0, [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true);
    if (ini_get('display_errors') || $endsRequest) {
        $base      = TaphraString::studlyCaps(APP_HANDLE) . 'ErrorController';
        $appErrCls = (defined('APP_NAMESPACE') && APP_NAMESPACE)
            ? APP_NAMESPACE . '\\Controllers\\' . $base
            : $base;
        (new $appErrCls())->onError($errorArr);
    }
    tphr_log($errorArr['errstr'], $errorArr['errno'], 'Framework');
}

define('SEP',        DIRECTORY_SEPARATOR);
define('APP_PATH',   dirname(__DIR__));
define('APP_HANDLE', basename(APP_PATH));
define('ROOT_PATH',  dirname(__DIR__, 2));

// Composer's autoloader. Honours a custom "vendor-dir" in composer.json and
// the COMPOSER_VENDOR_DIR environment variable.
(static function (): void {
    $vendorDir = getenv('COMPOSER_VENDOR_DIR') ?: 'vendor';
    if ($vendorDir === 'vendor' && !is_file(ROOT_PATH . SEP . 'vendor' . SEP . 'autoload.php')
        && is_file(ROOT_PATH . SEP . 'composer.json')) {
        $json      = json_decode((string) file_get_contents(ROOT_PATH . SEP . 'composer.json'), true);
        $vendorDir = $json['config']['vendor-dir'] ?? 'vendor';
    }
    $isAbsolute = $vendorDir[0] === '/' || $vendorDir[0] === '\\' || preg_match('~^[A-Za-z]:[\\\\/]~', $vendorDir) === 1;
    $autoload   = ($isAbsolute ? $vendorDir : ROOT_PATH . SEP . $vendorDir) . SEP . 'autoload.php';
    if (!is_file($autoload)) {
        die('Dependencies not installed. Run: composer install');
    }
    require_once $autoload;
})();

// Where Composer installed the framework (any vendor folder, path or symlinked
// installs included).
$_tphrPath = InstalledVersions::isInstalled('taphra/taphra')
    ? realpath(InstalledVersions::getInstallPath('taphra/taphra') . SEP . 'taphra')
    : false;
define('TPHR_PATH', $_tphrPath ?: '');
unset($_tphrPath);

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

if (TPHR_PATH === '' || !is_file(TPHR_PATH . SEP . 'bootstrap.php')) {
    die('Framework not found. Run: composer install');
}

require_once TPHR_PATH . SEP . 'bootstrap.php';
require_once APP_PATH . SEP . 'bootstrap.php';

ini_set('display_errors', Config::get('app.display_errors', 0));
ini_set('error_reporting', E_ALL);

// The debug error page (with paths and request data) only in development;
// staging and production get the app's error pages and the log.
if (getMode() === TPHR_DEVELOPMENT) {
    PrettyErrorsHandler::getInstance()->register();
} else {
    set_error_handler([ErrorHandling::class, 'customErrorHandler']);
    // In worker mode (FrankenPHP) the shutdown function is registered once
    // at worker boot. Registering it per-request would stack N copies.
    if (!defined('TPHR_WORKER_MODE')) {
        register_shutdown_function([ErrorHandling::class, 'handleShutdown']);
    }
    set_exception_handler([ErrorHandling::class, 'uncaughtExceptionHandler']);
}

// The tmp folder holds the file cache, logs and compiled config. Create it on
// first run; only check in development (a stat call per request is wasteful in prod).
if (getMode() === TPHR_DEVELOPMENT) {
    foreach ([APP_TMP_PATH, APP_FILECACHE_PATH, APP_TMP_PATH . SEP . 'Log'] as $_dir) {
        if (!is_dir($_dir)) {
            @mkdir($_dir, 0775, true);
        }
    }
    unset($_dir);
    if (!is_writable(APP_TMP_PATH)) {
        die('Temporary folder ' . APP_TMP_PATH . ' is not writable. Run: chmod -R 775 app/tmp');
    }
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
