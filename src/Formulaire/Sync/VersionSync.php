<?php

declare(strict_types=1);

namespace App\Formulaire\Sync;

use App\Diplome\Spec\CanvasSpec;
use App\Entity\NodeType;
use App\Entity\TypeDiplomeVersion;
use App\Formulaire\CanvasResolver;
use App\Repository\NodeTypeRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Synchro d'une version de diplôme avec son parent : fiches (`CanvasDiff`) et chaque formulaire copié
 * (`FormDiff`). Les éléments s'identifient pour l'écran par « fiches|<id> » ou « <clé du formulaire>|<id> ».
 */
final class VersionSync
{
    public const FICHES = 'fiches';
    public const SEPARATOR = '|';

    public function __construct(
        private readonly FormDiff $forms,
        private readonly FormSync $formSync,
        private readonly CanvasDiff $canvas,
        private readonly CanvasSync $canvasSync,
        private readonly CanvasResolver $resolver,
        private readonly NodeTypeRepository $types,
        private readonly EntityManagerInterface $em,
        private readonly FormGaps $formGaps,
        private readonly CanvasGaps $canvasGaps,
    ) {
    }

    /** @return list<NodeType> copies désignées par les fiches et la structure de la version */
    public function forms(TypeDiplomeVersion $version): array
    {
        $config = $version->config();
        $canvas = $this->resolver->forConfig($config);
        $out = [];
        foreach (CanvasSpec::FORMATION_FICHES as $fiche) {
            foreach ($canvas->entries($fiche) as $entry) {
                $form = $entry->isBuiltin() ? null : $this->resolver->form($entry);
                if (null !== $form) {
                    $out[$form->getKey()] = $form;
                }
            }
        }
        foreach ($config->elementForms as $key) {
            $form = $this->types->findOneByKey($key);
            if (null !== $form) {
                $out[$form->getKey()] = $form;
            }
        }

        return array_values(array_filter($out, static fn (NodeType $f) => $f->getOwnerVersion() === $version));
    }

    /**
     * @return array{fiches: list<SyncItem>, forms: array<string, array{form: NodeType, items: list<SyncItem>}>, entryLabels: array<string, array<string, string>>}
     */
    public function items(TypeDiplomeVersion $version): array
    {
        $forms = [];
        foreach ($this->forms($version) as $form) {
            $forms[$form->getKey()] = ['form' => $form, 'items' => $this->forms->diff($form)];
        }
        $labels = [];
        foreach ([$this->resolver->forConfig($version->config()), $this->resolver->forConfig($version->getParentVersion()?->config())] as $canvas) {
            foreach (CanvasSpec::FORMATION_FICHES as $fiche) {
                foreach ($canvas->entries($fiche) as $entry) {
                    $labels[$fiche][$entry->key] ??= $this->resolver->label($fiche, $entry);
                }
            }
        }

        return ['fiches' => $this->canvas->diff($version), 'forms' => $forms, 'entryLabels' => $labels];
    }

    /** Changements en amont et conflits en attente. */
    public function pendingCount(TypeDiplomeVersion $version): int
    {
        $items = $this->items($version);
        $all = $items['fiches'];
        foreach ($items['forms'] as $form) {
            array_push($all, ...$form['items']);
        }

        return \count(array_filter($all, static fn (SyncItem $i) => SyncStatus::Local !== $i->status));
    }

    /**
     * Écarts avec le parent : entrées de fiches manquantes et, par formulaire copié, champs manquants ou rendus facultatifs.
     *
     * @return array{fiches: list<Gap>, forms: array<string, list<Gap>>}
     */
    public function gaps(TypeDiplomeVersion $version): array
    {
        $forms = [];
        foreach ($this->forms($version) as $form) {
            $forms[$form->getKey()] = $this->formGaps->gaps($form);
        }

        return ['fiches' => $this->canvasGaps->gaps($version), 'forms' => $forms];
    }

    public function gapCount(TypeDiplomeVersion $version): int
    {
        $gaps = $this->gaps($version);

        return \count($gaps['fiches']) + array_sum(array_map(\count(...), $gaps['forms']));
    }

    public function formGapCount(NodeType $form): int
    {
        return \count($this->formGaps->gaps($form));
    }

