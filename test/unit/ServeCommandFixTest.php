<?php

use PHPUnit\Framework\TestCase;
use Taphra\Console\Commands\ServeCommand;

/**
 * serve --tunnel ran `expose share http://8000`: the port stood where the
 * host belongs, so expose shared a host named "8000". The expose command now
 * names the server's host and port.
 */
class ServeCommandFixTest extends TestCase
{
    public function testExposeSharesTheServerHostAndPort(): void
    {
        $this->assertSame(
            "'/usr/local/bin/expose' share 'http://127.0.0.1:8000' > /dev/null 2>&1 &",
            ServeCommand::exposeCommand('/usr/local/bin/expose', '127.0.0.1', 8000)
        );
        $this->assertStringContainsString("'http://localhost:9000'", ServeCommand::exposeCommand('expose', 'localhost', 9000));
    }

    public function testAServerOnEveryInterfaceIsSharedThroughLoopback(): void
    {
        $this->assertStringContainsString("'http://127.0.0.1:8080'", ServeCommand::exposeCommand('expose', '0.0.0.0', 8080));
        $this->assertStringContainsString("'http://127.0.0.1:8080'", ServeCommand::exposeCommand('expose', '::', 8080));
        $this->assertStringContainsString("'http://[::1]:8080'", ServeCommand::exposeCommand('expose', '::1', 8080));
    }
}
