<?php

use PHPUnit\Framework\TestCase;
use Taphra\Logger\AbstractLogger;
use Taphra\Logger\Psr3LoggerBridge;

class Psr3LoggerBridgeFixCapture extends AbstractLogger
{
    public array $lines = [];
    public function write(string $message): bool { $this->lines[] = $message; return true; }
}

/**
 * PSR-3 placeholders were filled from strings and Stringable objects only:
 * "{count}" with an int stayed "{count}" in the log.
 */
class Psr3LoggerBridgeFixTest extends TestCase
{
    public function testPlaceholdersTakeNumbersBooleansAndNull(): void
    {
        $capture = new Psr3LoggerBridgeFixCapture();
        (new Psr3LoggerBridge($capture))->info(
            'n={n} f={f} t={t} b={b} z={z} s={s} a={a}',
            ['n' => 3, 'f' => 1.5, 't' => true, 'b' => false, 'z' => null, 's' => 'text', 'a' => [1]]
        );
        $this->assertSame('n=3 f=1.5 t=true b=false z=null s=text a={a}', json_decode($capture->lines[0], true)['msg']);
    }
}
