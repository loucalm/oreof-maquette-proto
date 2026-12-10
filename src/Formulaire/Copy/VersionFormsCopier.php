<?php

declare(strict_types=1);

namespace App\Formulaire\Copy;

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
 * Donne à une version de type de diplôme ses propres formulaires : chaque formulaire des fiches
 * formation et parcours de son canevas, et le formulaire de chaque type de niveau de sa structure,
 * est recopié (FormCopier) puis désigné par la configuration de la version (canevas, `elementForms`).
 * La fiche matière garde son formulaire unique. Idempotent : un formulaire qui appartient déjà à la
 * version n'est pas recopié.
 */
final class VersionFormsCopier
{
    public function __construct(
        private readonly FormCopier $copier,
        private readonly CanvasResolver $canvas,
        private readonly NodeTypeRepository $types,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function copyVersion(TypeDiplomeVersion $version): void
    {
        $config = $version->config();
        $suffix = self::suffix($version);
        if (null === $version->getCanvasSyncBase()) {
            $version->setCanvasSyncBase(self::ficheEntries($this->parentCanvas($version)))->setCanvasSyncedAt(new \DateTimeImmutable());
        }
        /** @var array<int, NodeType> $copies source (id d'objet) → copie, pour ne recopier qu'une fois un formulaire partagé */
        $copies = [];
        $copyOf = function (NodeType $source) use ($version, $suffix, &$copies): NodeType {
            if ($source->getOwnerVersion() === $version) {
                return $source;
            }

            return $copies[spl_object_id($source)] ??= $this->copier->copy($source, $version, $suffix);
        };

        $canvas = $this->canvas->forConfig($config);
        foreach (CanvasSpec::FORMATION_FICHES as $fiche) {
            $canvas = $canvas->withEntries($fiche, array_map(function (CanvasEntry $e) use ($copyOf): CanvasEntry {
                $form = $e->isBuiltin() ? null : $this->canvas->form($e);

                return null === $form ? $e : new CanvasEntry($e->key, $copyOf($form)->getKey(), null, $e->label, $e->hidden);
            }, $canvas->entries($fiche)));
        }

        $elementForms = $config->elementForms;
        foreach ($config->structure->levels as $level) {
            $source = $this->types->findOneByKey($config->elementFormFor($level->typeKey) ?? $level->typeKey)
                ?? $this->types->findOneByKey($level->typeKey);
            if (null !== $source) {
                // un type d'élément garde son identité (clé, numérotation, rôle d'EC) : sa copie n'est qu'un
                // formulaire, jamais proposé comme type de nœud
                $copy = $copyOf($source)->setFamily(NodeFamily::Parameter)->setScope(FormScope::Element);
                $elementForms[$level->typeKey] = $copy->getKey();
            }
        }

        $version->setConfig(VersionConfig::fromArray(['canvas' => $canvas->toArray(), 'elementForms' => $elementForms] + $config->toArray()));
        $this->em->flush();
        $this->types->reset();
    }

    /** Canevas du parent de la version : celui de sa version parente, sinon celui du modèle de base. */
    public function parentCanvas(TypeDiplomeVersion $version): CanvasSpec
    {
        return $this->canvas->forConfig($version->getParentVersion()?->config());
    }

    /** Suffixe des clés des copies de la version (`l_2026`). */
    public static function suffix(TypeDiplomeVersion $version): string
    {
        return (new AsciiSlugger())->slug($version->getTypeDiplome()->getSigle(), '_')->lower()->toString().'_'.$version->startYear();
    }

    /** @return array<string, list<array<string, mixed>>> entrées des fiches Formation et Parcours */
    public static function ficheEntries(CanvasSpec $canvas): array
    {
        $out = [];
        foreach (CanvasSpec::FORMATION_FICHES as $fiche) {
            $out[$fiche] = array_map(static fn (CanvasEntry $e) => $e->toArray(), $canvas->entries($fiche));
        }

        return $out;
    }
}
