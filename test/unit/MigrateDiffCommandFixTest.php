<?php

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Taphra\Console\Commands\MigrateDiffCommand;
use Taphra\DatabaseConnection;
use Taphra\SqlDatabaseConnection;

/**
 * migrate:diff read the live columns with DESCRIBE (MySQL only: on SQLite or
 * PostgreSQL every table showed as unreadable) and checked every DataStore on
 * one connection, whatever its own $connection. It now uses the connection's
 * getSchema() and each DataStore's own connection; the argument only narrows
 * the check to the DataStores on that connection.
 */
class MigrateDiffCommandFixTest extends TestCase
{
    private static function sqlite(string ...$ddl): SqlDatabaseConnection
    {
        $conn = new SqlDatabaseConnection();
        $conn->connect('sqlite', '', 0, ':memory:', 'utf8', '', '', '', false);
        foreach ($ddl as $sql) {
            $conn->execute($sql);
        }
        return $conn;
    }

    /**
     * @param array<string, array{table: string, definition: mixed, connection: string}> $datastores
     * @param array<string, DatabaseConnection> $connections
     */
    private static function command(array $datastores, array $connections): MigrateDiffCommand
    {
        return new class($datastores, $connections) extends MigrateDiffCommand {
            public function __construct(private array $datastores, private array $connections)
            {
                parent::__construct();
            }

            protected function discoverDatastores(): array
            {
                return $this->datastores;
            }

            protected function connect(string $connKey): DatabaseConnection
            {
                if (!isset($this->connections[$connKey])) {
                    throw new RuntimeException("no connection named $connKey");
                }
                return $this->connections[$connKey];
            }
        };
    }

    private static function datastores(): array
    {
        return [
            'PostDataStore'    => ['table' => 'posts', 'definition' => ['id' => 'int', 'title' => 'string'], 'connection' => 'one'],
            'CommentDataStore' => ['table' => 'comments', 'definition' => ['id' => 'int', 'body' => 'string'], 'connection' => 'two'],
        ];
    }

    private static function connections(): array
    {
        return [
            'one' => self::sqlite('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT)'),
            'two' => self::sqlite('CREATE TABLE comments (id INTEGER PRIMARY KEY, body TEXT, extra TEXT)'),
        ];
    }

    public function testEachDataStoreIsComparedOnItsOwnSqliteConnection(): void
    {
        $tester = new CommandTester(self::command(self::datastores(), self::connections()));

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('PostDataStore (posts) : in sync', $display);
        $this->assertStringContainsString('CommentDataStore (comments)', $display);
        $this->assertStringContainsString('In DB, not in DataStore definition: extra', $display);
        $this->assertStringNotContainsString('cannot be read', $display);
    }

    public function testTheArgumentChecksOnlyTheDataStoresOnThatConnection(): void
    {
        $tester = new CommandTester(self::command(self::datastores(), self::connections()));

        $this->assertSame(Command::SUCCESS, $tester->execute(['connection' => 'one']));
        $this->assertStringContainsString('PostDataStore (posts) : in sync', $tester->getDisplay());
        $this->assertStringNotContainsString('CommentDataStore', $tester->getDisplay());
    }

    public function testAConnectionThatCannotBeOpenedFailsTheCommand(): void
    {
        $connections = self::connections();
        unset($connections['two']);
        $tester = new CommandTester(self::command(self::datastores(), $connections));

        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertStringContainsString('Cannot connect to "two"', $tester->getDisplay());
        $this->assertStringContainsString('PostDataStore (posts) : in sync', $tester->getDisplay());
    }

    public function testLiveColumnsComeFromGetSchema(): void
    {
        $columns = (new ReflectionMethod(MigrateDiffCommand::class, 'fetchLiveColumns'))
            ->invoke(new MigrateDiffCommand(), self::sqlite('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT)'), 'posts');

        $this->assertSame(['id', 'title'], $columns);
    }
}
