<?php

declare(strict_types=1);

namespace App\Formulaire\Editor;

use App\Diplome\Spec\CanvasEntry;
use App\Diplome\Spec\CanvasSpec;
use App\Diplome\Spec\VersionConfig;
use App\Entity\NodeType;
use App\Entity\TypeDiplomeVersion;
use App\Enum\FormScope;
use App\Enum\NodeFamily;
use App\Formulaire\CanvasResolver;
use App\Formulaire\Copy\FormCopier;
use App\Repository\NodeTypeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * « + Nouveau » de l'éditeur : un formulaire ajouté en fin de fiche, vide ou recopié d'un
 * formulaire choisi (modèle de base ou autre diplôme). Dans le modèle de base, il prend une entrée
 * du canevas par défaut ; dans un type de diplôme, il appartient à la version et rejoint son
 * canevas (vide : ni origine ni date de copie, tag « ajouté » ; recopié : copie qui garde son origine).
 */
final class NewFormCreator
{
    public const LABEL = 'Nouveau formulaire';

    public function __construct(
        private readonly NodeTypeRepository $types,
        private readonly CanvasResolver $canvas,
        private readonly EntityManagerInterface $em,
        private readonly FormCopier $copier,
    ) {
    }

    /**
     * @param NodeType|null $source formulaire à recopier (modèle de base ou autre diplôme) ; null = formulaire vide
     *
     * @return string identifiant de vue de l'éditeur (`fiche:entrée`) qui ouvre le nouveau formulaire
     */
    public function create(string $fiche, ?TypeDiplomeVersion $version, ?NodeType $source = null): string
    {
        if (!\in_array($fiche, CanvasSpec::FORMATION_FICHES, true)) {
            throw new \InvalidArgumentException(sprintf('Fiche « %s » sans formulaire ajoutable.', $fiche));
        }
        if (null !== $source && $source->getScope()?->value !== $fiche) {
            throw new \InvalidArgumentException(sprintf('Le formulaire « %s » n\'appartient pas à la fiche « %s ».', $source->getKey(), $fiche));
        }
        $canvas = $this->canvas->forConfig($version?->config());
        $entry = $this->uniqueEntry($canvas, $fiche, null === $source ? 'nouveau-formulaire' : (new AsciiSlugger())->slug($source->getLabel())->lower()->toString());
        $suffix = null === $version ? 'base' : (new AsciiSlugger())->slug($version->getTypeDiplome()->getSigle(), '_')->lower()->toString().'_'.$version->startYear();

        if (null === $source) {
            $form = (new NodeType($this->uniqueKey('param_'.str_replace('-', '_', $entry).'_'.$fiche.'__'.$suffix), self::LABEL))
                ->setFamily(NodeFamily::Parameter)
                ->setScope(FormScope::from($fiche))
                ->setIcon('ph:note-pencil')
                ->setPosition(200);
            if (null !== $version) {
                $form->setOwnerVersion($version);
            }
            $this->em->persist($form);
        } elseif (null !== $version) {
            $form = $this->copier->copy($source, $version, $suffix);
        } else {
            $form = $this->copier->duplicate($source);
        }

        if (null === $version) {
            $last = array_reduce($this->types->findAllOrdered(), static fn (int $max, NodeType $t) => $t->getScope()?->value === $fiche ? max($max, (int) $t->getDefaultEntryPosition()) : $max, 0);
            $form->setDefaultEntryKey($entry)->setDefaultEntryPosition($last + 10);
        } else {
            $entries = $canvas->entries($fiche);
            $entries[] = new CanvasEntry($entry, $form->getKey(), null, null, false);
            $version->setConfig(VersionConfig::fromArray(['canvas' => $canvas->withEntries($fiche, $entries)->toArray()] + $version->config()->toArray()));
        }
        $this->em->flush();
        $this->types->reset();

        return $fiche.':'.$entry;
    }

    private function uniqueEntry(CanvasSpec $canvas, string $fiche, string $base): string
    {
        $base = '' !== $base ? substr($base, 0, 50) : 'formulaire';
        $key = $base;
        for ($i = 2; null !== $canvas->entry($fiche, $key) || $this->defaultTaken($fiche, $key); ++$i) {
            $key = $base.'-'.$i;
        }

        return $key;
    }

    private function defaultTaken(string $fiche, string $key): bool
    {
        foreach ($this->types->findAllOrdered() as $t) {
            if ($t->getScope()?->value === $fiche && $t->getDefaultEntryKey() === $key) {
                return true;
            }
        }

        return false;
    }

    private function uniqueKey(string $base): string
    {
        $base = substr($base, 0, 60);
        $key = $base;
        for ($i = 2; null !== $this->types->findOneByKey($key); ++$i) {
            $key = $base.'_'.$i;
        }

        return $key;
    }
}
