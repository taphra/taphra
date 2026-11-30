<?php

use Taphra\Cache\Cache;
use Taphra\Cache\CacheRules;

class TestOutputClass {
  public function blah($param1, $param2) {
    return $param1.$param2;
  }
}

class CacheTest extends \PHPunit_Framework_TestCase {
  public function testCanGetAnInstanceOfCache() {
    $cache = Cache::getInstance();
    $this->assertInstanceOf('Cache', $cache);
  }
  
  public function testCanGetAnInstanceOfCacheForMemcacheCacher() {
    if (function_exists('memcache_connect')) {
      $cache = Cache::getInstance('memcache');
      $this->assertInstanceOf('Cache', $cache);
    }
  }
  
  public function testCanGetAnInstanceOfCacheForApcCacher() {
    /**
     * @TODO Check that APC works correctly. It's outdated,
     * so PHP 5.5 won't let me install it.
     */
    if (function_exists('apc_add')) {
      $cache = Cache::getInstance('apc');
      $this->assertInstanceOf('Cache', $cache);
    }
  }
  
  public function testCanGetCacheRules() {
    $cache = Cache::getInstance();
    $this->assertInstanceOf('CacheRules', $cache->getActionCacheRules('profile', 'index'));
  }
  
  public function testCanGetCachedFunctionOutput() {
    $cache = Cache::getInstance();
    $cacheRules = new CacheRules();
    $result = $cache->getCachedFunctionOutput(array('TestOutputClass', 'blah'), array('test1', 'test2'), $cacheRules);
    $this->assertSame('test1test2', $result);
  }
  
  public function testCanCacheAnAction() {
    $cache = Cache::getInstance();
    $result = $cache->cacheAction('test', new CacheRules(), 'myController', 'myAction', array('param1', 'param2'));
    
    $this->assertSame(true, $result);
    $this->assertSame('test', $cache->getCachedAction('myController', 'myAction', array('param1', 'param2')));
  }
  
  public function testCanCacheAnObject() {
    $cache = Cache::getInstance();
    $this->assertSame(true, $cache->cacheObject('igiug', 'test', new CacheRules()));
    
    $found = false;
    $this->assertSame('test', $cache->getCachedObject('igiug', $found));
    $this->assertSame(true, $found);
  }
  
  public function testCanTriggerEventCache() {
    $cache = Cache::getInstance();
    $cache->cacheObject('igiug', 'test', new CacheRules(array('event' => array('eventval')), 5));
    $this->assertSame(true, $cache->triggerCacheEvent('event', array('eventval')));
  }
  
  public function testCanGetObjectHash() {
    $cache = Cache::getInstance();
    $this->assertSame('__Object__test__blah', $cache->getObjectHash('test', 'blah'));
  }
  
  public function testCanGetActionHash() {
    $cache = Cache::getInstance();
    $expectedOutput = '__Controller_myController::Action_myAction__ae46defd746997d07a72df155a103adf84eb39ed686f02ea4a2376e7ebbc79bc';
    $result = $cache->getActionHash('myController', 'myAction', array('param1', 'param2'));
    
    $this->assertSame($expectedOutput, $result);
  }
  
  public function testCanGetFunctionHash() {
    $cache = Cache::getInstance();
    $expectedOutput = '_withparams_s:10:"myFunction";_ae46defd746997d07a72df155a103adf84eb39ed686f02ea4a2376e7ebbc79bc';
    $result = $cache->getFunctionHash('myFunction', array('param1', 'param2'));
    
    $this->assertSame($expectedOutput, $result);
  }
  
  public function testCanGetTemplateHash() {
    $cache = Cache::getInstance();
    $expectedOutput = '__Template_myElement__ae46defd746997d07a72df155a103adf84eb39ed686f02ea4a2376e7ebbc79bc';
    $result = $cache->getTemplateHash('myElement', array('param1', 'param2'));
    
    $this->assertSame($expectedOutput, $result);
  }
  
  public function testCanWriteToCache() {
    $cache = Cache::getInstance();
    $this->assertSame(true, $cache->write('test', 'blah', 5));
  }
  
  public function testCanReadFromCache() {
    $cache = Cache::getInstance();
    $this->assertSame('blah', $cache->read('test'));
  }
  
  public function testCanDeleteFromCache() {
    $cache = Cache::getInstance();
    $this->assertSame(true, $cache->delete('test'));
  }
}
