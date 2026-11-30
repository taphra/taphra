<?php

use Taphra\Logger\FileLogger;

class FileLoggerTest extends \PHPUnit_Framework_TestCase {
  public function testCanWriteToLog() {
    $fl = FileLogger::getInstance();
    $this->assertSame(true, $fl->write('{"ts":"2015-11-28 21:44:26","msg":"yaddayaddayiddish","type":"ERROR","uri":null,"url":"localhost","cat":"","pid":14932,"tid":"","ip":"0.0.0.0","os":false}'));
  }
  
  public function testCanDestroyFileLogger() {
    $fl = FileLogger::getInstance();
    unset($fl);
  }
}
