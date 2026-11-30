<?php

namespace App\Controllers;

use App\Models\WorldModel;
use CodeIgniter\HTTP\ResponseInterface;

class Bench extends BaseController
{
    public function hello(): ResponseInterface
    {
        return $this->response->setContentType('text/plain')->setBody('Hello, World!');
    }

    public function message(string $name): ResponseInterface
    {
        return $this->response->setJSON(['message' => "Hello, {$name}!"]);
    }

    public function db(): ResponseInterface
    {
        return $this->response->setJSON(model(WorldModel::class)->find(mt_rand(1, 10000)));
    }

    public function html(): string
    {
        $items = [];
        for ($i = 1; $i <= 20; $i++) {
            $items[] = "Item {$i}: <b>bold</b> & \"double\" 'single'";
        }

        return view('items', ['title' => 'Bench & items', 'items' => $items]);
    }
}
