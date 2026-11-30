<?php
/**
 * FrankenPHP worker entry point.
 *
 * In worker mode FrankenPHP runs the outer scope of this file once (boot) and
 * then calls the handler closure for every request, so the framework, config
 * and routes are loaded once per worker process instead of once per request.
 *
 * Run `php taphra optimize` before starting the workers: the compiled config
 * and routes (app/tmp/tphr_frozen.php) are then loaded once at boot.
 *
 * Point FrankenPHP at it from a Caddyfile: the worker block runs this file in
 * worker mode, and `index` sends every request that is not a file to it
 * (without `index`, clean URLs go to index.php in classic mode):
 *
 *   example.com {
 *       root * /var/www/my-app/app/Static
 *       php_server {
 *           index frankenphp-worker.php
 *           worker {
 *               file /var/www/my-app/app/Static/frankenphp-worker.php
 *           }
 *       }
 *   }
 *
 * Without FrankenPHP (PHP-FPM, `php -S`) the file handles the one request it
 * was called for, like index.php.
 */

// ── Boot-once phase ───────────────────────────────────────────────────────────
// Everything in the outer scope runs exactly once when the FrankenPHP worker
// process starts. Singletons (Router, ConfigManager, Cache) are built here
// and reused for every later request.

// Signal to indexcommon.php that we are in worker mode.
// Effect: register_shutdown_function() is skipped in indexcommon.php;
// we register it ourselves below so it fires once on process exit.
define('TPHR_WORKER_MODE', true);

// indexcommon.php defines all path constants, loads taphra/bootstrap.php,
// loads app/bootstrap.php, sets up error handlers, and runs TaphraTimer::start().
// In worker mode it runs once, at boot.
require_once __DIR__ . '/indexcommon.php';

// Register the shutdown handler once for the entire worker process lifetime,
// in the modes where indexcommon.php would register it per request (all but
// development, which uses the debug error page).
if (getMode() !== TPHR_DEVELOPMENT) {
    register_shutdown_function([\Taphra\ErrorHandling::class, 'handleShutdown']);
}

// ── Per-request handler ───────────────────────────────────────────────────────
// FrankenPHP repopulates $_GET, $_POST, $_COOKIE, $_SERVER, $_FILES, and
// php://input before each call to frankenphp_handle_request(). Static class
// variables and framework singletons persist between requests.

$handler = static function (): void {
    // Reset per-request state so nothing bleeds from one request into the
    // next: timer, request ID, database handles, the Auth driver's user (a
    // JwtAuth token), session, CSP nonce, error bag, parsed Request.
    \Taphra\RequestState::reset();

    try {
        new \Taphra\FrontController();
    } catch (\Throwable $e) {
        // Logged, then the app's error page (404, 405, 500 ...), as on the
        // index.php entry; details only in development.
        \Taphra\ErrorHandling::uncaughtExceptionHandler($e);
    }
};

// ── Worker loop / single-request fallback ────────────────────────────────────

if (function_exists('frankenphp_handle_request')) {
    // FrankenPHP worker mode: loop until the process is asked to stop.
    // Optional explicit GC pass between requests helps with cyclic references
    // in long-lived workers; PHP's reference-counting GC handles most cleanup.
    while (frankenphp_handle_request($handler)) {
        gc_collect_cycles();
    }
} else {
    // Fallback: traditional PHP-FPM / php -S (single request, then exit).
    // Allows the same file to work in both environments without modification.
    $handler();
}
