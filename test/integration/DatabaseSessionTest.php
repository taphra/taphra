<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Taphra\Config;
use Taphra\Session\DatabaseSession;

/**
 * Database sessions refuse session IDs they never issued (re-audit Low 15):
 * with strict mode PHP asks the handler's validateId() before using an ID.
 */
#[Group('integration')]
#[RequiresPhpExtension('pdo_sqlite')]
class DatabaseSessionTest extends TestCase
{
    private const CONN = 'sqlite_session_test';

    private static function handler(): DatabaseSession
    {
        $file = sys_get_temp_dir() . '/tphr-sessions-' . getmypid() . '.sqlite';
        foreach (['type' => 'sqlite', 'name' => $file, 'host' => '', 'port' => '', 'user' => '', 'password' => '',
                  'extra' => [], 'persistent' => false, 'charset' => 'utf8'] as $key => $value) {
            Config::set('databases.' . self::CONN . '.' . $key, $value);
        }
        return new DatabaseSession(self::CONN, 600);
    }

    public function testValidateIdKnowsOnlyStoredUnexpiredSessions(): void
    {
        $handler = self::handler();
        $id      = bin2hex(random_bytes(16));

        $this->assertFalse($handler->validateId($id), 'never issued');
        $handler->write($id, 'a|s:1:"b";');
        $this->assertTrue($handler->validateId($id));
        $this->assertSame('a|s:1:"b";', $handler->read($id));
        $handler->destroy($id);
        $this->assertFalse($handler->validateId($id));
    }

    #[RunInSeparateProcess]
    public function testAnAttackerChosenIdIsReplacedWhenTheSessionStarts(): void
    {
        $handler = self::handler();
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_cookies', '0');
        session_set_save_handler($handler, true);

        session_id('attackerchosenid0123456789abcdef');
        session_start();
        $this->assertNotSame('attackerchosenid0123456789abcdef', session_id());
        $_SESSION['x'] = 1;
        $issued = session_id();
        session_write_close();

        // The ID the store issued is accepted on the next request.
        session_id($issued);
        session_start();
        $this->assertSame($issued, session_id());
        $this->assertSame(1, $_SESSION['x'] ?? null);
        session_destroy();
    }
}
