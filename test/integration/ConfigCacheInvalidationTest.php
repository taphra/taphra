<?php

require_once __DIR__ . '/ScratchApp.php';

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * In staging and production ConfigManager caches each YAML file twice
 * (tmp/config_cache and the app cache). An edited file must be read again at
 * once, whatever its mtime, and optimize:clear / cache:clear must not leave a
 * copy that brings the old values back. Each read is a fresh process, like a
 * request.
 */
#[Group('integration')]
class ConfigCacheInvalidationTest extends TestCase
{
    private ScratchApp $app;

    protected function setUp(): void
    {
        $this->app = new ScratchApp('config-cache');
        $this->setMarker('v1');
    }

    protected function tearDown(): void
    {
        $this->app->remove();
    }

    public function testAnEditIsReadAtOnceInStaging(): void
    {
        $this->assertSame('v1', $this->read());

        // A newer mtime: the old code skipped tmp/config_cache, then served
        // the app cache entry (24 h, no mtime check) and wrote it back.
        $this->setMarker('v2', time() + 5);
        $this->assertSame('v2', $this->read());
    }

    public function testAnEditWithAnOlderMtimeIsReadToo(): void
    {
        $this->assertSame('v1', $this->read());

        // A deploy that keeps the files' own times (rsync -t, tar): the
        // cache file is newer than the YAML, yet the YAML changed.
        $this->setMarker('v2-longer', time() - 3600);
        $this->assertSame('v2-longer', $this->read());
    }

    public function testOptimizeClearDoesNotReviveTheOldConfig(): void
    {
        $this->assertSame('v1', $this->read());
        $this->assertNotSame([], glob($this->app->root . '/app/tmp/config_cache/app_stg.php'));
        $this->assertTrue($this->appCacheHas(), 'the app cache holds app.yml');

        [$out, $code] = $this->app->taphra(['optimize:clear'], ['APP_ENV' => 'stg']);
        $this->assertSame(0, $code, $out);
        $this->assertSame([], glob($this->app->root . '/app/tmp/config_cache/*.php'));
        $this->assertFalse($this->appCacheHas(), 'optimize:clear removes the app cache entries');

        $this->setMarker('v2', time() + 5);
        $this->assertSame('v2', $this->read());
    }

    public function testCacheClearRemovesBothCopies(): void
    {
        $this->assertSame('v1', $this->read());

        [$out, $code] = $this->app->taphra(['cache:clear'], ['APP_ENV' => 'stg']);
        $this->assertSame(0, $code, $out);
        $this->assertSame([], glob($this->app->root . '/app/tmp/config_cache/*.php'));
        $this->assertFalse($this->appCacheHas());
    }

    public function testTheFrozenConfigIsUsedUntilOptimizeRunsAgain(): void
    {
        [$out, $code] = $this->app->taphra(['optimize'], ['APP_ENV' => 'stg']);
        $this->assertSame(0, $code, $out);
        $this->assertSame('v1', $this->read());

        // The frozen file is read without looking at the YAML (no stat per
        // request): an edit waits for the next optimize.
        $this->setMarker('v2', time() + 5);
        $this->assertSame('v1', $this->read());

        [$out, $code] = $this->app->taphra(['optimize'], ['APP_ENV' => 'stg']);
        $this->assertSame(0, $code, $out);
        $this->assertSame('v2', $this->read());

        $this->app->taphra(['optimize:clear'], ['APP_ENV' => 'stg']);
        $this->setMarker('v3', time() + 10);
        $this->assertSame('v3', $this->read());
    }

    // ── helpers ───────────────────────────────────────────────────────────────

    private function read(): string
    {
        [$out, $code] = $this->app->php('echo \Taphra\Config::get("app.marker");', ['APP_ENV' => 'stg']);
        $this->assertSame(0, $code, $out);
        return $out;
    }

    /**
     * Whether the app cache (the skeleton's file cache) holds the entry for
     * the current app.yml. Read from the file, not through a booted app: the
     * boot itself reads app.yml and would write the entry.
     */
    private function appCacheHas(): bool
    {
        $stamp = \Taphra\ConfigManager::sourceStamp($this->app->root . '/app/Config/app.yml');
        $key   = "__Object__taphra_config_stg_app.yml@{$stamp}__ConfigManager";
        return is_file($this->app->root . '/app/tmp/Filecache/' . hash('sha256', 'cache_' . $key));
    }

    /** Put marker: $value under all: in app.yml, optionally with a given mtime. */
    private function setMarker(string $value, ?int $mtime = null): void
    {
        $path = $this->app->root . '/app/Config/app.yml';
        $yaml = preg_replace('~^  marker: .*\n~m', '', $this->app->read('app/Config/app.yml'));
        $yaml = preg_replace('~^all:\n~m', "all:\n  marker: $value\n", (string) $yaml, 1);
        file_put_contents($path, $yaml);
        if ($mtime !== null) {
            touch($path, $mtime);
        }
        clearstatcache();
    }
}
