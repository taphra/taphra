<?php

declare(strict_types=1);

use Slim\Views\Twig;

return [
    PDO::class => static fn (): PDO => new PDO(
        'sqlite:/data/bench.sqlite',
        null,
        null,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    ),
    Twig::class => static fn (): Twig => Twig::create(
        __DIR__ . '/../templates',
        ['cache' => __DIR__ . '/../var/cache/twig']
    ),
];
