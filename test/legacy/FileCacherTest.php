<?php

use Taphra\Cache\FileCacher;

class FileCacherClass extends \PHPUnit_Framework_TestCase {
  public function testCanWriteToCache() {
    $fc = new FileCacher();
    $this->assertSame(true, $fc->write('test', 'mytest', 5));
  }
  
  public function testCanReadFromCache() {
    $fc = new FileCacher();
    $fc->write('test', 'mytest', 5);
    
    $this->assertSame('mytest', $fc->read('test', $found));
    $this->assertSame(true, $found);
  }
  
  public function testCanDeleteFromCache() {
    $fc = new FileCacher();
    $fc->write('test', 'mytest', 5);
    $this->assertSame(true, $fc->delete('test'));
  }
}
