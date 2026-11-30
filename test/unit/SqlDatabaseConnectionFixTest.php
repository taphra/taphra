<?php

use PHPUnit\Framework\TestCase;
use Taphra\SqlDatabaseConnection;

/**
 * Regression tests for SqlDatabaseConnection::connect(): "param.*" keys in
 * the extra parameters become DSN parameters (they used to throw "[] operator
 * not supported for strings").
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
class SqlDatabaseConnectionFixTest extends TestCase
{
    public function testParamKeysAreAddedToTheDsn(): void
    {
        $conn = $this->dsnRecorder();
        $conn->connect('mysql', 'db.example', 3306, 'app', 'utf8mb4', 'u', 'p', '', false, [
            'param.sslmode' => 'require',
            'option.other'  => 'ignored',
        ]);

        $this->assertSame('mysql:host=db.example;charset=utf8mb4;dbname=app;port=3306;sslmode=require', $conn->dsn);
    }

    public function testNoParamKeysLeaveTheDsnAlone(): void
    {
        $conn = $this->dsnRecorder();
        $conn->connect('mysql', 'db.example', 3306, 'app', 'utf8mb4', 'u', 'p', '', false, ['option.other' => 'x']);
        $this->assertSame('mysql:host=db.example;charset=utf8mb4;dbname=app;port=3306', $conn->dsn);

        $conn->connect('mysql', 'db.example', false, 'app', 'utf8mb4', 'u', 'p', '', false, []);
        $this->assertSame('mysql:host=db.example;charset=utf8mb4;dbname=app', $conn->dsn);
    }

    /** A connection that records the DSN instead of opening it. */
    private function dsnRecorder(): SqlDatabaseConnection
    {
        return new class extends SqlDatabaseConnection {
            public string $dsn = '';
            public function __construct() {}
            protected function _dsnConnect($dsn, $username, $password, $persistent = true, $extraParams = []) {
                $this->dsn = $dsn;
                return true;
            }
        };
    }
}