    /**
     * Reprend les écarts choisis (ids « fiches|… » ou « <clé du formulaire>|… ») en une transaction, flush compris.
     *
     * @param list<string> $ids
     */
    public function fixGaps(TypeDiplomeVersion $version, array $ids): int
    {
        $by = [];
        foreach ($ids as $id) {
            [$scope, $item] = array_pad(explode(self::SEPARATOR, (string) $id, 2), 2, '');
            $by[$scope][] = $item;
        }

        return $this->em->wrapInTransaction(function () use ($version, $by): int {
            $fixed = $this->canvasGaps->fix($version, $by[self::FICHES] ?? []);
            foreach ($this->forms($version) as $form) {
                $fixed += $this->formGaps->fix($form, $by[$form->getKey()] ?? []);
            }
            $this->em->flush();

            return $fixed;
        });
    }

    /** Différences propres à un formulaire copié (changées ici, le parent n'y a pas touché). */
    public function formOwnCount(NodeType $form): int
    {
        return \count(array_filter($this->forms->diff($form), static fn (SyncItem $i) => SyncStatus::Local === $i->status));
    }

    /** Changements en amont et conflits en attente pour un seul formulaire copié. */
    public function formPendingCount(NodeType $form): int
    {
        return \count(array_filter($this->forms->diff($form), static fn (SyncItem $i) => SyncStatus::Local !== $i->status));
    }

    /**
     * Copies qui descendent d'un formulaire du modèle de base (copies de copies comprises), avec leur état :
     * `direct` si le formulaire est leur parent immédiat, `pending` les changements qu'elles n'ont pas repris.
     *
     * @return list<array{form: NodeType, version: TypeDiplomeVersion, direct: bool, pending: int, own: int, gaps: int}>
     */
    public function descendants(NodeType $base): array
    {
        $out = [];
        foreach ($this->types->findDescendantCopies($base) as $copy) {
            if (null !== $copy->getOwnerVersion()) {
                $out[] = ['form' => $copy, 'version' => $copy->getOwnerVersion(), 'direct' => $copy->getOrigin() === $base, 'pending' => $this->formPendingCount($copy), 'own' => $this->formOwnCount($copy), 'gaps' => $this->formGapCount($copy)];
            }
        }

        return $out;
    }

    /** @return list<TypeDiplomeVersion> versions qui ont celle-ci pour parent */
    public function children(?TypeDiplomeVersion $version): array
    {
        return $this->em->getRepository(TypeDiplomeVersion::class)->findBy(['parentVersion' => $version]);
    }

    /**
     * Enfants directs qui ont des changements à recevoir ; `null` : enfants du modèle de base.
     *
     * @return list<array{version: TypeDiplomeVersion, count: int}>
     */
    public function pendingChildren(?TypeDiplomeVersion $parent): array
    {
        $out = [];
        foreach ($this->children($parent) as $child) {
            if (($count = $this->pendingCount($child)) > 0) {
                $out[] = ['version' => $child, 'count' => $count];
            }
        }

        return $out;
    }

    /**
     * Applique la sélection en une transaction ; rend le nombre d'éléments qui ne sont plus en attente.
     *
     * @param list<string>          $selected
     * @param array<string, string> $resolutions
     */
    public function apply(TypeDiplomeVersion $version, array $selected, array $resolutions): int
    {
        $before = $this->pendingCount($version);
        $split = static function (array $ids): array {
            $out = [];
            foreach ($ids as $id) {
                [$scope, $item] = array_pad(explode(self::SEPARATOR, (string) $id, 2), 2, '');
                $out[$scope][] = $item;
            }

            return $out;
        };
        $selectedBy = $split($selected);
        $resolutionsBy = [];
        foreach ($resolutions as $id => $choice) {
            [$scope, $item] = array_pad(explode(self::SEPARATOR, (string) $id, 2), 2, '');
            if (\in_array($choice, ['here', 'parent'], true)) {
                $resolutionsBy[$scope][$item] = $choice;
            }
        }

        $this->em->wrapInTransaction(function () use ($version, $selectedBy, $resolutionsBy): void {
            $this->canvasSync->apply($version, $selectedBy[self::FICHES] ?? [], $resolutionsBy[self::FICHES] ?? []);
            foreach ($this->forms($version) as $form) {
                $key = $form->getKey();
                $this->formSync->apply($form, $selectedBy[$key] ?? [], $resolutionsBy[$key] ?? []);
            }
        });
        $this->types->reset();

        return max(0, $before - $this->pendingCount($version));
    }
}
