<?php

namespace Taphra {
    /**
     * A document driver for DocDatabaseConnectionFixTest: records what it is
     * given, so no MongoDB server or library is needed.
     */
    class DocfixprobeConnection
    {
        /** @var list<array> */
        public array $calls = [];

        public function __construct(...$args)
        {
            $this->calls[] = ['__construct', $args];
        }

        public function insert(...$args)
        {
            $this->calls[] = ['insert', $args];
            return 'inserted';
        }

        public function update(...$args)
        {
            $this->calls[] = ['update', $args];
            return 'updated';
        }

        public function custom(...$args)
        {
            $this->calls[] = ['custom', $args];
            return 'custom';
        }
    }
}

namespace {

use PHPUnit\Framework\TestCase;
use Taphra\Criteria;
use Taphra\Db\DbException;
use Taphra\DocDatabaseConnection;
use Taphra\DocfixprobeConnection;
use Taphra\MongodbConnection;

/**
 * Regression tests for DocDatabaseConnection: the driver class is looked up
 * in the Taphra namespace, update() takes DatabaseConnection's argument
 * order, __call() spreads the arguments, insert() does not hand the links to
 * the driver, and named locks are refused clearly on MongoDB.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
class DocDatabaseConnectionFixTest extends TestCase
{
    public function testDriverClassIsFoundInTheTaphraNamespace(): void
    {
        $doc = new DocDatabaseConnection('docfixprobe', 'localhost', 27017, 'app');

        $driver = $this->driverOf($doc);
        $this->assertInstanceOf(DocfixprobeConnection::class, $driver);
        $this->assertSame(['localhost', 27017, 'app', 'utf8', '', '', true, []], $driver->calls[0][1]);
    }

    public function testUnknownDriverThrowsDbException(): void
    {
        $this->expectException(DbException::class);
        $this->expectExceptionMessage("No document connection class for driver 'nosuchdoc'");
        new DocDatabaseConnection('nosuchdoc', 'localhost');
    }

    public function testUpdateTakesCriteriaFirstAndGivesTheDriverDataFirst(): void
    {
        $doc      = new DocDatabaseConnection('docfixprobe', 'localhost');
        $criteria = new Criteria('id', '=', 5);

        // DataStore calls update($criteria, $data, $object, $links).
        $this->assertSame('updated', $doc->update($criteria, ['title' => 'x'], 'posts'));

        $this->assertSame(['update', [['title' => 'x'], $criteria, 'posts', []]], $this->driverOf($doc)->calls[1]);
    }

    public function testInsertDoesNotPassLinksAsDriverOptions(): void
    {
        $doc = new DocDatabaseConnection('docfixprobe', 'localhost');

        $doc->insert(['title' => 'x'], 'posts', '', [['name' => 'hasMany']]);

        $this->assertSame(['insert', [['title' => 'x'], 'posts']], $this->driverOf($doc)->calls[1]);
    }

    public function testCallSpreadsTheArguments(): void
    {
        $doc = new DocDatabaseConnection('docfixprobe', 'localhost');

        $this->assertSame('custom', $doc->custom('a', 'b'));
        $this->assertSame(['custom', ['a', 'b']], $this->driverOf($doc)->calls[1]);
    }

    public function testNamedLocksAreRefusedOnMongodb(): void
    {
        $doc = new DocDatabaseConnection('mongodb'); // no host: does not connect
        $mongo = new class extends MongodbConnection {
            public function __construct($host = false, $port = false, $name = '', $charset = 'utf8', $username = '', $password = '', $persistent = true, $extraParams = []) {}
        };
        $prop = new \ReflectionProperty(DocDatabaseConnection::class, 'instance');
        $prop->setAccessible(true);
        $prop->setValue($doc, $mongo);

        foreach (['getLock', 'releaseLock'] as $method) {
            try {
                $doc->$method('job');
                $this->fail("$method() must throw on MongoDB");
            } catch (DbException $e) {
                $this->assertStringContainsString("Named locks are not supported on 'mongodb' connections", $e->getMessage());
            }
        }
    }

    private function driverOf(DocDatabaseConnection $doc): object
    {
        $prop = new \ReflectionProperty(DocDatabaseConnection::class, 'instance');
        $prop->setAccessible(true);
        return $prop->getValue($doc);
    }
}

}
