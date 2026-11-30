<?php

namespace App\Entity;

use App\Repository\WorldRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: WorldRepository::class)]
#[ORM\Table(name: 'worlds')]
class World
{
    #[ORM\Id]
    #[ORM\Column]
    private ?int $id = null;

    // Column random_number (the underscore naming strategy maps it).
    #[ORM\Column]
    private int $randomNumber = 0;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getRandomNumber(): int
    {
        return $this->randomNumber;
    }
}
