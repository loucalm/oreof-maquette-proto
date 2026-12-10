<?php

declare(strict_types=1);

namespace App\Formulaire\Sync;

use App\Entity\NodeType;
use App\Entity\TypeDiplomeVersion;
use App\Formulaire\Copy\VersionFormsCopier;
use App\Repository\NodeTypeRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Change le parent d'une version (une autre version, ou `null` : le modèle de base) sans toucher au contenu
 * de ses formulaires. Chaque copie se rattache au formulaire du nouveau parent issu du même formulaire type ;
 * les instantanés repartent de l'état actuel du nouveau parent. Ce qui manque devient des écarts,
 * le reste des adaptations ; rien n'est « à examiner ».
 */
final class ParentChanger
{
    public function __construct(
        private readonly NodeTypeRepository $types,
        private readonly FormSnapshot $snapshots,
        private readonly VersionFormsCopier $versions,
        private readonly VersionSync $sync,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /** @return list<TypeDiplomeVersion> versions qui peuvent devenir parent : toutes sauf elle-même et ses descendantes */
    public function candidates(TypeDiplomeVersion $version): array
    {
        $excluded = [$version];
        for ($i = 0; $i < \count($excluded); ++$i) {
            array_push($excluded, ...$this->sync->children($excluded[$i]));
        }
        $all = $this->em->getRepository(TypeDiplomeVersion::class)->findAll();
        usort($all, static fn (TypeDiplomeVersion $a, TypeDiplomeVersion $b) => [$a->getTypeDiplome()->getLabel(), $a->getAnneeUniversitaire()] <=> [$b->getTypeDiplome()->getLabel(), $b->getAnneeUniversitaire()]);

        return array_values(array_filter($all, static fn (TypeDiplomeVersion $v) => !\in_array($v, $excluded, true)));
    }

    /** @throws \DomainException si le parent choisi est la version elle-même ou une de ses descendantes */
    public function change(TypeDiplomeVersion $version, ?TypeDiplomeVersion $parent): void
    {
        if (null !== $parent && !\in_array($parent, $this->candidates($version), true)) {
            throw new \DomainException('Une version ne peut pas avoir pour parent elle-même ou une version créée à partir d\'elle.');
        }
        $parentForms = [];
        foreach (null === $parent ? [] : $this->types->findCopiesOf($parent) as $form) {
            $parentForms[self::root($form)->getKey()] = $form;
        }
        $now = new \DateTimeImmutable();
        foreach ($this->types->findCopiesOf($version) as $copy) {
            /** @var NodeType $copy */
            $root = self::root($copy);
            if ($root === $copy) {
                continue; // formulaire propre au diplôme : pas de parent
            }
            $origin = $parentForms[$root->getKey()] ?? $root;
            $copy->setOrigin($origin)->setSyncBase($this->snapshots->take($origin))->setSyncedAt($now);
        }
        $version->setParentVersion($parent);
        $version->setCanvasSyncBase(VersionFormsCopier::ficheEntries($this->versions->parentCanvas($version)))->setCanvasSyncedAt($now);
        $this->em->flush();
    }

    /** Formulaire type dont la copie descend (elle-même si elle n'a pas d'origine). */
    private static function root(NodeType $form): NodeType
    {
        $seen = [];
        while (null !== $form->getOrigin() && $form->isCopy() && !isset($seen[spl_object_id($form)])) {
            $seen[spl_object_id($form)] = true;
            $form = $form->getOrigin();
        }

        return $form;
    }
}
