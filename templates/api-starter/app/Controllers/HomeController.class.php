<?php
namespace App\Controllers;

use Taphra\Config;

class HomeController extends AppController
{
    // GET /
    public function index(): string
    {
        return $this->json(['name' => Config::get('app.app_name'), 'status' => 'ok']);
    }

    // GET /health
    public function health(): string
    {
        return $this->json(['status' => 'ok']);
    }
}
