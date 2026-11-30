<?php

use Taphra\DatabaseConnection;
use Taphra\SchemaBuilder;

class Migrate_migration_20261129000001_CreateUsersTable
{
    /**
     * Run by `php taphra migrate`: create the users table on the app_master
     * connection (id, name, unique email, password hash, created_at/updated_at).
     */
    public function up(array $args): void
    {
        (new SchemaBuilder(DatabaseConnection::load('app_master')))->create('users', function ($t) {
            $t->id();
            $t->string('name', 100);
            $t->string('email')->unique();
            $t->string('password');
            $t->timestamps();
        });
    }

    /** Run by `php taphra migrate:rollback`: drop the users table and all its rows. */
    public function down(array $args): void
    {
        (new SchemaBuilder(DatabaseConnection::load('app_master')))->dropIfExists('users');
    }
}
