<?php

use Taphra\Inflector;

class InflectorTest extends \PHPUnit_Framework_TestCase {
  public function testPluralizeDonky() {
    $inf = Inflector::getInstance();
    $this->assertSame('donkeys', $inf->pluralize('donkey'));
  }
  
  public function testPluralizeMouse() {
    $inf = Inflector::getInstance();
    $this->assertSame('mice', $inf->pluralize('mouse'));
  }
  
  public function testSingularizeMouse() {
    $inf = Inflector::getInstance();
    $this->assertSame('mouse', $inf->singularize('mice'));
  }
  
  public function testCanChangeRulesRules() {
    $inf = Inflector::getInstance();
    $inf->rules('singular', array('/hhheee/' => 'hiss'));
    $this->assertSame('hiss', $inf->singularize('hhheee'));
  }
  
  public function testCanCamelizeSnakeCased() {
    $inf = Inflector::getInstance();
    $this->assertSame('snakeCased', $inf->camelize('snake_cased'));
  }
  
  public function testCanMakeSnakeCasedWearStudlyCaps() {
    $inf = Inflector::getInstance();
    $this->assertSame('SnakeCased', $inf->studlyCaps('snake_cased'));
  }
  
  public function testCanSnakeCaseACamel() {
    $inf = Inflector::getInstance();
    $this->assertSame('camel_breath', $inf->underscore('camelBreath'));
  }
  
  public function testCanCapitalizeAndSpaceOutEachWord() {
    $inf = Inflector::getInstance();
    $this->assertSame('Snake Case', $inf->humanize('snake_case'));
  }
  
  public function testCanTableizeAWord() {
    $inf = Inflector::getInstance();
    $this->assertSame('mice', $inf->tableize('Mouse'));
  }
  
  public function testCanClassifyAWord() {
    $inf = Inflector::getInstance();
    $this->assertSame('Mouse', $inf->classify('mice'));
  }
  
  public function testCanUseCamelizeEvilDoppleganglerMrVariable() {
    $inf = Inflector::getInstance();
    $this->assertSame('snakeCased', $inf->variable('snake_cased'));
  }
  
  public function testCanMakeUrlSlug() {
    $inf = Inflector::getInstance();
    $this->assertSame('sea-slug', $inf->slug('sea slug', '-'));
  }
  
  public function testCanChange0To0th() {
    $inf = Inflector::getInstance();
    $this->assertSame('0th', $inf->ordinal(0));
  }
  
  public function testCanChange1To1st() {
    $inf = Inflector::getInstance();
    $this->assertSame('1st', $inf->ordinal(1));
  }
  
  public function testCanChange2To2nd() {
    $inf = Inflector::getInstance();
    $this->assertSame('2nd', $inf->ordinal(2));
  }
  
  public function testCanChange3To3rd() {
    $inf = Inflector::getInstance();
    $this->assertSame('3rd', $inf->ordinal(3));
  }
  
  public function testCanChange4To4th() {
    $inf = Inflector::getInstance();
    $this->assertSame('4th', $inf->ordinal(4));
  }
  
  public function testCanChange10To10th() {
    $inf = Inflector::getInstance();
    $this->assertSame('10th', $inf->ordinal(10));
  }
  
  public function testCanChange11To11th() {
    $inf = Inflector::getInstance();
    $this->assertSame('11th', $inf->ordinal(11));
  }
  
  public function testCanChange21To21st() {
    $inf = Inflector::getInstance();
    $this->assertSame('21st', $inf->ordinal(21));
  }
}
