<?php

use Taphra\DocDatabaseConnection;
use Taphra\DatabaseConnection;

class DocDatabaseConnectionTest extends PHPUnit_Framework_TestCase {

  protected $conn = null;

  protected static $instance = null;

  public static function setUpBeforeClass(): void {
    if (empty(static::$instance)) {
      static::$instance = new static();
    }
    
    $cm = new DatabasesConfigManager();
    $connData = $cm->get('document_db');
    static::$instance->conn = new DocDatabaseConnection($connData['type'], $connData['host'], $connData['port'], $connData['name'], $connData['user'], $connData['password']);
  }

  public function testCreateDB() {
    $dbCreate = static::$instance->conn->createDB('testdb8759865865');
  }

  public function testSelectDB() {
    $dbCreate = static::$instance->conn->selectDB('testdb8759865865');
    $this->assertSame('testdb8759865865', (string) $dbCreate);
  }

  public function testInsert() {
    $insert = static::$instance->conn->insert(array('test' => 'blah'), 'testTable');
    $this->assertSame(1.0, $insert['ok']);
  }

  public function testFind() {
    $cursor = static::$instance->conn->find(array('test' => 'blah'), 'testTable');
    $cursor->rewind();
    $first = $cursor->current();
    $this->assertSame('blah', $first['test']);
  }

  public function testUpdate() {
    $update = static::$instance->conn->update(array('test' => 'blah1'), array('test' => 'blah'), 'testTable');
    $this->assertSame(1.0, $update['ok']);
    
    $cursor = static::$instance->conn->find(array('test' => 'blah1'), 'testTable');
    $cursor->rewind();
    $first = $cursor->current();
    $this->assertSame('blah1', $first['test']);
  }

  public function testFindCount() {
    $count = static::$instance->conn->findCount(array('test' => 'blah1'), 'testTable');
    $this->assertSame(1, $count);
  }

  public function testDelete() {
    $deleted = static::$instance->conn->delete(array('test' => 'blah1'), 'testTable');
    $this->assertSame(1.0, $deleted['ok']);
  }

  public function testGetRawConnection() {
    $dbCreate = static::$instance->conn->getRawConnection();
  }

  public function testCall() {
    try {
      $dbCreate = static::$instance->conn->crapCall('blah');
      $this->fail('crapCall should not exist.');
    } catch (TaphraException $e) {
      // Works
    } catch (Exception $e) {
      $this->fail(get_class($e) . ' was thrown instead of TaphraException.');
    }
  }

  public function testDropDB() {
    $dbCreate = static::$instance->conn->dropDB('testdb8759865865');
  }
}
