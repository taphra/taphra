<?php

use Taphra\Logger;

class LoggerTest extends PHPUnit_Framework_TestCase {

  public function testGetInstance() {
    $logger = new Logger();
    $this->assertInternalType('object', $logger->getInstance());
  }
}
