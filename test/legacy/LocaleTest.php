<?php

// Note: Locale class does not exist; tests will fail at runtime.

class LocaleTest extends \PHPUnit_Framework_TestCase {
  public function testCanTranslate() {
    $locale = new Locale();
    $this->assertSame('test', $locale->tr('test'));
  }
}
