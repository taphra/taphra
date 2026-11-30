<?php

use Taphra\Lock\Lock;
use Taphra\TaphraException;

class LockTest extends \PHPUnit_Framework_TestCase {
  public function testCanGetLock() {
    try {
      $this->assertTrue(Lock::getLock('test'));
    } catch (TaphraException $e) {
      $this->fail();
    }
  }
  
  public function testCanGetFilePointer() {
    $this->assertInternalType('resource', Lock::lockFilePointer('test'));
  }
  
  public function testCanWriteToLockFile() {
    // 4 is the number of bytes written to the file.
    $this->assertSame(4, Lock::writeLock('test', 'blah'));
  }
  
  public function testCanReadFromLockFile() {
    $this->assertSame('testblah', Lock::readLock('test'));
  }
  
  public function testCanReleaseLock() {
    $this->assertTrue(Lock::releaseLock('test'));
  }
}
