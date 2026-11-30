<?php

use Taphra\FrontController;

class FrontControllerTest extends PHPUnit_Framework_TestCase {

  /**
   * @TODO Make the controller more testable
   */
  public function testExecute() {
    $fc = new FrontController();
    $this->assertSame(true, $fc->execute('index', 'index'));
  }
}
