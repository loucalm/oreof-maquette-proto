<?php

declare(strict_types=1);

namespace App\Repository;

use App\Diplome\Spec\CanvasSpec;
use App\Entity\BaseCanvas;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<BaseCanvas> */
class BaseCanvasRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BaseCanvas::class);
    }

    public function stored(): ?CanvasSpec
    {
        return $this->findOneBy([], ['id' => 'ASC'])?->canvas();
    }

    /** Enregistre l'organisation du modèle de base (flush à la charge de l'appelant). */
    public function store(CanvasSpec $canvas): void
    {
        $row = $this->findOneBy([], ['id' => 'ASC']) ?? new BaseCanvas();
        $this->getEntityManager()->persist($row->setCanvas($canvas));
    }
}
