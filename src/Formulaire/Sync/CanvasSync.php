<?php

declare(strict_types=1);

namespace App\Formulaire\Sync;

use App\Diplome\Spec\CanvasEntry;
use App\Diplome\Spec\VersionConfig;
use App\Entity\TypeDiplomeVersion;
use App\Formulaire\CanvasResolver;
use App\Formulaire\Copy\FormCopier;
use App\Formulaire\Copy\VersionFormsCopier;

/**
 * Reporte dans les fiches d'une version les éléments choisis de son parent : formulaire ajouté (recopié
 * pour la version), entrée retirée (la copie reste en base avec ses saisies), libellé, masquage, ordre.
 * L'instantané `canvasSyncBase` avance pour ce qui est traité. Pas de flush.
 */
final class CanvasSync
{
    public function __construct(
        private readonly CanvasDiff $diff,
        private readonly CanvasResolver $canvas,
        private readonly FormCopier $copier,
    ) {
    }

    /**
     * @param list<string>                   $selected
     * @param array<string, 'here'|'parent'> $resolutions
     */
    public function apply(TypeDiplomeVersion $version, array $selected, array $resolutions): bool
    {
        $states = $this->diff->states($version);
        if (null === $states) {
            return false;
        }
        $selected = array_flip($selected);
        $canvas = $this->canvas->forConfig($version->config());
        $base = $version->getCanvasSyncBase();
        $changed = false;

        foreach ($this->diff->diff($version) as $item) {
            $take = match ($item->status) {
                SyncStatus::Upstream => isset($selected[$item->id]),
                SyncStatus::Conflict => 'parent' === ($resolutions[$item->id] ?? null),
                SyncStatus::Local => false,
            };
            $settle = $take || (SyncStatus::Conflict === $item->status && 'here' === ($resolutions[$item->id] ?? null));
            $fiche = $item->group;
            $parent = $states[$fiche][3];
            if ($take) {
                $canvas = $canvas->withEntries($fiche, $this->write($version, $canvas->entries($fiche), $item->id, $parent));
                $changed = true;
            }
            if ($settle) {
                $base[$fiche] = self::toArrays(self::advance(array_map(CanvasEntry::fromArray(...), $base[$fiche] ?? []), $item->id, $parent));
            }
        }
        foreach ($this->diff->aligned($version) as $id) {
            $fiche = explode(':', $id)[1];
            $base[$fiche] = self::toArrays(self::advance(array_map(CanvasEntry::fromArray(...), $base[$fiche] ?? []), $id, $states[$fiche][3]));
        }

        if ($changed) {
            $version->setConfig(VersionConfig::fromArray(['canvas' => $canvas->toArray()] + $version->config()->toArray()));
        }
        $version->setCanvasSyncBase($base)->setCanvasSyncedAt(new \DateTimeImmutable());

        return $changed;
    }

    /**
     * Remet dans une fiche de la version une entrée de son parent qui y manque (écart), après sa voisine
     * précédente. `$formKey` : formulaire déjà copié pour la version à réutiliser ; sinon le formulaire
     * du parent est recopié. L'instantané n'avance pas. Pas de flush.
     */
    public function addEntry(TypeDiplomeVersion $version, string $fiche, string $key, ?string $formKey = null): bool
    {
        $states = $this->diff->states($version);
        $parent = $states[$fiche][3] ?? [];
        $fromParent = self::find($parent, $key);
        $canvas = $this->canvas->forConfig($version->config());
        if (null === $fromParent || null !== self::indexOf($canvas->entries($fiche), $key)) {
            return false;
        }
        $entries = null === $formKey
            ? $this->write($version, $canvas->entries($fiche), 'entry:'.$fiche.':'.$key, $parent)
            : self::insertAfterPrevious($canvas->entries($fiche), new CanvasEntry($key, $formKey, null, $fromParent->label, $fromParent->hidden), $parent);
        $canvas = $canvas->withEntries($fiche, $entries);
        $version->setConfig(VersionConfig::fromArray(['canvas' => $canvas->toArray()] + $version->config()->toArray()));

        return true;
    }

