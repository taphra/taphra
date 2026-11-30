<?php

use PHPUnit\Framework\TestCase;
use Taphra\Cache\CacheRules;

/**
 * An event's params must be an array (the cache hashes them with the event
 * name), but CacheRules took anything: a null or a string failed later, with
 * a TypeError deep in the cache when the entry was written.
 */
class CacheRulesFixTest extends TestCase
{
    public function testArrayParamsAreKept(): void
    {
        $rules = new CacheRules(['post.updated' => [], 'post.saved' => ['id' => 4]], 60);
        $this->assertSame(['post.updated' => [], 'post.saved' => ['id' => 4]], $rules->getInvalidationEvents());

        $rules->setInvalidationEvent('post.deleted');
        $rules->setInvalidationEvent('post.moved', ['to' => 'archive']);
        $this->assertSame([], $rules->getInvalidationEvents()['post.deleted']);
        $this->assertSame(['to' => 'archive'], $rules->getInvalidationEvents()['post.moved']);
    }

    public function testTheConstructorRefusesParamsThatAreNotAnArray(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Cache invalidation event 'post.updated' needs an array of params");
        new CacheRules(['post.updated' => null], 60);
    }

    public function testAListOfEventNamesIsRefusedWithAHint(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('List events as name => params');
        new CacheRules(['user.updated'], 60);
    }

    public function testSetRulesRefusesParamsThatAreNotAnArray(): void
    {
        $rules = new CacheRules();
        $this->expectException(InvalidArgumentException::class);
        $rules->setRules(['post.updated' => 'id'], 5);
    }

    public function testSetInvalidationEventTakesOnlyAnArray(): void
    {
        $this->expectException(TypeError::class);
        (new CacheRules())->setInvalidationEvent('post.updated', null);
    }
}
