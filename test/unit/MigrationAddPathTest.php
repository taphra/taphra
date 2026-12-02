<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Taphra\Migration;

/**
 * Migration::addPath() (#19): the names a migration folder can have, and
 * one name for one folder. The commands themselves are covered by
 * test/integration/PackageMigrationsTest.php.
 */
#[Group('unit')]
class MigrationAddPathTest extends TestCase
{
    private ReflectionProperty $paths;
    private array $saved;

    /** Keep the folders other code added aside. */
    protected function setUp(): void
    {
        $this->paths = new ReflectionProperty(Migration::class, 'addedPaths');
        $this->saved = $this->paths->getValue();
        $this->paths->setValue(null, []);
    }

    /** Put them back. */
    protected function tearDown(): void
    {
        $this->paths->setValue(null, $this->saved);
    }

    public function testAFolderIsAddedUnderItsName(): void
    {
        Migration::addPath('acme_blog', __DIR__ . '/');
        Migration::addPath('acme_blog', __DIR__);            // the same folder again: nothing changes
        Migration::addPath('reports2', dirname(__DIR__));
        $this->assertSame(['acme_blog' => __DIR__, 'reports2' => dirname(__DIR__)], $this->paths->getValue());
    }

    public function testANameIsForOneFolder(): void
    {
        Migration::addPath('acme_blog', __DIR__);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("the name 'acme_blog' is already used for " . __DIR__);
        Migration::addPath('acme_blog', dirname(__DIR__));
    }

    public function testNamesThatCannotNameAFolder(): void
    {
        foreach (['', 'app', 'Acme', 'acme/blog', 'acme-blog', '1blog', str_repeat('a', 41), 'blog;drop'] as $name) {
            try {
                Migration::addPath($name, __DIR__);
                $this->fail("'{$name}' was accepted");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('cannot name a migration folder', $e->getMessage());
            }
        }
        $this->assertSame([], $this->paths->getValue());
    }

    public function testAFolderPathIsNeeded(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Migration::addPath('acme_blog', '/');
    }
}
