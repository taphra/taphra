<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Console output and generated code use plain punctuation: no em or en
 * dashes in the strings the commands print or write (comments aside).
 */
#[Group('unit')]
class ConsoleOutputDashTest extends TestCase
{
    public function testCommandsPrintNoEmOrEnDash(): void
    {
        $root  = dirname(__DIR__, 2);
        $files = array_merge(
            [$root . '/taphra/src/Migration.php'],
            self::phpFiles($root . '/taphra/src/Console'),
            ...array_map([self::class, 'phpFiles'], glob($root . '/packages/*/src/Console') ?: [])
        );
        $found = [];
        foreach ($files as $file) {
            foreach (file($file) as $n => $line) {
                $code = ltrim($line);
                if (preg_match('~^(\*|/\*|//|#)~', $code)) {
                    continue; // a comment line, not output
                }
                if (preg_match('/\x{2014}|\x{2013}/u', $line)) {
                    $found[] = substr($file, strlen($root) + 1) . ':' . ($n + 1) . ': ' . trim($line);
                }
            }
        }
        $this->assertSame([], $found);
    }

    /** @return list<string> */
    private static function phpFiles(string $dir): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
            if (str_ends_with($f->getFilename(), '.php')) {
                $files[] = $f->getPathname();
            }
        }
        sort($files);
        return $files;
    }
}
