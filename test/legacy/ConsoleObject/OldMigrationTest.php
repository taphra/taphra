<?php

use Taphra\Migration;
use Taphra\MigrationMethodNotFoundException;
use Taphra\TaphraException;

/**
 * @group taphra
 * @group migration
 *
 * NOTE: The Migration class has changed. These should be rewritten.
 * Run a "php taphra migration help" to see all available options.
 */
class MigrationTest extends \PHPUnit_Framework_TestCase {
  public function testWillThrowExceptionOnInvalidMethod() {
    try {
      Migration::console(array('junk'));
      $this->fail();
    } catch (MigrationMethodNotFoundException $e) {}
  }
  
  public function testWillThrowExceptionWithoutConnectionType() {
    try {
      Migration::console(array('state'));
      $this->fail();
    } catch (MigrationMissingConnectionTypeException $e) {}
  }
  
  public function testCanGetMigrationStateInformationForSpecifiedConnection() {
    $response = Migration::console(array('state', 'MySQL'));
    $this->assertInternalType('string', $response);
  }
  
  public function testCanGetMigrationStateInformationForAllConnections() {
    $response = Migration::console(array('state', 'all'));
    $this->assertInternalType('string', $response);
  }
  
  public function testWontFailOnUnloggedConnectionType() {
    $response = Migration::console(array('state', 'crap'));
    $this->assertInternalType('string', $response);
  }
  
  public function testCanCreateNextMigration() {
    Migration::console(array('create', 'testcode', 'blah_crap'));
    // @TODO Find a solid way to test that the dynamically generated file exists.
  }
  
  public function testWillThrowExceptionWhenMissingMigrateToId() {
    try {
      Migration::console(array('up', 'Dummy'));
      $this->fail();
    } catch (MigrationIdMayNotBeOmittedException $e) {}
  }
  
  public function testWillThrowExceptionWhenGivenBadMigrationId() {
  try {
      Migration::console(array('up', 'Dummy', 'blah'));
      $this->fail();
    } catch (MigrationBadMigrationIdentifierException $e) {}
    
    try {
      Migration::console(array('up', 'Dummy', 'reset'));
      $this->fail();
    } catch (MigrationBadMigrationIdentifierException $e) {}
    
    try {
      Migration::console(array('down', 'Dummy', 'all'));
      $this->fail();
    } catch (MigrationBadMigrationIdentifierException $e) {}
    
    try {
      Migration::console(array('down', 'Dummy', '0'));
      $this->fail();
    } catch (MigrationIdEqualToOrGreaterThanCurrentException $e) {}
    
    try {
      Migration::console(array('up', 'Dummy', '0'));
      $this->fail();
    } catch (MigrationIdEqualToOrLessThanCurrentException $e) {}
  }
  
  public function testWillThrowExceptionWhenNoMigrationFiles() {
    try {
      Migration::console(array('up', 'junk', '1'));
      $this->fail();
    } catch (MigrationNoFilesFoundForConnectionException $e) {}
  }
  
  public function testCanMigrateUpAllTheWay() {
    Migration::console(array('up', 'Dummy', 'all'));
  }
  
  public function testWillThrowExceptionWhenMissingMigrationFile() {
    try {
      Migration::console(array('up', 'Dummy', '2'));
      $this->fail();
    } catch (MigrationMissingMigrationFileException $e) {}
  }
  
  public function testWillThrowExceptionWhenImproperClassName() {
    try {
      Migration::console(array('up', 'badclass', '1'));
      $this->fail();
    } catch (MigrationClassMustBeNamedAsFollowsException $e) {}
  }
  
  public function testCanMigrateDownAllTheWay() {
    Migration::console(array('down', 'Dummy', 'reset'));
  }
  
  public function testCanMigrateUpOne() {
    Migration::console(array('up', 'Dummy', '1'));
  }
  
  public function testCanMigrateDownOne() {
    Migration::console(array('down', 'Dummy', '0'));
  }
  
  /**
   * @afterClass
   */
  public static function cleanUp() {
    unlink(APP_PATH . SEP . 'Migrations' . SEP . 'testcode_1_blahcrap.php');
  }
}
