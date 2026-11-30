<?php

use Taphra\Console;

class ConsoleTest extends \PHPUnit_Framework_TestCase {
  public function testWillThrowExceptionWhenArgsAreEmpty() {
    $_SERVER['argv'] = array();
    try {
      
      Console::run();
      $this->fail();
      
    } catch (ConsoleBadRequestException $e) {}
  }
  
  public function testWillThrowExceptionWhenRequestingInvalidObject() {
    $_SERVER['argv'] = array('badObject');
    try {
      
      Console::run();
      $this->fail();
      
    } catch (ConsoleBadRequestException $e) {}
  }
  
  public function testDoesNotThrowExceptionWhenRequestingValidObject() {
    $_SERVER['argv'] = array('migration');
    try {
      
      ob_start();
      Console::run();
      ob_end_clean();
      
    } catch (ConsoleBadRequestException $e) {
      $this->fail();
    } catch (\Exception $e) {}
  }
}
