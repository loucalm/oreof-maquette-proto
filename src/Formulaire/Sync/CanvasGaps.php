<?php

declare(strict_types=1);

namespace App\Formulaire\Sync;

use App\Entity\TypeDiplomeVersion;
use App\Formulaire\CanvasResolver;
use App\Repository\NodeTypeRepository;

/**
 * Écarts des fiches d'une version avec celles de son parent : entrées du parent absentes ici. Une entrée
 * ajoutée au parent et pas encore reprise (à examiner dans la synchro) n'est pas répétée ; les entrées
 * propres à la version ne comptent pas.
 */
final class CanvasGaps
{
    public function __construct(
        private readonly CanvasDiff $diff,
        private readonly CanvasResolver $canvas,
        private readonly CanvasSync $sync,
        private readonly NodeTypeRepository $types,
    ) {
    }

    /** @return list<Gap> dans l'ordre des fiches puis du canevas parent (entrées non datées) */
    public function gaps(TypeDiplomeVersion $version): array
    {
        $states = $this->diff->states($version);
        if (null === $states) {
            return [];
        }
        $pending = [];
        foreach ($this->diff->diff($version) as $item) {
            if (SyncStatus::Local !== $item->status) {
                $pending[$item->id] = true;
            }
        }
        $gaps = [];
        foreach ($states as $fiche => [, , , $parent, $here]) {
            $mine = array_map(static fn ($e) => $e->key, $here);
            foreach ($parent as $entry) {
                if (!\in_array($entry->key, $mine, true) && !isset($pending['entry:'.$fiche.':'.$entry->key])) {
                    $gaps[] = new Gap(Gap::ENTRY, $entry->key, $this->canvas->label($fiche, $entry), $fiche, null);
                }
            }
        }

        return $gaps;
    }

    /**
     * Remet les entrées choisies ; une copie du formulaire restée en base pour la version est réutilisée.
     * Ids inconnus ignorés. Pas de flush.
     *
     * @param list<string> $ids
     */
    public function fix(TypeDiplomeVersion $version, array $ids): int
    {
        $fixed = 0;
        foreach ($this->gaps($version) as $gap) {
            if (!\in_array($gap->id(), $ids, true)) {
                continue;
            }
            $parentEntry = $this->canvas->forConfig($version->getParentVersion()?->config())->entry($gap->group, $gap->key);
            $form = null === $parentEntry || $parentEntry->isBuiltin() ? null : $this->canvas->form($parentEntry);
            $existing = null;
            foreach (null === $form ? [] : $this->types->findCopiesOf($version) as $copy) {
                if ($copy->getOrigin() === $form) {
                    $existing = $copy->getKey();
                }
            }
            $fixed += $this->sync->addEntry($version, $gap->group, $gap->key, $existing) ? 1 : 0;
        }

        return $fixed;
    }
}
