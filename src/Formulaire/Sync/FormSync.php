<?php

declare(strict_types=1);

namespace App\Formulaire\Sync;

use App\Entity\NodeType;
use App\Formulaire\Copy\FieldGrafter;
use App\Formulaire\FormResolver;
use App\Validation\ValidationRule;

/**
 * Reporte dans une copie les éléments choisis de son parent et fait avancer son instantané (`syncBase`)
 * pour ce qui est traité : changements en amont sélectionnés, conflits tranchés, éléments déjà alignés.
 * Le reste ne bouge pas et sera proposé à nouveau. Pas de flush (à la charge de l'appelant).
 */
final class FormSync
{
    public function __construct(
        private readonly FormDiff $diff,
        private readonly FormResolver $forms,
    ) {
    }

    /**
     * @param list<string>                   $selected    éléments en amont à reporter
     * @param array<string, 'here'|'parent'> $resolutions choix pour les conflits
     *
     * @return bool la copie a changé
     */
    public function apply(NodeType $copy, array $selected, array $resolutions): bool
    {
        $states = $this->diff->states($copy);
        if (null === $states) {
            return false;
        }
        [, , , $parentSnap] = $states;
        $base = $copy->getSyncBase();
        $selected = array_flip($selected);
        $changed = false;

        foreach ($this->diff->diff($copy) as $item) {
            $take = match ($item->status) {
                SyncStatus::Upstream => $item->selectable && isset($selected[$item->id]),
                SyncStatus::Conflict => 'parent' === ($resolutions[$item->id] ?? null) && $item->selectable,
                SyncStatus::Local => false,
            };
            $settle = $take || (SyncStatus::Conflict === $item->status && 'here' === ($resolutions[$item->id] ?? null));
            if ($take) {
                $this->write($copy, $item->id, $parentSnap);
                $changed = true;
            }
            if ($settle) {
                $base = self::advance($base, $item->id, $parentSnap);
            }
        }
        foreach ($this->diff->aligned($copy) as $id) {
            $base = self::advance($base, $id, $parentSnap);
        }

        $copy->setSyncBase($base)->setSyncedAt(new \DateTimeImmutable());
        if ($changed) {
            $copy->markModified();
        }

        return $changed;
    }

    /** @param array<string, mixed> $parent instantané du parent */
    private function write(NodeType $copy, string $id, array $parent): void
    {
        $parts = explode(':', $id);
        $key = $parts[1];
        $inParent = isset($parent['capabilities'][$key]);
        $lockedInParent = \in_array($key, $parent['locked'], true);

        match (true) {
            'field' === $parts[0] && 2 === \count($parts) => $inParent ? $this->add($copy, $key, $parent, $lockedInParent) : $this->remove($copy, $key),
            'field' === $parts[0] => $copy->setFieldSetting($key, 'rank' === $parts[2]
                ? ['position' => $parent['settings'][$key]['position'] ?? 0]
                : [$parts[2] => $parent['settings'][$key][$parts[2]] ?? null]),
            'locked' === $parts[0] => $copy->setLockedCapabilities($lockedInParent
                ? array_values(array_unique([...$copy->getLockedCapabilities(), $key]))
                : array_values(array_diff($copy->getLockedCapabilities(), [$key]))),
            'rule' === $parts[0] => $this->rule($copy, $key, $parent),
            default => null,
        };
    }

    /** @param array<string, mixed> $parent */
    private function add(NodeType $copy, string $key, array $parent, bool $socle): void
    {
        foreach ($this->forms->fields($copy->getOrigin()) as $field) {
            if ($field->getKey() === $key) {
                FieldGrafter::graft($copy, $field, $socle);

                return;
            }
        }
        // drapeau sans champ du catalogue (code, mutualisable…)
        $copy->setCapabilities(array_merge($copy->getCapabilities(), [$key => true]));
        if ($socle) {
            $copy->setLockedCapabilities([...$copy->getLockedCapabilities(), $key]);
        }
    }

    private function remove(NodeType $copy, string $key): void
    {
        if ($copy->isCapabilityLocked($key)) {
            return;
        }
        $copy->setCapabilities(array_diff_key($copy->getCapabilities(), [$key => true]));
    }

    /** @param array<string, mixed> $parent */
    private function rule(NodeType $copy, string $id, array $parent): void
    {
        $copy->removeValidationRule($id);
        foreach ($parent['rules'] as $rule) {
            if ($rule['id'] === $id) {
                $copy->addValidationRule(ValidationRule::fromArray($rule));
            }
        }
    }

    /**
     * L'instantané prend la valeur du parent pour cet élément.
     *
     * @param array<string, mixed> $base
     * @param array<string, mixed> $parent
     *
     * @return array<string, mixed>
     */
    private static function advance(array $base, string $id, array $parent): array
    {
        $parts = explode(':', $id);
        $key = $parts[1];
        switch ($parts[0]) {
            case 'field':
                if (2 === \count($parts)) {
                    unset($base['capabilities'][$key], $base['settings'][$key]);
                    if (isset($parent['capabilities'][$key])) {
                        $base['capabilities'][$key] = true;
                        if (isset($parent['settings'][$key])) {
                            $base['settings'][$key] = $parent['settings'][$key];
                        }
                    }
                    $base = self::advance($base, 'locked:'.$key, $parent);
                    break;
                }
                $name = 'rank' === $parts[2] ? 'position' : $parts[2];
                $base['settings'][$key][$name] = $parent['settings'][$key][$name] ?? null;
                break;
            case 'locked':
                $base['locked'] = array_values(array_diff($base['locked'], [$key]));
                if (\in_array($key, $parent['locked'], true)) {
                    $base['locked'][] = $key;
                }
                break;
            case 'rule':
                $base['rules'] = array_values(array_filter($base['rules'], static fn (array $r) => $r['id'] !== $key));
                foreach ($parent['rules'] as $rule) {
                    if ($rule['id'] === $key) {
                        $base['rules'][] = $rule;
                    }
                }
                break;
        }

        return $base;
    }
}
