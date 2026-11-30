<?php

// PHPUnit runs from test/ but the fixture app's Static/indexcommon.php uses relative paths.
// Change directory temporarily to satisfy those relative require_once calls.
$_origCwd = getcwd();
chdir(__DIR__ . '/fixtures/app/Static');
require_once './indexcommon.php';
chdir($_origCwd);

// Clear the file cache so stale config (databases.yml etc.) is never returned from cache.
// ConfigManager caches YAML in dev mode; tests must always see the current YAML on disk.
array_map('unlink', glob(APP_PATH . '/tmp/Filecache/*'));

// Restore display_errors so PHPUnit can output properly.
// indexcommon.php sets it to app.display_errors (0 in dev). Tests need errors visible.
ini_set('display_errors', 1);
ini_set('error_reporting', E_ALL);

// Restore PHP's native error/exception handlers so PHPUnit can capture test failures.
// Taphra registers its own handlers in indexcommon.php which suppress PHPUnit output.
restore_error_handler();
restore_exception_handler();

// PHPUnit backwards compatibility shim: old tests use PHPUnit_Framework_TestCase
if (!class_exists('PHPUnit_Framework_TestCase') && class_exists('PHPUnit\Framework\TestCase')) {
    class_alias('PHPUnit\Framework\TestCase', 'PHPUnit_Framework_TestCase');
}

