<?php

use Taphra\DatabaseConnection;
use Taphra\SchemaBuilder;

class Migrate_migration_20261129000002_CreatePostsTable
{
    /**
     * Run by `php taphra migrate`: create the posts table on the app_master
     * connection, with an index on user_id (the author) for per-user lists.
     */
    public function up(array $args): void
    {
        $schema = new SchemaBuilder(DatabaseConnection::load('app_master'));
        $schema->create('posts', function ($t) {
            $t->id();
            $t->integer('user_id')->index();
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
