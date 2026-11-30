<?php

use Taphra\DateTimeUtils;

class DateTimeUtilsTest extends \PHPUnit_Framework_TestCase {
  public function testCanGetTimeDifferenceForSeconds() {
    $dtu = new DateTimeUtils();
    $this->assertSame('a few seconds ago', $dtu->getRelativeDate('2015-09-17 17:38:00', '2015-09-17 17:38:59'));
  }

  public function testCanGetTimeDifferenceForOneMinute() {
    $dtu = new DateTimeUtils();
    $this->assertSame('one minute ago', $dtu->getRelativeDate('2015-09-17 17:38:00', '2015-09-17 17:39:00'));
  }

  public function testCanGetTimeDifferenceForTwoMinutes() {
    $dtu = new DateTimeUtils();
    $this->assertSame('2 minutes ago', $dtu->getRelativeDate('2015-09-17 17:37:00', '2015-09-17 17:39:00'));
  }

  public function testCanGetTimeDifferenceForTwoDays() {
    $dtu = new DateTimeUtils();
    $this->assertSame('Last Tuesday', $dtu->getRelativeDate('2015-09-15 17:37:00', '2015-09-17 17:39:00'));
  }
  
  public function testCanGetMySqlTime() {
    $dtu = new DateTimeUtils();
    $this->assertSame('2015-09-17 17:38:00', $dtu->mysqlDateTime(1442511480));
  }
}
