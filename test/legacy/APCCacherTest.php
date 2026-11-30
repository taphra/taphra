<?php
use Taphra\Cache\APCCacher;
if (ini_get('apc_enabled') == 1) {

  class APCCacherTest extends PHPUnit_Framework_TestCase {

    public function testWrite() {
      $apcCacher = new APCCacher();
      $this->assertSame(true, $apcCacher->write('testKey', 'testValue'));
    }

    public function testRead() {
      $apcCacher = new APCCacher();
      $success = false;
      $value = $apcCacher->read('testKey', $success);
      $this->assertSame('testValue', $value);
      $this->assertSame(true, $success);
    }

    public function testDelete() {
      $apcCacher = new APCCacher();
      $this->assertSame(true, $apcCacher->delete('testKey'));
      
      $success = false;
      $apcCacher->read('testKey', $success);
      $this->assertSame(false, $success);
    }
  }
}

