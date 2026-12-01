<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\NodeType;
use App\Entity\TypeDiplome;
use App\Repository\NodeTypeRepository;
use App\Tests\Support\DatabaseTestCase;

/** Copie d'un formulaire : elle garde son origine et appartient à une version de type de diplôme. */
final class NodeTypeCopyTest extends DatabaseTestCase
{
    public function testCopyChainIsFoundFromTheBaseForm(): void
    {
        $versions = fn (string $key) => $this->em->getRepository(TypeDiplome::class)->findOneBy(['key' => $key])->latestVersion();
        $base = (new NodeType('test_base', 'Base'));
        $copieL = (new NodeType('test_copie_l', 'Base'))->setOrigin($base)->setOwnerVersion($versions('L'))->setCopiedAt(new \DateTimeImmutable());
        $copieDeust = (new NodeType('test_copie_deust', 'Base'))->setOrigin($copieL)->setOwnerVersion($versions('LP'))->setCopiedAt(new \DateTimeImmutable());
        $autre = (new NodeType('test_autre', 'Autre'))->setOwnerVersion($versions('M'));
        foreach ([$base, $copieL, $copieDeust, $autre] as $t) {
            $this->em->persist($t);
        }
        $this->em->flush();

        $repo = static::getContainer()->get(NodeTypeRepository::class);
        $repo->reset();

        self::assertSame(
            [$copieL->getId(), $copieDeust->getId()],
            array_map(static fn (NodeType $t) => $t->getId(), $repo->findDescendantCopies($base)),
        );
        self::assertTrue($copieL->isCopy());
        self::assertFalse($base->isCopy());
        $ofMaster = $repo->findCopiesOf($versions('M'));
        self::assertContains($autre, $ofMaster);
        self::assertNotContains($copieL, $ofMaster);
    }

    public function testDeletingOriginKeepsCopy(): void
    {
        $base = new NodeType('test_base', 'Base');
        $copie = (new NodeType('test_copie', 'Base'))->setOrigin($base);
        $this->em->persist($base);
        $this->em->persist($copie);
        $this->em->flush();
        $id = $copie->getId();

        $this->em->remove($base);
        $this->em->flush();
        $this->em->clear();

        $reloaded = $this->em->find(NodeType::class, $id);
        self::assertNotNull($reloaded);
        self::assertNull($reloaded->getOrigin());
    }
}
