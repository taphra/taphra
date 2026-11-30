<?php

use PHPUnit\Framework\TestCase;
use Taphra\Logger\AbstractLogger;

// ── Minimal concrete logger — exposes normalizeMessage() for testing ──────────

class InMemoryLogger extends AbstractLogger
{
    public static function &getInstance(): self
    {
        $i = new self();
        return $i;
    }

    public function write(string $message): bool { return true; }

    /** Proxy so tests can call the protected method directly. */
    public function normalize($message)
    {
        return $this->normalizeMessage($message);
    }
}

// ── Stringable fixture ────────────────────────────────────────────────────────

class StringableMessage
{
    public function __toString(): string { return 'stringable text'; }
}

// ── Tests ─────────────────────────────────────────────────────────────────────

class LoggerTest extends TestCase
{
    private $log;

    protected function setUp(): void
    {
        $this->log = new InMemoryLogger();
    }

    public function testStringPassedThrough(): void
    {
        $this->assertSame('hello world', $this->log->normalize('hello world'));
    }

    public function testArrayPassedThrough(): void
    {
        $input  = ['error' => 'not found', 'id' => 42];
        $result = $this->log->normalize($input);

        $this->assertSame($input, $result);
    }

    public function testArrayNotConvertedToPrintR(): void
    {
        $result = $this->log->normalize(['key' => 'value']);

        $this->assertIsArray($result);
        $this->assertStringNotContainsString('Array', json_encode($result));
    }

    public function testNestedArrayPreserved(): void
    {
        $result = $this->log->normalize(['user' => ['id' => 1, 'name' => 'Alice']]);

        $this->assertSame('Alice', $result['user']['name']);
    }

    public function testStringableObjectCoercedToString(): void
    {
        $result = $this->log->normalize(new StringableMessage());

        $this->assertSame('stringable text', $result);
    }

    public function testNonStringableObjectPassedThrough(): void
    {
        $obj      = new stdClass();
        $obj->foo = 'bar';

        $result = $this->log->normalize($obj);

        // json_encode will serialize the object; verify it round-trips correctly
        $this->assertSame('bar', json_decode(json_encode($result), true)['foo']);
    }

    public function testArraySerializesToJsonObject(): void
    {
        $result = $this->log->normalize(['error' => 'not found', 'id' => 42]);
        $json   = json_encode($result);

        $decoded = json_decode($json, true);
        $this->assertSame('not found', $decoded['error']);
        $this->assertSame(42, $decoded['id']);
    }

    public function testPsr3LoggerFollowsTheLoggingMethodAndLevel(): void
    {
        // The container's PSR-3 logger wrote to the file whatever
        // app.logging.method and app.logging.level said.
        $logging = \Taphra\Config::get('app.logging');
        $dir     = (defined('APP_TMP_PATH') ? APP_TMP_PATH : APP_PATH . '/tmp') . '/Log';
        $null    = 'psr3-null-' . bin2hex(random_bytes(3));
        $leveled = 'psr3-level-' . bin2hex(random_bytes(3));
        try {
            \Taphra\Config::set('app.logging.method', null);
            (new \Taphra\Logger\Psr3FileLogger($null))->error('dropped');
            $this->assertFileDoesNotExist("$dir/$null.log");

            \Taphra\Config::set('app.logging.method', 'file');
            \Taphra\Config::set('app.logging.level', 'error');
            $psr = new \Taphra\Logger\Psr3FileLogger($leveled);
            $psr->warning('below the level');
            $psr->error('kept line');
            $written = (string) @file_get_contents("$dir/$leveled.log");
            $this->assertStringContainsString('kept line', $written);
            $this->assertStringNotContainsString('below the level', $written);
        } finally {
            \Taphra\Config::set('app.logging', $logging);
            @unlink("$dir/$leveled.log");
        }
    }
}
