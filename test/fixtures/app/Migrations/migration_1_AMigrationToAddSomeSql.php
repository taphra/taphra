<?php

class Migrate_migration_1_AMigrationToAddSomeSql {
  var $up = "CREATE TABLE `items` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `shortid` varchar(10) COLLATE utf8_unicode_ci NOT NULL,
  `title` varchar(256) COLLATE utf8_unicode_ci NOT NULL,
  `tags` mediumtext COLLATE utf8_unicode_ci NOT NULL,
  `summary` mediumtext COLLATE utf8_unicode_ci NOT NULL,
  `content` longtext COLLATE utf8_unicode_ci NOT NULL,
  `image` mediumtext COLLATE utf8_unicode_ci NOT NULL,
  `date_authored` datetime NOT NULL,
  `date_published` datetime NOT NULL COMMENT 'raw info about item in json format',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci";
  
  var $down = "DROP TABLE `items`";
  
  var $connection = "relational_db";
  
  public function beforeUp(array $args): void {
//    echo "before up\n";
  }
  
  public function up(array $args): void {
    
  }

  public function afterUp(array $args): void {
//    echo "after up\n";
  }
  
  public function beforeDown(array $args): void {
  
  }
  
  public function down(array $args): void {
  
  }
  
  public function afterDown(array $args): void {
  
  }
}
