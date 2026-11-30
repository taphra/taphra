<?php

use Taphra\Router;

class RouterTest extends PHPUnit_Framework_TestCase {

  public function testGetInstance() {
    $this->assertInternalType('object', Router::getInstance());
  }

  public function testResolveRoute() {
    /**
     * Disabled upon request
     */
    // $badRoute = Router::getInstance()->resolveRoute('http://bing.com/test/module');
    // $this->assertSame(false, $badRoute);
    
    $goodRoute = Router::getInstance()->resolveRoute('test/module', $GET, $controller, $action, $actionArgs);
    $this->assertSame(true, $goodRoute);
    $this->assertSame('test', $controller);
    $this->assertSame('module', $action);
  }
}
