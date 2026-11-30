<?php

use Taphra\DatabaseConnection;
use Taphra\SchemaBuilder;

/**
 * The posts table the MCP tools read and write.
 */
class Migrate_migration_20261129000001_CreatePostsTable
{
    /** Run by `php taphra migrate`: create the posts table on the app_master connection. */
    public function up(array $args): void
    {
        (new SchemaBuilder(DatabaseConnection::load('app_master')))->create('posts', function ($t) {
            $t->id();
            $t->integer('user_id');
            $t->string('title');
            $t->text('body');
            $t->timestamps();
        });
    }

    /** Run by `php taphra migrate:rollback`: drop the posts table and all its rows. */
    public function down(array $args): void
    {
        (new SchemaBuilder(DatabaseConnection::load('app_master')))->dropIfExists('posts');
    }
}
