<?php

namespace App\Http\Controllers;

use App\Models\World;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\View\View;

class BenchController extends Controller
{
    public function hello(): Response
    {
        return response('Hello, World!', 200, ['Content-Type' => 'text/plain']);
    }

    public function message(string $name): JsonResponse
    {
        return response()->json(['message' => "Hello, {$name}!"]);
    }

    public function db(): JsonResponse
    {
        return response()->json(World::find(mt_rand(1, 10000)));
    }

    public function html(): View
    {
        $items = [];
        for ($i = 1; $i <= 20; $i++) {
            $items[] = "Item {$i}: <b>bold</b> & \"double\" 'single'";
        }

        return view('items', ['title' => 'Bench & items', 'items' => $items]);
    }
}
