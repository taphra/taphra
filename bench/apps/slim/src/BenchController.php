<?php

declare(strict_types=1);

namespace App;

use PDO;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

final class BenchController
{
    public function __construct(private readonly PDO $pdo, private readonly Twig $twig)
    {
    }

    public function hello(Request $request, Response $response): Response
    {
        $response->getBody()->write('Hello, World!');

        return $response->withHeader('Content-Type', 'text/plain');
    }

    public function message(Request $request, Response $response, array $args): Response
    {
        $response->getBody()->write(json_encode(['message' => "Hello, {$args['name']}!"]));

        return $response->withHeader('Content-Type', 'application/json');
    }

    public function db(Request $request, Response $response): Response
    {
        $statement = $this->pdo->prepare('SELECT id, random_number FROM worlds WHERE id = ?');
        $statement->execute([mt_rand(1, 10000)]);
        $response->getBody()->write(json_encode($statement->fetch()));

        return $response->withHeader('Content-Type', 'application/json');
    }

    public function html(Request $request, Response $response): Response
    {
        $items = [];
        for ($i = 1; $i <= 20; $i++) {
            $items[] = "Item {$i}: <b>bold</b> & \"double\" 'single'";
        }

        return $this->twig->render($response, 'items.html.twig', ['title' => 'Bench & items', 'items' => $items]);
    }
}
