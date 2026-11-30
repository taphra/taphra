<?php

use Taphra\HtmlElement;
use Taphra\Html;

class HtmlElementTest extends \PHPUnit_Framework_TestCase {
  public function testCanConstructElement() {
    $he = new HtmlElement('A', Html::DOCTYPE_HTML5, Html::CHARSET_UTF8);
    
    $this->assertSame('a', $he->type);
    $this->assertSame(ENT_HTML5, $he->docType);
    $this->assertSame(Html::CHARSET_UTF8, $he->charSet);
    $this->assertTrue($he->selfClose);
  }
  
  public function testCanChangeDocType() {
    $he = new HtmlElement('a');
    $he->setDoctype(Html::DOCTYPE_HTML_4_01_FRAMESET);
    
    $this->assertSame(ENT_HTML401, $he->docType);
    $this->assertFalse($he->selfClose);
  }
  
  public function testCanChangeCharset() {
    $he = new HtmlElement('a');
    $he->setCharSet(Html::LANG_EN_US);
    
    $this->assertSame(Html::LANG_EN_US, $he->charSet);
  }
  
  public function testCanSetAttributes() {
    $he = new HtmlElement('a');
    $he->set('attr1', 'value1');
    $he->set('attr2', 'value2');
    $he->set(array(
        'attr3' => 'value3',
        'attr4' => 'value4',
    ));
    
    $this->assertSame('value1', $he->get('attr1'));
    $this->assertSame('value2', $he->get('attr2'));
    $this->assertSame('value3', $he->get('attr3'));
    $this->assertSame('value4', $he->get('attr4'));
  }
  
  public function testCanRemoveAnAttribute() {
    $he = new HtmlElement('a');
    $he->set('attr1', 'value1');
    $he->set('attr2', 'value2');
    
    $he->remove('attr1');
    
    $this->assertTrue(empty($he->attributes['attr1']));
  }
  
  public function testCanClearAllAttributes() {
    $he = new HtmlElement('a');
    $he->set('attr1', 'value1');
    $he->set('attr2', 'value2');
    
    $he->clear();
    
    $this->assertTrue(empty($he->attributes));
  }
  
  public function testCanBuildElement() {
    $he = new HtmlElement('a');
    $he->set('href', 'https://localhost');
    $he->set('text', 'My link');
    
    $this->assertSame('<a href="https://localhost">My link</a>', $he->build());
  }
  
  public function testCanBuildInnerElement() {
    $heInner = new HtmlElement('option');
    $heInner->set('value', 'MyOpt');
    $heInner->set('text', 'Option Text');

    $he = new HtmlElement('select');
    $he->inner($heInner);

    $this->assertSame('<select><option value="MyOpt">Option Text</option></select>', $he->build());
  }

  /**
   * Regression: build() previously did `htmlspecialchars($v, $docType | $charSet)`,
   * which threw a TypeError in PHP 8.2 when charSet is a string (e.g. 'UTF-8') and
   * docType is an int (ENT_HTML5). Verify that build() works without error and that
   * attribute values containing HTML special chars are escaped correctly.
   */
  public function testBuildEscapesAttributeValueWithHtml5Charset() {
    $he = new HtmlElement('input', Html::DOCTYPE_HTML5, Html::CHARSET_UTF8);
    $he->set('value', 'a & b < c > d "e"');
    $output = $he->build();
    $this->assertStringContainsString('value="a &amp; b &lt; c &gt; d &quot;e&quot;"', $output);
  }
}
