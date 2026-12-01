<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\NodeType;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Events;

/**
 * Supprimer un formulaire laisse vivre ses copies : leur origine est retirée (la base SQLite
 * du proto n'applique pas `ON DELETE SET NULL`, les clés étrangères n'y étant pas actives).
 */
#[AsEntityListener(event: Events::preRemove, entity: NodeType::class)]
final class NodeTypeOriginDetacher
{
    public function preRemove(NodeType $removed, PreRemoveEventArgs $args): void
    {
        foreach ($args->getObjectManager()->getRepository(NodeType::class)->findBy(['origin' => $removed]) as $copy) {
            $copy->setOrigin(null);
        }
    }
}
