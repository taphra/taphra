<?php

/**
 * DataStore used by the BC-3 composite-PK battery.
 * Junction table with a two-column primary key (user_id, tag_id).
 * Explicit $dataDefinition skips auto schema retrieval.
 */
class CompatUserTagDataStore extends TestappDataStore {
    var $connection    = 'test_sqlite';
    var $objectName    = 'compat_user_tags';
    var $dataDefinition = array(
        'user_id' => array('type' => 'integer', 'isPrimary' => true,  'Default' => null, 'isNull' => false),
        'tag_id'  => array('type' => 'integer', 'isPrimary' => true,  'Default' => null, 'isNull' => false),
        'note'    => array('type' => 'text',    'isPrimary' => false, 'Default' => '',   'isNull' => false),
    );
}
