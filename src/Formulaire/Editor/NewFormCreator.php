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
use App\Repository\NodeTypeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * « + Formulaire » d'une catégorie de l'éditeur : un formulaire vide ajouté en fin de fiche.
 * Dans le modèle de base, il prend une entrée du canevas par défaut ; dans un type de diplôme, il
 * appartient à la version (copie sans origine, tag « ajouté ») et rejoint son canevas.
 */
final class NewFormCreator
{
    public const LABEL = 'Nouveau formulaire';

    public function __construct(
        private readonly NodeTypeRepository $types,
        private readonly CanvasResolver $canvas,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /** @return string identifiant de vue de l'éditeur (`fiche:entrée`) qui ouvre le nouveau formulaire */
    public function create(string $fiche, ?TypeDiplomeVersion $version): string
    {
        if (!\in_array($fiche, CanvasSpec::FORMATION_FICHES, true)) {
            throw new \InvalidArgumentException(sprintf('Fiche « %s » sans formulaire ajoutable.', $fiche));
        }
        $canvas = $this->canvas->forConfig($version?->config());
        $entry = $this->uniqueEntry($canvas, $fiche);
        $suffix = null === $version ? 'base' : (new AsciiSlugger())->slug($version->getTypeDiplome()->getSigle(), '_')->lower()->toString().'_'.$version->startYear();
        $form = (new NodeType($this->uniqueKey('param_'.str_replace('-', '_', $entry).'_'.$fiche.'__'.$suffix), self::LABEL))
            ->setFamily(NodeFamily::Parameter)
            ->setScope(FormScope::from($fiche))
            ->setIcon('ph:note-pencil')
            ->setPosition(200);
        if (null === $version) {
            $last = array_reduce($this->types->findAllOrdered(), static fn (int $max, NodeType $t) => $t->getScope()?->value === $fiche ? max($max, (int) $t->getDefaultEntryPosition()) : $max, 0);
            $form->setDefaultEntryKey($entry)->setDefaultEntryPosition($last + 10);
        } else {
            $form->setOwnerVersion($version)->setCopiedAt(new \DateTimeImmutable());
            $entries = $canvas->entries($fiche);
            $entries[] = new CanvasEntry($entry, $form->getKey(), null, null, false);
            $version->setConfig(VersionConfig::fromArray(['canvas' => $canvas->withEntries($fiche, $entries)->toArray()] + $version->config()->toArray()));
        }
        $this->em->persist($form);
        $this->em->flush();
        $this->types->reset();

        return $fiche.':'.$entry;
    }

    private function uniqueEntry(CanvasSpec $canvas, string $fiche): string
    {
        $key = 'nouveau-formulaire';
        for ($i = 2; null !== $canvas->entry($fiche, $key) || $this->defaultTaken($fiche, $key); ++$i) {
            $key = 'nouveau-formulaire-'.$i;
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
