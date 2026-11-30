<?php
namespace App\DataStores;

use Taphra\DataStore;

/**
 * Base class for the app's DataStores (one per table). Uses the app_master
 * connection from Config/databases.yml; nothing connects until a DataStore
 * is used, so the app runs without a database until you add one.
 */
class AppDataStore extends DataStore
{
    public $connection = 'app_master';
}
