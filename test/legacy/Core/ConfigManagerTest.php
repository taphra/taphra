<?php

use Taphra\ConfigManager;

class ConfigManagerTest extends PHPUnit_Framework_TestCase {

  public function testGetMap() {
    $cm = new AppConfigManager();
    $getMap = $cm->getMap();
    $this->assertArrayHasKey('app.hash_salt', $getMap);
  }

  public function testGetRawMap() {
    $cm = new AppConfigManager();
    $getRawMap = $cm->getRawMap();
    $this->assertArrayHasKey('default_action', $getRawMap['app']);
  }

  public function testCheckClass() {
    $cm = new ConfigManager();
    $this->assertSame('AppConfigManager', $cm->checkClass('app'));
  }

  public function testGet() {
    $cm = new AppConfigManager();
    $this->assertInternalType('string', $cm->get('hash_salt'));
    $this->assertSame('fake', $cm->get('does_not_exist', 'fake'));
  }
	
}
