<?php

use Taphra\TaphraObject;

class TaphraObjectTest extends \PHPUnit_Framework_TestCase {
  public function testCanGetInstance() {
    $wao = TaphraObject::getInstance();
    $this->assertInstanceOf('TaphraObject', $wao);
  }
  
  public function testCanLog() {
    $wao = TaphraObject::getInstance();
    $this->assertSame(true, $wao->log('message'));
  }
  
  public function testCanWriteDebugLogEntry() {
    $wao = TaphraObject::getInstance();
    $this->assertSame(true, $wao->dbg('message'));
  }
  
  public function testCanWriteErrorLogEntry() {
    $wao = TaphraObject::getInstance();
    $this->assertSame(true, $wao->err('message'));
  }
  
  public function testCanWriteNoticeLogEntry() {
    $wao = TaphraObject::getInstance();
    $this->assertSame(true, $wao->notice('message'));
  }
  
  public function testCanWriteWarningLogEntry() {
    $wao = TaphraObject::getInstance();
    $this->assertSame(true, $wao->warning('message'));
  }
}
