<?php

use PHPUnit\Framework\TestCase;
use Taphra\Config;
use Taphra\Env;
use Taphra\Vite\ViteHelper;

/**
 * .env is read at boot without overriding the real environment, the app key
 * comes from APP_SECRET_KEY, and ViteHelper sees development mode.
 */
class EnvTest extends TestCase
{
    private string $file = '';

    protected function tearDown(): void
    {
        foreach (['TPHR_ENVTEST_REAL', 'TPHR_ENVTEST_NEW', 'TPHR_ENVTEST_QUOTED', 'APP_SECRET_KEY'] as $name) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        }
        if ($this->file !== '' && is_file($this->file)) {
            unlink($this->file);
        }
    }

    public function testParse(): void
    {
        $vars = Env::parse(implode("\n", [
            "\xEF\xBB\xBF# comment",
            'APP_ENV=dev',
            'export MAIL_HOST = smtp.example.com   # trailing comment',
            'NAME="My \"big\" app"',
            'LINES="one\ntwo"',
            "RAW='Hello \$USER # not a comment'",
            'MULTI="first',
            'second"',
            'EMPTY=',
            'URL=https://example.com/#anchor',
            'not a line',
            '1BAD=x',
        ]));

        $this->assertSame([
            'APP_ENV'   => 'dev',
            'MAIL_HOST' => 'smtp.example.com',
            'NAME'      => 'My "big" app',
            'LINES'     => "one\ntwo",
            'RAW'       => 'Hello $USER # not a comment',
            'MULTI'     => "first\nsecond",
            'EMPTY'     => '',
            'URL'       => 'https://example.com/#anchor',
        ], $vars);
    }

    /**
     * Final review: an unclosed quote swallowed every later line, so
     * APP_ENV and APP_SECRET_KEY below it were silently missing.
     */
    public function testAnUnclosedQuoteIsAnErrorThatNamesTheLine(): void
    {
        foreach (["# app\nAPP_NAME=\"unclosed\nAPP_ENV=prod\nAPP_SECRET_KEY=abc\n" => 'line 2: the value of APP_NAME opens a " quote',
                  "A=1\nB=2\nGREETING='Hello\n" => "line 3: the value of GREETING opens a ' quote"] as $content => $message) {
            try {
                Env::parse($content);
                $this->fail('an unclosed quote must be refused');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
        // A quote closed on a later line is still one value.
        $this->assertSame(['A' => "x\ny", 'B' => '2'], Env::parse("A=\"x\ny\"\nB=2\n"));
    }

    public function testLoadNeverOverridesTheRealEnvironment(): void
    {
        putenv('TPHR_ENVTEST_REAL=from-server');
        $this->file = (string) tempnam(sys_get_temp_dir(), 'tphr-env-');
        file_put_contents($this->file, "TPHR_ENVTEST_REAL=from-file\nTPHR_ENVTEST_NEW=from-file\nTPHR_ENVTEST_QUOTED=\"a b\"\n");

        $this->assertSame(2, Env::load($this->file));
        $this->assertSame('from-server', getenv('TPHR_ENVTEST_REAL'));
        $this->assertSame('from-file', getenv('TPHR_ENVTEST_NEW'));
        $this->assertSame('from-file', $_ENV['TPHR_ENVTEST_NEW']);
        $this->assertSame('a b', Env::get('TPHR_ENVTEST_QUOTED'));
        $this->assertSame(0, Env::load($this->file . '.missing'));
    }

    public function testAppKeyComesFromAppSecretKey(): void
    {
        $this->assertSame('none', Config::get('app.key', 'none'));
        putenv('APP_SECRET_KEY=' . str_repeat('ab', 32));
        $this->assertSame(str_repeat('ab', 32), Config::get('app.key'));
        $this->assertSame(str_repeat('ab', 32), config('app.key'));
    }

    public function testViteDetectsDevelopmentMode(): void
    {
        // It compared APP_MODE with the string 'TPHR_DEVELOPMENT', which it
        // never holds, so development never loaded the Vite dev server.
        $saved = $GLOBALS['APP_MODE'] ?? null;
        ViteHelper::configure(['dev_mode' => null]);
        try {
            $GLOBALS['APP_MODE'] = \Taphra\Framework::DEVELOPMENT;
            $this->assertStringContainsString('/@vite/client', ViteHelper::tags('src/main.js'));
            $GLOBALS['APP_MODE'] = \Taphra\Framework::PRODUCTION;
            $this->assertStringNotContainsString('localhost:5173', ViteHelper::asset('src/main.js'));
        } finally {
            if ($saved === null) {
                unset($GLOBALS['APP_MODE']);
            } else {
                $GLOBALS['APP_MODE'] = $saved;
            }
        }
    }
}
