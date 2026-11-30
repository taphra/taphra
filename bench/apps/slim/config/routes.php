<?php

declare(strict_types=1);

use App\BenchController;
use Slim\App;

return static function (App $app): void {
    $app->get('/hello', [BenchController::class, 'hello']);
    $app->get('/json/{name}', [BenchController::class, 'message']);
    $app->get('/db', [BenchController::class, 'db']);
    $app->get('/html', [BenchController::class, 'html']);
};