    /**
     * @param list<CanvasEntry> $entries entrées de la version
     * @param list<CanvasEntry> $parent
     *
     * @return list<CanvasEntry>
     */
    private function write(TypeDiplomeVersion $version, array $entries, string $id, array $parent): array
    {
        $parts = explode(':', $id);
        if ('order' === $parts[0]) {
            return self::reorder($entries, $parent);
        }
        $key = $parts[2];
        $fromParent = self::find($parent, $key);
        $i = self::indexOf($entries, $key);
        if (3 === \count($parts)) {
            if (null === $fromParent) {
                if (null !== $i && !$entries[$i]->isBuiltin()) {
                    array_splice($entries, $i, 1);
                }

                return $entries;
            }
            if (null !== $i) {
                return $entries;
            }
            $form = $fromParent->isBuiltin() ? null : $this->canvas->form($fromParent);
            $entry = null === $form
                ? $fromParent
                : new CanvasEntry($key, $this->copier->copy($form, $version, VersionFormsCopier::suffix($version))->getKey(), null, $fromParent->label, $fromParent->hidden);

            return self::insertAfterPrevious($entries, $entry, $parent);
        }
        if (null === $i || null === $fromParent) {
            return $entries;
        }
        $e = $entries[$i];
        $entries[$i] = 'label' === $parts[3]
            ? new CanvasEntry($e->key, $e->form, $e->builtin, $fromParent->label, $e->hidden)
            : new CanvasEntry($e->key, $e->form, $e->builtin, $e->label, $fromParent->hidden);

        return $entries;
    }

    /**
     * L'instantané prend l'état du parent pour cet élément.
     *
     * @param list<CanvasEntry> $base
     * @param list<CanvasEntry> $parent
     *
     * @return list<CanvasEntry>
     */
    private static function advance(array $base, string $id, array $parent): array
    {
        $parts = explode(':', $id);
        if ('order' === $parts[0]) {
            return self::reorder($base, $parent);
        }
        $key = $parts[2];
        $fromParent = self::find($parent, $key);
        $i = self::indexOf($base, $key);
        if (3 === \count($parts)) {
            if (null !== $i) {
                array_splice($base, $i, 1);
            }

            return null === $fromParent ? $base : self::insertAfterPrevious($base, $fromParent, $parent);
        }
        if (null !== $i && null !== $fromParent) {
            $e = $base[$i];
            $base[$i] = 'label' === $parts[3]
                ? new CanvasEntry($e->key, $e->form, $e->builtin, $fromParent->label, $e->hidden)
                : new CanvasEntry($e->key, $e->form, $e->builtin, $e->label, $fromParent->hidden);
        }

        return $base;
    }

    /**
     * Les entrées communes prennent l'ordre du parent, dans les places qu'elles occupent ; les autres restent en place.
     *
     * @param list<CanvasEntry> $entries
     * @param list<CanvasEntry> $parent
     *
     * @return list<CanvasEntry>
     */
    private static function reorder(array $entries, array $parent): array
    {
        $mine = array_map(static fn (CanvasEntry $e) => $e->key, $entries);
        $ordered = array_values(array_filter(array_map(static fn (CanvasEntry $e) => $e->key, $parent), static fn (string $k) => \in_array($k, $mine, true)));
        $byKey = [];
        foreach ($entries as $e) {
            $byKey[$e->key] = $e;
        }
        $out = [];
        $next = 0;
        foreach ($entries as $e) {
            $out[] = null !== self::find($parent, $e->key) ? $byKey[$ordered[$next++]] : $e;
        }

        return $out;
    }

    /**
     * Après la voisine précédente dans le parent si la liste l'a, sinon en fin de liste.
     *
     * @param list<CanvasEntry> $entries
     * @param list<CanvasEntry> $parent
     *
     * @return list<CanvasEntry>
     */
    private static function insertAfterPrevious(array $entries, CanvasEntry $entry, array $parent): array
    {
        $at = self::indexOf($parent, $entry->key);
        $previous = null !== $at && $at > 0 ? self::indexOf($entries, $parent[$at - 1]->key) : null;
        if (null === $previous) {
            $entries[] = $entry;

            return $entries;
        }
        array_splice($entries, $previous + 1, 0, [$entry]);

        return $entries;
    }

    /** @param list<CanvasEntry> $entries */
    private static function find(array $entries, string $key): ?CanvasEntry
    {
        $i = self::indexOf($entries, $key);

        return null === $i ? null : $entries[$i];
    }

    /** @param list<CanvasEntry> $entries */
    private static function indexOf(array $entries, string $key): ?int
    {
        foreach ($entries as $i => $e) {
            if ($e->key === $key) {
                return $i;
            }
        }

        return null;
    }

    /**
     * @param list<CanvasEntry> $entries
     *
     * @return list<array<string, mixed>>
     */
    private static function toArrays(array $entries): array
    {
        return array_map(static fn (CanvasEntry $e) => $e->toArray(), $entries);
    }
}
