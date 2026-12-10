<?php

declare(strict_types=1);

namespace App\Diplome;

use App\Entity\NodeType;
use App\Entity\TypeDiplomeVersion;
use App\Repository\NodeTypeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Suppression d'une version de diplôme créée par erreur, avec ses formulaires copiés. Refusée pour la
 * seule version du diplôme, pour une version qu'une formation applique et pour une version parente
 * d'une autre (sa suppression couperait la synchro de l'enfant).
 */
final class VersionRemover
{
    public function __construct(
        private readonly VersionUsage $usage,
        private readonly NodeTypeRepository $types,
        private readonly EntityManagerInterface $em,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /** Raison du refus, ou null si la version peut être supprimée. */
    public function refusal(TypeDiplomeVersion $version): ?string
    {
        $reason = match (true) {
            \count($version->getTypeDiplome()->getVersions()) < 2 => 'only',
            [] !== $this->em->getRepository(TypeDiplomeVersion::class)->findBy(['parentVersion' => $version]) => 'parent',
            [] !== $this->usage->formationsUsing($version) => 'used',
            default => null,
        };

        return null === $reason ? null : $this->translator->trans('diplome.edit.version_delete_refused.'.$reason, [], 'diplome');
    }

    /** @throws \DomainException si la suppression est refusée */
    public function remove(TypeDiplomeVersion $version): void
    {
        if (null !== ($refusal = $this->refusal($version))) {
            throw new \DomainException($refusal);
        }
        $copies = $this->types->findCopiesOf($version);
        // une copie d'une autre version qui partait d'une de ces copies n'a plus de parent
        foreach ($this->types->findAll() as $form) {
            if (\in_array($form->getOrigin(), $copies, true) && !\in_array($form, $copies, true)) {
                $form->setOrigin(null);
            }
        }
        foreach ($copies as $copy) {
            /** @var NodeType $copy */
            $copy->setOrigin(null);
            $this->em->remove($copy);
        }
        $version->getTypeDiplome()->removeVersion($version);
        $this->em->remove($version);
        $this->em->flush();
        $this->types->reset();
    }
}
