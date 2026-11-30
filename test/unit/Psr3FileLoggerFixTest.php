<?php

use PHPUnit\Framework\TestCase;
use Taphra\Logger;
use Taphra\Logger\AbstractLogger;
use Taphra\Logger\Psr3FileLogger;

class Psr3FileLoggerFixCapture extends AbstractLogger
{
    public array $lines = [];
    public function write(string $message): bool { $this->lines[] = $message; return true; }
}

/**
 * PSR-3 placeholders were filled from strings and Stringable objects only:
 * "{count}" with an int stayed "{count}" in the log.
 */
class Psr3FileLoggerFixTest extends TestCase
{
    public function testPlaceholdersTakeNumbersBooleansAndNull(): void
    {
        $name     = 'psr3-fix-' . bin2hex(random_bytes(3));
        $capture  = new Psr3FileLoggerFixCapture();
        $instance = new ReflectionProperty(Logger::class, 'instance');
        $saved    = $instance->getValue();
        $instance->setValue(null, array_merge((array) $saved, [$name => $capture]));
        try {
            (new Psr3FileLogger($name))->error(
                'n={n} f={f} t={t} b={b} z={z} s={s} a={a}',
                ['n' => 3, 'f' => 1.5, 't' => true, 'b' => false, 'z' => null, 's' => 'text', 'a' => [1]]
            );
        } finally {
            $instance->setValue(null, $saved);
        }
        $this->assertCount(1, $capture->lines);
        $this->assertSame('n=3 f=1.5 t=true b=false z=null s=text a={a}', json_decode($capture->lines[0], true)['msg']);
    }
}
