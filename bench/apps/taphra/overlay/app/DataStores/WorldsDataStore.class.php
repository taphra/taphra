<?php
namespace App\DataStores;

// The primary key is read from the table schema.
class WorldsDataStore extends AppDataStore
{
    public $connection = 'bench';
    public $objectName = 'worlds';
}
