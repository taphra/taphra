<?php

use PHPUnit\Framework\TestCase;

/**
 * Every exception class of the framework and its packages implements
 * Taphra\TaphraExceptionInterface, so an app can catch all of them at once.
 */
class ExceptionMarkerTest extends TestCase
{
    public function testEveryFrameworkExceptionImplementsTheMarkerInterface(): void
    {
        $root    = dirname(__DIR__, 2);
        $checked = 0;
        foreach (['taphra/src', 'packages/ai/src', 'packages/billing/src', 'packages/container/src', 'packages/crypt/src', 'packages/db/src', 'packages/l10n/src', 'packages/validator/src'] as $dir) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!str_ends_with($file->getFilename(), 'Exception.php')) {
                    continue;
                }
                $code = (string) file_get_contents($file->getPathname());
                if (preg_match('/^namespace\s+([^;]+);/m', $code, $ns) !== 1
                    || preg_match('/^\s*(?:abstract\s+|final\s+)*class\s+(\w+)/m', $code, $cls) !== 1) {
                    continue;
                }
                $class = $ns[1] . '\\' . $cls[1];
                $this->assertTrue(class_exists($class), "$class loads");
                $this->assertTrue(
                    is_subclass_of($class, \Taphra\TaphraExceptionInterface::class),
                    "$class implements Taphra\\TaphraExceptionInterface"
                );
                $checked++;
            }
        }
        $this->assertGreaterThan(20, $checked, 'the scan found the exception classes');
    }

    public function testOneCatchCoversExceptionsOfDifferentBases(): void
    {
        $thrown = [
            new \Taphra\TaphraException('core'),
            new \Taphra\Exceptions\NotFoundException(),
            new \Taphra\Db\DbException('Database Error', 'No values to insert'),
            new \Taphra\Db\RecordNotFoundException('missing'),
            new \Taphra\Ai\AiRateLimitException('slow down'),
            new \Taphra\Cache\InvalidCacheKeyException('bad key'),
            new \Taphra\Container\NotFoundException('no service'),
        ];
        foreach ($thrown as $e) {
            try {
                throw $e;
            } catch (\Taphra\TaphraExceptionInterface $caught) {
                $this->assertSame($e, $caught);
            }
        }
    }

    public function testDbExceptionKeepsTheTechnicalMessageInGetMessage(): void
    {
        $e = new \Taphra\Db\DbException('Database Error', 'No values to insert');
        $this->assertSame('No values to insert', $e->getMessage());
        $this->assertSame('Database Error', $e->getUserMessage());
    }
}
