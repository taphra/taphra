<?php

use Taphra\Criteria;

class CriteriaTest extends PHPUnit_Framework_TestCase {

  public function testConstruct() {
    $crit = new Criteria('test_field', '=', 'testval');
    $this->assertSame('test_field', $crit->field[0]);
    $this->assertSame('=', $crit->operator[0]);
    $this->assertSame('testval', $crit->value[0]);
  }

  public function testAdd() {
    $crit = new Criteria('test_field', '=', 'testval');
    
    // Indexed array
    $mrs_fields_indexed = array('chocolate','cookies','rock');
    $crit->add($mrs_fields_indexed, '=', 'yum');
    
    $fields = array('test_field','chocolate','cookies','rock');
    $operators = array('=','','','');
    $values = array('testval','','','');
    
    $this->assertSame($fields, $crit->field);
    $this->assertSame($operators, $crit->operator);
    $this->assertSame($values, $crit->value);
    
    // Assoc. array
    $mrs_fields_assoc = array('chocolate' => 'cookies','they' => 'rock');
    $crit->add($mrs_fields_assoc, '=', 'yum');
    
    $fields[] = 'chocolate';
    $fields[] = 'they';
    $operators[] = '';
    $operators[] = '';
    $values[] = 'cookies';
    $values[] = 'rock';
    
    $this->assertSame($fields, $crit->field);
    $this->assertSame($operators, $crit->operator);
    $this->assertSame($values, $crit->value);
  }

  public function testToArray() {
    $crit = new Criteria('test_field', '=', 'testval', Criteria::CONNECTOR_XOR);
    $shouldBe = array('field' => array('test_field'),'operator' => array('='),'value' => array('testval'),'connector' => 3);
    
    $this->assertSame($shouldBe, (array) $crit);
  }
}
