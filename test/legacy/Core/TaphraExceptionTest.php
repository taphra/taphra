<?php

use Taphra\TaphraException;
use Taphra\Exceptions\ConfigurationException;
use PHPUnit\Framework\TestCase;

class TaphraExceptionTest extends TestCase
{
    public function testCanThrowAndCatch(): void
    {
        $this->expectException(TaphraException::class);
        throw new TaphraException('Whoops!');
    }

    public function testMessageIsAccessible(): void
    {
        $e = new TaphraException('Something went wrong.');
        $this->assertSame('Something went wrong.', $e->getMessage());
    }

    public function testGetUserMessageFallsBackToMessage(): void
    {
        $e = new TaphraException('Technical detail.');
        $this->assertSame('Technical detail.', $e->getUserMessage());
    }

    public function testGetUserMessageReturnsExplicitUserMessage(): void
    {
        $e = new TaphraException('DB connection timed out on host db-1.', 'Something went wrong. Please try again.');
        $this->assertSame('Something went wrong. Please try again.', $e->getUserMessage());
        $this->assertSame('DB connection timed out on host db-1.', $e->getMessage());
    }

    public function testToStringContainsClassAndMessage(): void
    {
        $e = new TaphraException('internal detail', 'user message');
        $this->assertStringContainsString('TaphraException', (string) $e);
        $this->assertStringContainsString('internal detail', (string) $e);
    }

    public function testToStringIncludesCodeWhenSet(): void
    {
        $e = new TaphraException('oops', '', 42);
        $this->assertStringContainsString('[code=42]', (string) $e);
    }

    public function testToStringOmitsCodeWhenZero(): void
    {
        $e = new TaphraException('oops');
        $this->assertStringNotContainsString('[code=', (string) $e);
    }

    public function testSubclassIsInstanceOfTaphraException(): void
    {
        $e = new ConfigurationException('Missing $connection on FooDataStore.');
        $this->assertInstanceOf(TaphraException::class, $e);
        $this->assertInstanceOf(ConfigurationException::class, $e);
    }

    public function testSubclassPreservesMessage(): void
    {
        $e = new ConfigurationException('No $objectName defined.');
        $this->assertSame('No $objectName defined.', $e->getMessage());
        $this->assertSame('No $objectName defined.', $e->getUserMessage());
    }

    public function testCodeIsPassedToParent(): void
    {
        $e = new TaphraException('error', '', 99);
        $this->assertSame(99, $e->getCode());
    }

    public function testChainedExceptionIsPreserved(): void
    {
        $previous = new \RuntimeException('root cause');
        $e        = new TaphraException('wrapped', '', 0, $previous);
        $this->assertSame($previous, $e->getPrevious());
    }
}
