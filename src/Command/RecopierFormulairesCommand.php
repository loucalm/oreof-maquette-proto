<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\TypeDiplomeVersion;
use App\Formulaire\Copy\VersionFormsCopier;
use App\Maquette\AttributeCatalog;
use App\Repository\NodeTypeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Donne à chaque version de type de diplôme ses propres copies de formulaires (canevas et formulaires
 * des éléments de structure), pour les versions créées avant la recopie. Sans effet sur une version
 * déjà recopiée.
 */
#[AsCommand(name: 'app:formulaires:recopier', description: 'Donne à chaque version de type de diplôme ses propres copies de formulaires.')]
final class RecopierFormulairesCommand
{
    public function __construct(
        private readonly NodeTypeRepository $types,
        private readonly VersionFormsCopier $versions,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $count = 0;
        foreach ($this->em->getRepository(TypeDiplomeVersion::class)->findAll() as $version) {
            $before = \count($this->types->findCopiesOf($version));
            $this->versions->copyVersion($version);
            $count += \count($this->types->findCopiesOf($version)) - $before;
        }

        // copies faites avant que les drapeaux sans champ (code, mutualisable…) soient recopiés : on les rétablit
        $repaired = 0;
        foreach ($this->types->findAll() as $copy) {
            $origin = $copy->getOrigin();
            if (!$copy->isCopy() || null === $origin) {
                continue;
            }
            $missing = array_diff_key(array_intersect_key(array_filter($origin->getCapabilities()), AttributeCatalog::FLAGS), array_filter($copy->getCapabilities()));
            if ([] === $missing) {
                continue;
            }
            $copy->setCapabilities(array_merge($copy->getCapabilities(), $missing));
            $locks = array_intersect(array_keys($missing), $origin->getLockedCapabilities());
            $copy->setLockedCapabilities(array_values(array_unique([...$copy->getLockedCapabilities(), ...$locks])));
            ++$repaired;
        }
        $this->em->flush();

        $io->success(sprintf('%d formulaire(s) recopié(s), %d copie(s) réparée(s).', $count, $repaired));

        return Command::SUCCESS;
    }
}
