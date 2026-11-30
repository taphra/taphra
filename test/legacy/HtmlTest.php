<?php

use Taphra\Html;

class HtmlTest extends \PHPUnit_Framework_TestCase {
  public function testCanGetDoctype() {
    $html = new Html();
    $this->assertSame('html', Html::DOCTYPE_HTML5);
  }
  
  public function testCanGetPhpFlag() {
    $html = new Html();
    $this->assertSame(ENT_HTML5, $html->const2PHPFlag(Html::DOCTYPE_HTML5));
  }
}
