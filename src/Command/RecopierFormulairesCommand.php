<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\TypeDiplomeVersion;
use App\Formulaire\Copy\FormCopier;
use App\Formulaire\Copy\VersionFormsCopier;
use App\Repository\NodeTypeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Passage aux formulaires recopiés : chaque ancienne variante est aplatie (son parent devient son
 * origine), puis chaque version de type de diplôme reçoit ses propres copies (canevas et formulaires
 * des éléments de structure). Sans effet sur une version déjà recopiée.
 */
#[AsCommand(name: 'app:formulaires:recopier', description: 'Aplatit les variantes de formulaire et donne à chaque version de type de diplôme ses propres copies.')]
final class RecopierFormulairesCommand
{
    public function __construct(
        private readonly NodeTypeRepository $types,
        private readonly FormCopier $copier,
        private readonly VersionFormsCopier $versions,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        // toutes les lignées sont résolues avant d'en aplatir une seule
        $variants = array_values(array_filter($this->types->findAll(), static fn ($t) => null !== $t->getParent()));
        usort($variants, fn ($a, $b) => \count($this->depth($b)) <=> \count($this->depth($a)));
        foreach ($variants as $variant) {
            $this->copier->flatten($variant);
        }
        $this->em->flush();

        $count = 0;
        foreach ($this->em->getRepository(TypeDiplomeVersion::class)->findAll() as $version) {
            $before = \count($this->types->findCopiesOf($version));
            $this->versions->copyVersion($version);
            $count += \count($this->types->findCopiesOf($version)) - $before;
        }

        $io->success(sprintf('%d variante(s) aplatie(s), %d formulaire(s) recopié(s).', \count($variants), $count));

        return Command::SUCCESS;
    }

    /** @return list<object> lignée au-dessus du formulaire */
    private function depth(object $form): array
    {
        $out = [];
        for ($t = $form->getParent(); null !== $t; $t = $t->getParent()) {
            $out[] = $t;
        }

        return $out;
    }
}
