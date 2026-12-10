<?php

declare(strict_types=1);

namespace App\Formulaire\Sync;

/**
 * Un élément (présence d'un champ, réglage, socle, règle, entrée ou ordre d'une fiche) qui diffère entre
 * le parent, l'instantané et la copie. `parent`, `base` et `here` valent null quand l'élément est absent.
 */
final readonly class SyncItem
{
    public function __construct(
        public string $id,
        public SyncStatus $status,
        public string $group,
        public string $label,
        public mixed $parent,
        public mixed $base,
        public mixed $here,
        public bool $selectable,
    ) {
    }

    /** Clé de l'élément (`field`, `locked`, `rule`, `entry`, `order`). */
    public function kind(): string
    {
        return explode(':', $this->id, 2)[0];
    }

    /** Réglage concerné (`label`, `rank`…) ; null pour une présence. */
    public function setting(): ?string
    {
        $parts = explode(':', $this->id);

        return match ($parts[0]) {
            'field' => $parts[2] ?? null,
            'entry' => $parts[3] ?? null,
            default => null,
        };
    }
}
