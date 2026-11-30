<?php

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Taphra\Http\RequestLogMiddleware;

/**
 * The 2 KB cut of a logged body could split a UTF-8 character; json_encode()
 * then failed and the request's line was written empty.
 */
class RequestLogMiddlewareFixTest extends TestCase
{
    private string $dir;
    private string $file;

    protected function setUp(): void
    {
        $this->dir  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tphr-reqlog-fix-' . bin2hex(random_bytes(4));
        $this->file = $this->dir . DIRECTORY_SEPARATOR . 'requests.log';
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
        rmdir($this->dir);
    }

    /** @return array<string, mixed> the one entry the middleware wrote for $request */
    private function logged(ServerRequest $request): array
    {
        $ok = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface { return new Response(201); }
        };
        (new RequestLogMiddleware($this->file))->process($request, $ok);
        $line = trim((string) file_get_contents($this->file));
        $this->assertNotSame('', $line, 'the entry was written');
        $entry = json_decode($line, true);
        $this->assertIsArray($entry);
        return $entry;
    }

    public function testALongBodyIsCutOnACharacterBoundary(): void
    {
        // 9 bytes of {"note":" then 2-byte characters: byte 2048 falls inside one.
        $body  = '{"note":"' . str_repeat('é', 2000) . '"}';
        $entry = $this->logged(new ServerRequest('POST', '/notes', ['Content-Type' => 'application/json'], $body));

        $this->assertSame(201, $entry['status']);
        $this->assertStringEndsWith('…[truncated]', $entry['body']);
        $cut = substr($entry['body'], 0, -strlen('…[truncated]'));
        $this->assertTrue(mb_check_encoding($cut, 'UTF-8'));
        $this->assertStringNotContainsString("\u{FFFD}", $cut);
        $this->assertStringStartsWith('{"note":"éé', $cut);
        $this->assertLessThanOrEqual(2048, strlen($cut));
        $this->assertGreaterThanOrEqual(2047, strlen($cut));
    }

    public function testABodyThatIsNotUtf8IsStillLogged(): void
    {
        // A Latin-1 form field: kept by the form redaction, invalid in JSON.
        $entry = $this->logged(new ServerRequest('POST', '/search', ['Content-Type' => 'application/x-www-form-urlencoded'], "q=caf\xe9"));
        $this->assertSame("q=caf\u{FFFD}", $entry['body']);
    }
}
