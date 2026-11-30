<?php

namespace App\Controller;

use App\Repository\WorldRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class BenchController extends AbstractController
{
    #[Route('/hello', methods: ['GET'])]
    public function hello(): Response
    {
        return new Response('Hello, World!', 200, ['Content-Type' => 'text/plain']);
    }

    #[Route('/json/{name}', methods: ['GET'])]
    public function message(string $name): JsonResponse
    {
        return $this->json(['message' => "Hello, {$name}!"]);
    }

    #[Route('/db', methods: ['GET'])]
    public function db(WorldRepository $worlds): JsonResponse
    {
        $world = $worlds->find(mt_rand(1, 10000));

        return $this->json(['id' => $world->getId(), 'random_number' => $world->getRandomNumber()]);
    }

    #[Route('/html', methods: ['GET'])]
    public function html(): Response
    {
        $items = [];
        for ($i = 1; $i <= 20; $i++) {
            $items[] = "Item {$i}: <b>bold</b> & \"double\" 'single'";
        }

        return $this->render('bench/items.html.twig', ['title' => 'Bench & items', 'items' => $items]);
    }
}
