<?php

use Taphra\Cache\CacheRules;

class CacheRulesTest extends \PHPUnit_Framework_TestCase {
  public function testCanCreateRulesWithInvalidationEventAndTtl() {
    $events = array(
        'myevent1' => array('blah1'),
        'myevent2' => array('blah2'),
    );
    
    $cr = new CacheRules($events, 100);
    
    $this->assertSame($events, $cr->getInvalidationEvents());
    $this->assertSame(100, $cr->getTtl());
  }
  
  public function testCanChangeTtl() {
    $cr = new CacheRules(array(), 0);
    $cr->setTtl(200);
    $this->assertSame(200, $cr->getTtl());
  }
  
  public function testCanRemoveinvalidationEvents() {
    $events = array(
        'myevent1' => array('blah1'),
        'myevent2' => array('blah2'),
    );
    
    $cr = new CacheRules($events, 100);
    $cr->removeInvalidationEvent('myevent1');
    
    $this->assertSame(array('myevent2' => array('blah2')), $cr->getInvalidationEvents());
  }
  
  public function testCanChangeInvalidationEvents() {
    $cr = new CacheRules(array(), 0);
    $cr->setInvalidationEvent('testEvent', array('myBlah'));
    $this->assertSame(array('testEvent' => array('myBlah')), $cr->getInvalidationEvents());
  }
  
  public function testCanChangeRules() {
    $cr = new CacheRules(array(), 0);
    
    $events = array(
        'myevent1' => array('blah1'),
        'myevent2' => array('blah2'),
    );
    
    $cr->setRules($events, 300);
    $this->assertSame($events, $cr->getInvalidationEvents());
    $this->assertSame(300, $cr->getTtl());
  }
}
