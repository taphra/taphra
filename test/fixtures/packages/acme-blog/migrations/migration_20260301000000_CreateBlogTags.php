<?php declare(strict_types=1); namespace Acme\Blog\Migrations;

// The namespace on the opening line, after declare(): still found.
class Migrate_migration_20260301000000_CreateBlogTags
{
    public $up = 'CREATE TABLE blog_tags (id INTEGER PRIMARY KEY, name TEXT)';
    public $down = 'DROP TABLE blog_tags';
    public $connection = 'app_master';
}
