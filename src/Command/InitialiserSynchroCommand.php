<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\NodeType;
use App\Entity\TypeDiplomeVersion;
use App\Formulaire\Copy\VersionFormsCopier;
use App\Formulaire\Sync\FormSnapshot;
use App\Repository\NodeTypeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Copies et versions créées avant la synchro avec le parent : leur instantané de départ est l'état actuel
 * du parent, elles démarrent « à jour » (leurs écarts actuels comptent comme des choix du diplôme).
 * Idempotente : ne touche que ce qui n'a pas encore d'instantané.
 */
#[AsCommand(name: 'app:formulaires:init-synchro', description: 'Donne aux copies et versions existantes leur instantané de synchro avec le parent.')]
final class InitialiserSynchroCommand
{
    public function __construct(
        private readonly NodeTypeRepository $types,
        private readonly FormSnapshot $snapshots,
        private readonly VersionFormsCopier $versions,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $forms = 0;
        foreach ($this->types->findAll() as $copy) {
            $origin = $copy->getOrigin();
            if (!$copy->isCopy() || null === $origin || null !== $copy->getSyncBase()) {
                continue;
            }
            $copy->setSyncBase($this->snapshots->take($origin))->setSyncedAt($copy->getCopiedAt() ?? new \DateTimeImmutable());
            ++$forms;
        }

        $versions = 0;
        foreach ($this->em->getRepository(TypeDiplomeVersion::class)->findAll() as $version) {
            if (null !== $version->getCanvasSyncBase()) {
                continue;
            }
            $version->setParentVersion($this->parentOf($version));
            $version->setCanvasSyncBase(VersionFormsCopier::ficheEntries($this->versions->parentCanvas($version)))
                ->setCanvasSyncedAt(new \DateTimeImmutable());
            ++$versions;
        }
        $this->em->flush();

        $io->success(\sprintf('%d formulaire(s) et %d version(s) initialisé(s).', $forms, $versions));

        return Command::SUCCESS;
    }

    /** Version propriétaire de l'origine des copies de la version ; null si elles viennent du modèle de base. */
    private function parentOf(TypeDiplomeVersion $version): ?TypeDiplomeVersion
    {
        foreach ($this->types->findCopiesOf($version) as $copy) {
            /** @var NodeType $copy */
            $owner = $copy->getOrigin()?->getOwnerVersion();
            if (null !== $owner && $owner !== $version) {
                return $owner;
            }
        }

        return null;
    }
}
