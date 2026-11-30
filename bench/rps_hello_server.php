<?php
/**
 * Minimal HTTP server script for the RPS Hello World benchmark.
 *
 * Used exclusively by bench/rps_hello.php via:
 *   php -S localhost:<PORT> bench/rps_hello_server.php
 *
 * Routes:
 *   GET /bench/ping          — readiness probe (no framework boot)
 *   GET /bench/hello         — full Taphra dispatch, no output cache
 *   GET /bench/hello-cached  — full Taphra dispatch, FileCacher output cache
 */

use Taphra\Cache\FileCacher;
use Taphra\Config;

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

// ── Readiness probe ────────────────────────────────────────────────────────
// Answered before the framework boots so the parent process can detect when
// the server is ready without waiting for a full request cycle.
if ($uri === '/bench/ping') {
    header('Content-Type: text/plain');
    echo 'ok';
    return;
}

// ── Bootstrap Taphra ──────────────────────────────────────────────────────
// Use production mode so the PHP-array config cache is active and the
// is_writable() check (dev-only guard) is skipped. Benchmarks should always
// measure production performance.
putenv('APP_ENV=prod');
$_origCwd = getcwd();
chdir(__DIR__ . '/../test/fixtures/app/Static');
require_once './indexcommon.php';
chdir($_origCwd);

restore_error_handler();
restore_exception_handler();

// ── Route ──────────────────────────────────────────────────────────────────

if ($uri === '/bench/cache-clear') {
    $cacher = new FileCacher();
    $cacher->delete('__bench_hello_world__');
    header('Content-Type: text/plain');
    echo 'cleared';
    return;
}

if ($uri === '/bench/hello') {
    header('Content-Type: text/html; charset=utf-8');
    echo hello_render();
    return;
}

if ($uri === '/bench/hello-cached') {
    $cacher = new FileCacher();
    $found  = false;
    $html   = $cacher->read('__bench_hello_world__', $found);
    if (!$found) {
        $html = hello_render();
        $cacher->write('__bench_hello_world__', $html, 300);
    }
    header('Content-Type: text/html; charset=utf-8');
    echo $html;
    return;
}

http_response_code(404);
echo '404 not found';

// ── View renderer ──────────────────────────────────────────────────────────

function hello_render(): string
{
    $name    = htmlspecialchars(Config::get('app.app_name', 'Taphra'), ENT_QUOTES, 'UTF-8');
    $version = '1.0';
    $time    = date('Y-m-d H:i:s');

    ob_start(); ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>Hello World — <?= $name ?></title>
</head>
<body>
  <h1>Hello, World!</h1>
  <p><?= $name ?> v<?= $version ?> &mdash; <?= $time ?></p>
</body>
</html>
<?php
    return ob_get_clean();
}
