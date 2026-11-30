<?php

use App\Http\Controllers\BenchController;
use Illuminate\Support\Facades\Route;

// Benchmark pages. Loaded with the stateless "api" middleware group (no
// session, cookie encryption or CSRF), with no URL prefix (bootstrap/app.php).
Route::get('/hello', [BenchController::class, 'hello']);
Route::get('/json/{name}', [BenchController::class, 'message']);
Route::get('/db', [BenchController::class, 'db']);
Route::get('/html', [BenchController::class, 'html']);
