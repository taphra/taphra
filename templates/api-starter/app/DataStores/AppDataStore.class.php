<?php
namespace App\DataStores;

use Taphra\DataStore;

/**
 * Base class for the app's DataStores (one per table), on the app_master
 * connection from app/Config/databases.yml.
 */
class AppDataStore extends DataStore
{
    public $connection = 'app_master';
}
