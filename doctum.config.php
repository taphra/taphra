<?php
/**
 * Doctum configuration for Taphra API docs.
 *
 * Generate:  php vendor/bin/doctum.php update doctum.config.php
 * Output:    docs/api/
 */

use Doctum\Doctum;
use Symfony\Component\Finder\Finder;

$srcDir = __DIR__ . '/taphra/src';

$finder = Finder::create()
    ->files()
    ->name('*.php')
    ->in($srcDir)
    // Exclude internal-only sub-directories that are not public API
    ->exclude('Console')       // CLI commands — documented in tutorials
    ->exclude('Http')          // Middleware — documented in tutorials
    ->exclude('Container')     // DI container — standalone use
    ->notName('Registry.php')  // Framework bootstrap internals
;

return new Doctum($finder, [
    'title'                => 'Taphra API Reference',
    'build_dir'            => __DIR__ . '/docs/api',
    'cache_dir'            => __DIR__ . '/docs/api-cache',
    'source_dir'           => $srcDir . '/',
    'default_opened_level' => 2,
]);
