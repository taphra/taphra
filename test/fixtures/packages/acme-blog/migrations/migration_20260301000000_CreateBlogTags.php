<?php
namespace Acme\Blog\Migrations;

class Migrate_migration_20260301000000_CreateBlogTags
{
    public $up = 'CREATE TABLE blog_tags (id INTEGER PRIMARY KEY, name TEXT)';
    public $down = 'DROP TABLE blog_tags';
    public $connection = 'app_master';
}
