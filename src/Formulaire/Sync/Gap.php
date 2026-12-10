<?php

declare(strict_types=1);

namespace App\Formulaire\Sync;

/**
 * Écart avec le parent : ce que le parent a et que l'enfant n'a pas (champ absent, champ rendu facultatif,
 * entrée de fiche absente). `group` est l'onglet du champ ou la fiche de l'entrée ; `date` sa date d'ajout chez le parent.
 */
final readonly class Gap
{
    public const MISSING = 'missing';
    public const REQUIRED = 'required';
    public const ENTRY = 'entry';

    public function __construct(
        public string $kind,
        public string $key,
        public string $label,
        public ?string $group,
        public ?string $date,
    ) {
    }

    public function id(): string
    {
        return self::ENTRY === $this->kind ? self::ENTRY.':'.$this->group.':'.$this->key : $this->kind.':'.$this->key;
    }

    /**
     * Les plus récents d'abord ; sans date, après les datés, dans l'ordre reçu.
     *
     * @param list<self> $gaps
     *
     * @return list<self>
     */
    public static function sort(array $gaps): array
    {
        usort($gaps, static fn (self $a, self $b) => ($b->date ?? '') <=> ($a->date ?? ''));

        return $gaps;
    }
}
