<?php
namespace App\Controllers;

use App\DataStores\WorldsDataStore;
use Taphra\RestController;

class BenchApiController extends RestController
{
    public function message(string $name): string
    {
        return $this->json(['message' => "Hello, {$name}!"]);
    }

    public function db(): string
    {
        return $this->json(WorldsDataStore::findById(mt_rand(1, 10000)));
    }
}
