<?php

class Migrate_migration_3_AThirdMigration {
  var $up = "CREATE TABLE `social_users` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `service` varchar(16) CHARACTER SET latin1 NOT NULL,
  `service_uid` varchar(64) CHARACTER SET latin1 NOT NULL,
  `last_used` datetime NOT NULL,
  `date_connected` datetime NOT NULL,
  `user_info` text CHARACTER SET latin1 NOT NULL,
  `date_created` datetime NOT NULL,
  `date_modified` datetime NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
;";
  var $down = "DROP TABLE `social_users`";
  var $connection = "relational_db";
  
  public function beforeUp(array $args): void {
    
  }
  
  public function up(array $args): void {
    
  }

  public function afterUp(array $args): void {
    
  }
  
  public function beforeDown(array $args): void {
  
  }
  
  public function down(array $args): void {
  
  }
  
  public function afterDown(array $args): void {
  
  }
}
