<?php
// The same file name as a migration of the app in PackageMigrationsTest: the
// namespace keeps the two classes apart.
namespace Acme\Blog\Migrations;

class Migrate_migration_20260101000000_CreateBlogPosts
{
    public $up = 'CREATE TABLE blog_posts (id INTEGER PRIMARY KEY, title TEXT)';
    public $down = 'DROP TABLE blog_posts';
    public $connection = 'app_master';
}
