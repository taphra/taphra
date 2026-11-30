<?php

use PHPUnit\Framework\TestCase;
use Taphra\SqlDatabaseConnection;
use Taphra\DatabaseConnection;

/** bindValues() maps PHP types to PDO parameter types; uses a mocked PDOStatement. */
class BindValuesTest extends TestCase
{
    private function conn(int $typeId): SqlDatabaseConnection
    {
        return new class($typeId) extends SqlDatabaseConnection {
            public function __construct(int $tid) { $this->typeId = $tid; }
        };
    }

    /** @var array<int, array{0: int|string, 1: mixed, 2: int}> bindValue() calls made on the last recorder */
    private array $calls = [];

    /** A PDOStatement mock whose bindValue() calls are appended to $this->calls. */
    private function recorder(): \PDOStatement
    {
        $this->calls = [];
        $st = $this->createMock(\PDOStatement::class);
        $st->method('bindValue')->willReturnCallback(function ($k, $v, $t) {
            $this->calls[] = [$k, $v, $t];
            return true;
        });
        return $st;
    }

    public function testPostgresTypesEachValue(): void
    {
        $st = $this->recorder();
        $dt = new \DateTimeImmutable('2026-10-06 12:00:00');
        $this->conn(DatabaseConnection::CONNTYPE_POSTGRES)
             ->bindValues($st, [null, true, false, 42, 1.5, 'x', ['a' => 1], $dt]);

        $this->assertSame([
            [1, null,  \PDO::PARAM_NULL],
            [2, true,  \PDO::PARAM_BOOL],
            [3, false, \PDO::PARAM_BOOL],
            [4, 42,    \PDO::PARAM_INT],
            [5, 1.5,   \PDO::PARAM_STR],
            [6, 'x',   \PDO::PARAM_STR],
            [7, '{"a":1}', \PDO::PARAM_STR],
            [8, '2026-10-06 12:00:00', \PDO::PARAM_STR],
        ], $this->calls);
    }

    public function testNonPostgresBindsBooleansAsIntegers(): void
    {
        $st = $this->recorder();
        $this->conn(DatabaseConnection::CONNTYPE_MYSQL)->bindValues($st, [true, false]);
        $this->assertSame([[1, 1, \PDO::PARAM_INT], [2, 0, \PDO::PARAM_INT]], $this->calls);
    }

    public function testBindValuesHonoursNamedKeys(): void
    {
        $st = $this->recorder();
        $this->conn(DatabaseConnection::CONNTYPE_SQLITE)->bindValues($st, [':name' => 'bob', ':age' => 7]);
        $this->assertSame([[':name', 'bob', \PDO::PARAM_STR], [':age', 7, \PDO::PARAM_INT]], $this->calls);
    }
}
