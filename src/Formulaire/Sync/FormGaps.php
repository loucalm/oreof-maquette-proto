<?php

declare(strict_types=1);

namespace App\Formulaire\Sync;

use App\Entity\NodeType;
use App\Formulaire\Copy\MissingOriginFields;
use App\Formulaire\FormResolver;
use App\Formulaire\ResolvedField;

/**
 * Écarts de champs d'un formulaire copié avec son parent, sur l'état actuel des deux : champ du parent absent,
 * champ obligatoire chez le parent mais facultatif ici. Un changement du parent pas encore repris (à examiner
 * dans la synchro) n'est pas répété. Libellés, aides, onglets et ajouts de la copie ne comptent pas.
 */
final class FormGaps
{
    public function __construct(
        private readonly FormResolver $forms,
        private readonly MissingOriginFields $missing,
        private readonly FormDiff $diff,
    ) {
    }

    /** @return list<Gap> */
    public function gaps(NodeType $copy): array
    {
        $origin = $copy->getOrigin();
        if (null === $origin || !$copy->isCopy()) {
            return [];
        }
        $pending = [];
        foreach ($this->diff->diff($copy) as $item) {
            if (SyncStatus::Local !== $item->status) {
                $pending[$item->id] = true;
            }
        }
        $settings = $origin->getFieldSettings();
        $date = static fn (string $key) => $settings[$key]['since'] ?? $settings[$key]['addedAt'] ?? null;
        $here = [];
        foreach ($this->forms->fields($copy) as $field) {
            $here[$field->getKey()] = $field;
        }
        $absent = [];
        foreach ($this->missing->missing($copy) as $field) {
            $absent[$field->getKey()] = true;
        }

        $gaps = [];
        foreach ($this->forms->fields($origin) as $field) {
            /** @var ResolvedField $field */
            $key = $field->getKey();
            if (isset($absent[$key]) && !isset($pending['field:'.$key])) {
                $gaps[] = new Gap(Gap::MISSING, $key, $field->label, $field->tab, $date($key));
            } elseif ($field->required && isset($here[$key]) && !$here[$key]->required && !isset($pending['field:'.$key.':required'])) {
                $gaps[] = new Gap(Gap::REQUIRED, $key, $field->label, $field->tab, $date($key));
            }
        }

        return Gap::sort($gaps);
    }

    /**
     * Reprend les écarts choisis ; un id inconnu ou qui n'est plus un écart est ignoré. Pas de flush.
     *
     * @param list<string> $ids
     */
    public function fix(NodeType $copy, array $ids): int
    {
        $fixed = 0;
        foreach ($this->gaps($copy) as $gap) {
            if (!\in_array($gap->id(), $ids, true)) {
                continue;
            }
            if (Gap::MISSING === $gap->kind) {
                $fixed += $this->missing->add($copy, $gap->key) ? 1 : 0;
            } else {
                $copy->setFieldSetting($gap->key, ['required' => true]);
                ++$fixed;
            }
        }
        if ($fixed > 0) {
            $copy->markModified();
        }

        return $fixed;
    }
}
