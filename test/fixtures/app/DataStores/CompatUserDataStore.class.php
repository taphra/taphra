<?php

/**
 * DataStore used by the Phase -1 backwards compatibility battery.
 * Connects to the in-process SQLite database (test_sqlite connection).
 * Explicit $dataDefinition skips auto schema retrieval (SQLite getSchema not implemented).
 */
class CompatUserDataStore extends TestappDataStore {
    var $connection    = 'test_sqlite';
    var $objectName    = 'compat_users';
    var $dataDefinition = array(
        'id'    => array('type' => 'integer', 'isPrimary' => true,  'Default' => null,  'isNull' => false),
        'name'  => array('type' => 'text',    'isPrimary' => false, 'Default' => '',    'isNull' => false),
        'email' => array('type' => 'text',    'isPrimary' => false, 'Default' => '',    'isNull' => false),
        'score' => array('type' => 'integer', 'isPrimary' => false, 'Default' => 0,     'isNull' => false),
    );
}
