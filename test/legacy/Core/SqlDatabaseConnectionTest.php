<?php

use Taphra\SqlDatabaseConnection;

class SqlDatabaseConnectionTest extends PHPUnit_Framework_TestCase {

  private static $db = null;

  private static $connData = array();

  public static function setUpBeforeClass(): void {
		//I've setup test.yml specifically for test config data.
		///app is a template and its regular config must stay empty.
//    $cm = new DatabasesConfigManager();
//    $connData = $cm->get('relational_test_db');
    $cm = new TestConfigManager();
    $connData = $cm->get('database.relational_test_db');
    
    static::$db = new SqlDatabaseConnection($connData['type'], $connData['host'], $connData['port'], $connData['name'], $connData['user'], $connData['password'], $connData['type']);
    
    static::$connData = $connData;
  }

  public function testConnect() {
    $this->assertInstanceOf('SqlDatabaseConnection', static::$db);
  }

  public function testGetRawConnection() {
    $this->assertInstanceOf('PDO', static::$db->getRawConnection());
  }

  public function testSelectDB() {
    $this->assertInstanceOf('SqlDatabaseConnection', static::$db->selectDB(static::$connData['name']));
  }

  /**
   * @TODO There's not currently any CREATE TABLE or BOBBY DROP TABLES (ha!) command in Taphra.
   * Once those exist in an abstracted fashion, we don't need to AssUMe that the testing table exists
   * or tell them to create one. If we're using MySQL, then we'll try create one now.
   */
  public function testExecute() {
    // See above note
    if (static::$connData['type'] !== 'mysql') {
      return true;
    }
    
    $createTable = <<< 'SQLEOF'
CREATE TABLE IF NOT EXISTS `bobby_testable` (
`id` int(11) NOT NULL,
`myfield` int(5) NOT NULL,
PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;
SQLEOF;
    
    $alter = 'ALTER TABLE `bobby_testable` MODIFY `id` int(11) NOT NULL AUTO_INCREMENT,AUTO_INCREMENT=1;';
    
    $this->assertInternalType('integer', static::$db->execute($createTable));
    $this->assertInternalType('integer', static::$db->execute($alter));
    /**

     */
    /*
    try {
      static::$db->execute('crapSQL - The new SQL language');
      $this->fail(); // Epic failure
    } catch (TaphraException $e) {}
    */
  }

  public function testInsert() {
    $response = static::$db->insert(array('myfield' => 2), 'bobby_testable');
    $this->assertSame(true, $response);
  }
  
  public function testFindCount() {
    $response = static::$db->findCount(array('myfield' => 2), 'bobby_testable');
    $this->assertSame('1', $response);
  }
  
  public function testUpdate() {
  	$response = static::$db->update(array('myfield =' => 2), array('myfield' => 3), 'bobby_testable');
  	$this->assertSame(true, $response);
  }
  
  public function testDelete() {
  	$response = static::$db->delete(array('myfield =' => 3), 'bobby_testable');
  	$this->assertSame(1, $response);
  }
  
  public function testQuery()
  {
  	$response = static::$db->query('DROP TABLE `bobby_testable`;');
  	$this->assertSame(array(), $response);
  	
  	/**

  	 */
  	/*
  	try {
      static::$db->query('Crap! It\'s what\'s for dinner...');
      $this->fail(); // Buzzzzzzz...
  	} catch (TaphraException $e) {}
  	*/
  }
}
