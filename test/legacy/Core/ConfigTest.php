<?php

use Taphra\Config;

class ConfigTest extends PHPUnit_Framework_TestCase {

  public function testGet() {
    $config = new Config();
    $this->assertInternalType('string', $config->get('app.hash_salt'));
    $this->assertSame('fake', $config->get('app.does_not_exist', 'fake'));
  }

  public function testGetMap() {
    $config = new Config();
    $getMap = $config->getMap('app');
    $this->assertInternalType('array', $getMap);
    $this->assertArrayHasKey('app.hash_salt', $getMap);
  }

  public function testGetRawMap() {
    $config = new Config();
    $getRawMap = $config->getRawMap('app');
    $this->assertInternalType('array', $getRawMap);
    $this->assertArrayHasKey('app', $getRawMap);
  }
	
}
