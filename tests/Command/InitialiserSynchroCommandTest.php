<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Diplome\NextVersionCreator;
use App\Entity\NodeType;
use App\Entity\TypeDiplome;
use App\Entity\TypeDiplomeVersion;
use App\Formulaire\FormResolver;
use App\Formulaire\Sync\FormSnapshot;
use App\Tests\Support\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/** Les copies et versions créées avant la synchro reçoivent leur instantané de départ. */
final class InitialiserSynchroCommandTest extends DatabaseTestCase
{
    public function testCommandFillsMissingBases(): void
    {
        $licence = $this->em->getRepository(TypeDiplome::class)->findOneBy(['key' => 'L']);
        $previous = $licence->latestVersion();
        $next = static::getContainer()->get(NextVersionCreator::class)->create($licence);
        $this->forget();

        $this->initialiser();

        $snapshots = new FormSnapshot(static::getContainer()->get(FormResolver::class));
        $copies = $this->copies();
        self::assertNotEmpty($copies);
        foreach ($copies as $copy) {
            self::assertSame($snapshots->take($copy->getOrigin()), $copy->getSyncBase(), $copy->getKey());
            self::assertNotNull($copy->getSyncedAt());
        }
        $next = $this->em->find(TypeDiplomeVersion::class, $next->getId());
        self::assertSame($previous->getId(), $next->getParentVersion()?->getId());
        self::assertNull($this->em->find(TypeDiplomeVersion::class, $previous->getId())->getParentVersion());
        foreach ($this->em->getRepository(TypeDiplomeVersion::class)->findAll() as $version) {
            self::assertNotNull($version->getCanvasSyncBase());
        }

        $before = array_map(static fn (NodeType $c) => $c->getSyncBase(), $this->copies());
        $this->initialiser();
        self::assertSame($before, array_map(static fn (NodeType $c) => $c->getSyncBase(), $this->copies()));
    }

    /** Efface les instantanés et les parents, comme pour des données créées avant la synchro. */
    private function forget(): void
    {
        foreach ($this->copies() as $copy) {
            $copy->setSyncBase(null)->setSyncedAt(null);
        }
        foreach ($this->em->getRepository(TypeDiplomeVersion::class)->findAll() as $version) {
            $version->setCanvasSyncBase(null)->setCanvasSyncedAt(null)->setParentVersion(null);
        }
        $this->em->flush();
        $this->em->clear();
    }

    private function initialiser(): void
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('app:formulaires:init-synchro'));
        self::assertSame(0, $tester->execute([]));
        $this->em->clear();
    }

    /** @return list<NodeType> */
    private function copies(): array
    {
        return array_values(array_filter(
            $this->em->getRepository(NodeType::class)->findAll(),
            static fn (NodeType $t) => $t->isCopy() && null !== $t->getOrigin(),
        ));
    }
}
