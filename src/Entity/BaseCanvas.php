<?php

declare(strict_types=1);

namespace App\Entity;

use App\Diplome\Spec\CanvasSpec;
use App\Repository\BaseCanvasRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Organisation des fiches du modèle de base (ordre, entrées masquées), réglée dans l'éditeur de
 * l'administration : c'est ce que recopie un nouveau type de diplôme. Une seule ligne ; sans elle,
 * le canevas par défaut se déduit des formulaires et des écrans intégrés (cf. CanvasDefaults).
 */
#[ORM\Entity(repositoryClass: BaseCanvasRepository::class)]
class BaseCanvas
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** @var array<string, mixed> */
    #[ORM\Column(type: Types::JSON)]
    private array $canvas = [];

    public function getId(): ?int
    {
        return $this->id;
    }

    public function canvas(): CanvasSpec
    {
        return CanvasSpec::fromArray($this->canvas);
    }

    public function setCanvas(CanvasSpec $canvas): self
    {
        $this->canvas = $canvas->toArray();

        return $this;
    }
}
