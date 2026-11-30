<?php

use PHPUnit\Framework\TestCase;
use Taphra\Container\Container;
use Taphra\Container\ContainerException;
use Taphra\Container\NotFoundException;

/**
 * Unit tests for the PSR-11 Container implementation.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('container')]
class ContainerTest extends TestCase
{
    // ── bind() / get() ────────────────────────────────────────────────────────

    public function testGetResolvesBinding(): void
    {
        $c = new Container();
        $c->bind('svc', fn($c) => new stdClass());
        $this->assertInstanceOf(stdClass::class, $c->get('svc'));
    }

    public function testBindingIsSingleton(): void
    {
        $c = new Container();
        $c->bind('svc', fn($c) => new stdClass());
        $a = $c->get('svc');
        $b = $c->get('svc');
        $this->assertSame($a, $b);
    }

    public function testFactoryReceivesContainerAsArgument(): void
    {
        $c       = new Container();
        $captured = null;
        $c->bind('svc', function ($container) use (&$captured) {
            $captured = $container;
            return new stdClass();
        });
        $c->get('svc');
        $this->assertSame($c, $captured);
    }

    public function testNestedResolutionViaContainer(): void
    {
        $c = new Container();
        $c->bind('inner', fn($c) => (object) ['val' => 42]);
        $c->bind('outer', fn($c) => (object) ['inner' => $c->get('inner')]);
        $outer = $c->get('outer');
        $this->assertSame(42, $outer->inner->val);
    }

    // ── instance() ───────────────────────────────────────────────────────────

    public function testInstanceRegistersPreResolvedValue(): void
    {
        $c   = new Container();
        $obj = new stdClass();
        $c->instance('svc', $obj);
        $this->assertSame($obj, $c->get('svc'));
    }

    public function testInstanceRemovesExistingBinding(): void
    {
        $c = new Container();
        $c->bind('svc', fn($c) => (object) ['source' => 'binding']);
        $prebuilt = (object) ['source' => 'instance'];
        $c->instance('svc', $prebuilt);
        $this->assertSame($prebuilt, $c->get('svc'));
    }

    // ── has() ────────────────────────────────────────────────────────────────

    public function testHasReturnsTrueForBinding(): void
    {
        $c = new Container();
        $c->bind('svc', fn($c) => new stdClass());
        $this->assertTrue($c->has('svc'));
    }

    public function testHasReturnsTrueForInstance(): void
    {
        $c = new Container();
        $c->instance('svc', new stdClass());
        $this->assertTrue($c->has('svc'));
    }

    public function testHasReturnsFalseForUnregisteredId(): void
    {
        $c = new Container();
        $this->assertFalse($c->has('not_registered'));
    }

    // ── rebinding ────────────────────────────────────────────────────────────

    public function testRebindingInvalidatesCachedInstance(): void
    {
        $c = new Container();
        $c->bind('svc', fn($c) => (object) ['v' => 1]);
        $first = $c->get('svc'); // cached

        $c->bind('svc', fn($c) => (object) ['v' => 2]);
        $second = $c->get('svc');

        $this->assertSame(1, $first->v);
        $this->assertSame(2, $second->v);
        $this->assertNotSame($first, $second);
    }

    // ── exceptions ───────────────────────────────────────────────────────────

    public function testGetThrowsNotFoundExceptionForUnregisteredId(): void
    {
        $c = new Container();
        $this->expectException(NotFoundException::class);
        $c->get('unknown_service');
    }

    public function testNotFoundExceptionImplementsPsrInterface(): void
    {
        $ex = new NotFoundException('test');
        $this->assertInstanceOf(\Psr\Container\NotFoundExceptionInterface::class, $ex);
    }

    public function testGetWrapsFactoryExceptionInContainerException(): void
    {
        $c = new Container();
        $c->bind('broken', function ($c) {
            throw new \RuntimeException('factory error');
        });
        $this->expectException(ContainerException::class);
        $this->expectExceptionMessageMatches('/factory error/');
        $c->get('broken');
    }

    public function testContainerExceptionImplementsPsrInterface(): void
    {
        $ex = new ContainerException('test');
        $this->assertInstanceOf(\Psr\Container\ContainerExceptionInterface::class, $ex);
    }

    public function testContainerExceptionPreservesPreviousThrowable(): void
    {
        $c = new Container();
        $original = new \InvalidArgumentException('original');
        $c->bind('broken', function ($c) use ($original) {
            throw $original;
        });

        try {
            $c->get('broken');
            $this->fail('Expected ContainerException');
        } catch (ContainerException $e) {
            $this->assertSame($original, $e->getPrevious());
        }
    }

    // ── fluent API ───────────────────────────────────────────────────────────

    public function testBindReturnsSelf(): void
    {
        $c = new Container();
        $this->assertSame($c, $c->bind('svc', fn($c) => null));
    }

    public function testInstanceReturnsSelf(): void
    {
        $c = new Container();
        $this->assertSame($c, $c->instance('svc', new stdClass()));
    }

    // ── edge cases ───────────────────────────────────────────────────────────

    public function testCanStoreScalarAsInstance(): void
    {
        $c = new Container();
        $c->instance('dsn', 'mysql://localhost/app');
        $this->assertSame('mysql://localhost/app', $c->get('dsn'));
    }

    public function testFqcnCanBeUsedAsId(): void
    {
        $c = new Container();
        $c->bind(\stdClass::class, fn($c) => new \stdClass());
        $this->assertTrue($c->has(\stdClass::class));
        $this->assertInstanceOf(\stdClass::class, $c->get(\stdClass::class));
    }

    public function testNullInstanceIsResolvable(): void
    {
        $c = new Container();
        $c->instance('optional', null);
        $this->assertTrue($c->has('optional'));
        $this->assertNull($c->get('optional'));
    }

    public function testFactoryReturningNullRunsOnce(): void
    {
        $c     = new Container();
        $calls = 0;
        $c->bind('nothing', function () use (&$calls) { $calls++; return null; });
        $this->assertNull($c->get('nothing'));
        $this->assertNull($c->get('nothing'));
        $this->assertSame(1, $calls);
    }
}
