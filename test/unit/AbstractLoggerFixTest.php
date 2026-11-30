<?php

use PHPUnit\Framework\TestCase;
use Taphra\Logger;
use Taphra\Logger\AbstractLogger;

class AbstractLoggerFixLogger extends AbstractLogger
{
    public function write(string $message): bool { return true; }
}

/**
 * prepare() returned an empty line when json_encode() failed (invalid UTF-8
 * in a message, INF), and prepareLine() read $_SERVER['HTTP_HOST'] without
 * checking it: a request without a Host header logged a warning.
 */
class AbstractLoggerFixTest extends TestCase
{
    public function testAMessageThatIsNotUtf8StillGivesALine(): void
    {
        $line = (new AbstractLoggerFixLogger())->prepare("caf\xe9 au lait", Logger::TYPE_ERROR, 'fix');
        $this->assertNotSame('', $line);
        $this->assertSame("caf\u{FFFD} au lait", json_decode($line, true)['msg']);
    }

    public function testAValueJsonCannotHoldStillGivesALine(): void
    {
        $line = (new AbstractLoggerFixLogger())->prepare(['ratio' => INF, 'user' => 'ada'], Logger::TYPE_ERROR, 'fix');
        $this->assertNotSame('', $line);
        $entry = json_decode($line, true);
        $this->assertSame('ada', $entry['msg']['user']);
        $this->assertSame('fix', $entry['cat']);
    }

    public function testARequestWithoutHostOrUriLogsWithoutWarnings(): void
    {
        $saved = $_SERVER;
        $warnings = [];
        set_error_handler(function (int $no, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        });
        try {
            $_SERVER['argc'] = 0;   // a web request, not the CLI
            unset($_SERVER['HTTP_HOST']);
            $_SERVER['SERVER_NAME'] = 'fix.example';
            $_SERVER['REQUEST_URI'] = '/orders?page=2';
            $withUri = json_decode((new AbstractLoggerFixLogger())->prepare('hit', Logger::TYPE_MESSAGE, 'fix'), true);

            unset($_SERVER['REQUEST_URI'], $_SERVER['SERVER_NAME']);
            $bare = json_decode((new AbstractLoggerFixLogger())->prepare('hit', Logger::TYPE_MESSAGE, 'fix'), true);
        } finally {
            restore_error_handler();
            $_SERVER = $saved;
        }

        $this->assertSame([], $warnings);
        $this->assertSame('http://fix.example/orders?page=2', $withUri['url']);
        $this->assertSame('/orders?page=2', $withUri['uri']);
        $this->assertSame('http://localhost', $bare['url']);
        $this->assertNull($bare['uri']);
    }
}
