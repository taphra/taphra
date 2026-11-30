<?php

use PHPUnit\Framework\TestCase;

/**
 * The global helper functions: the tphr_* logging helpers, their deprecated
 * wa_* names, and the guards that let an app define its own helper first.
 */
class GlobalHelpersTest extends TestCase
{
    public function testLoggingHelpersExistUnderTheirNewNames(): void
    {
        foreach (['tphr_log', 'tphr_dbg', 'tphr_warning', 'tphr_notice', 'tphr_err'] as $fn) {
            $this->assertTrue(function_exists($fn), "$fn() is defined");
        }
    }

    public function testOldLoggingNamesStayAsDeprecatedWrappers(): void
    {
        foreach (['wa_log' => 'tphr_log', 'wa_dbg' => 'tphr_dbg', 'wa_warning' => 'tphr_warning', 'wa_notice' => 'tphr_notice', 'wa_err' => 'tphr_err'] as $old => $new) {
            $this->assertTrue(function_exists($old), "$old() is still defined");
            $doc = (string) (new ReflectionFunction($old))->getDocComment();
            $this->assertStringContainsString('@deprecated', $doc, "$old() is marked deprecated");
            $this->assertStringContainsString($new . '()', $doc, "$old() points at $new()");
        }
    }

    public function testEveryGlobalHelperIsGuardedSoAnAppCanDefineItFirst(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (['taphra/helpers.php', 'taphra/src/helpers.php'] as $file) {
            $src = (string) file_get_contents($root . '/' . $file);
            preg_match_all('/^\s*function\s+&?(\w+)\s*\(/m', $src, $m);
            $this->assertNotEmpty($m[1], "$file defines functions");
            foreach ($m[1] as $fn) {
                $this->assertMatchesRegularExpression(
                    "/if \\(!function_exists\\('" . preg_quote($fn, '/') . "'\\)\\)/",
                    $src,
                    "$file guards $fn() with function_exists()"
                );
            }
        }
    }

    public function testFrameworkHelpersKeepTheirBehaviourWhenAnAppDefinesTheGlobalsFirst(): void
    {
        $root   = dirname(__DIR__, 2);
        $script = <<<'PHP'
<?php
// An app (or symfony/var-dumper) that owns these names before Taphra loads.
class Taphra { public static function who(): string { return 'app'; } }
function e($v) { return 'app-e'; }
function dump(...$v) { echo 'app-dump'; }
function getMode(): string { return 'app-mode'; }
function getInstance() { return 'app-instance'; }
require $argv[1] . '/vendor/autoload.php';
require $argv[1] . '/taphra/bootstrap.php';
$_SESSION['_tphr_old']['name'] = '<b>';
$GLOBALS['APP_MODE'] = 'dev';
echo json_encode([
    'old'      => old('name'),
    'helper_e' => \Taphra\Helpers::e('<i>'),
    'e'        => e('<i>'),
    'mode'     => \Taphra\Framework::mode(),
    'getMode'  => getMode(),
    'class'    => Taphra::who(),
    'instance' => getInstance(),
    'tphr_log' => function_exists('tphr_log'),
]);
PHP;
        $file = tempnam(sys_get_temp_dir(), 'tphr_helpers_');
        file_put_contents($file, $script);
        try {
            $out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' ' . escapeshellarg($root) . ' 2>&1');
        } finally {
            unlink($file);
        }
        $got = json_decode((string) $out, true);
        $this->assertIsArray($got, 'the script ran without errors: ' . $out);
        $this->assertSame('&lt;b&gt;', $got['old'], 'old() escapes with the framework, not the app e()');
        $this->assertSame('&lt;i&gt;', $got['helper_e']);
        $this->assertSame('app-e', $got['e'], "the app's e() is kept");
        $this->assertSame('dev', $got['mode']);
        $this->assertSame('app-mode', $got['getMode'], "the app's getMode() is kept");
        $this->assertSame('app', $got['class'], "the app's class Taphra is kept");
        $this->assertSame('app-instance', $got['instance']);
        $this->assertTrue($got['tphr_log']);
    }

    public function testGlobalTaphraClassIsTheFrameworkSingleton(): void
    {
        $this->assertSame(\Taphra\Framework::getInstance(), Taphra::getInstance());
        $this->assertSame(\Taphra\Framework::getInstance(), getInstance());
        $this->assertSame(\Taphra\Framework::mode(), getMode());
    }
}
