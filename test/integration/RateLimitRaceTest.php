<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Parallel requests cannot slip past the limit (re-audit Low 11: 16 of 30
 * parallel requests passed a limit of 5). Thirty processes start at the same
 * moment and each makes one attempt against a FileCacher limit of 5.
 */
#[Group('integration')]
class RateLimitRaceTest extends TestCase
{
    public function testParallelAttemptsAreCountedAtomicallyOnFileCacher(): void
    {
        $dir = sys_get_temp_dir() . '/tphr-race-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $script = $dir . '/attempt.php';
        file_put_contents($script, '<?php
define("APP_HANDLE", "race"); define("SEP", DIRECTORY_SEPARATOR);
define("APP_FILECACHE_PATH", ' . var_export($dir, true) . ');
require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';
$limiter = \Taphra\RateLimiter::using(new \Taphra\Cache\FileCacher(), "race", 5, 60);
while (microtime(true) < (float) $argv[1]) { usleep(100); }
echo $limiter->attempt("client") ? "through" : "blocked";
');

        $start = sprintf('%.6F', microtime(true) + 1.0);
        $procs = [];
        for ($i = 0; $i < 30; $i++) {
            $procs[] = proc_open([PHP_BINARY, $script, $start], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $outs[]  = $pipes;
        }
        $through = 0;
        foreach ($procs as $i => $proc) {
            $out = stream_get_contents($outs[$i][1]) . stream_get_contents($outs[$i][2]);
            fclose($outs[$i][1]);
            fclose($outs[$i][2]);
            proc_close($proc);
            $this->assertContains($out, ['through', 'blocked'], $out);
            $through += $out === 'through' ? 1 : 0;
        }

        foreach (glob($dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($dir);

        $this->assertSame(5, $through);
    }
}
