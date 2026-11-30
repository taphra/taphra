<?php
namespace App\Controllers;

class BenchController extends AppController
{
    public $layout = 'bench';

    public function hello(): string
    {
        header('Content-Type: text/plain; charset=utf-8');
        return 'Hello, World!';
    }

    public function html(): void
    {
        $this->viewTitle = 'Bench & items';
        $items = [];
        for ($i = 1; $i <= 20; $i++) {
            $items[] = "Item {$i}: <b>bold</b> & \"double\" 'single'";
        }
        $this->items = $items;
        $this->autoRender = true;
    }
}
