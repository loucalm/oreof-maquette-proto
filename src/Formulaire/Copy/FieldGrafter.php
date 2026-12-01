<?php

declare(strict_types=1);

namespace App\Formulaire\Copy;

use App\Entity\NodeType;
use App\Formulaire\ResolvedField;

/** Greffe un champ venu d'un autre formulaire sur une copie : ses réglages résolus et la date d'ajout (tag « ajouté »). */
final class FieldGrafter
{
    public static function graft(NodeType $copy, ResolvedField $field, bool $socle): void
    {
        $key = $field->getKey();
        $copy->setCapabilities(array_merge($copy->getCapabilities(), [$key => true]));
        $copy->setFieldSetting($key, [
            'label' => $field->label,
            'help' => $field->help,
            'required' => $field->required || $socle,
            'tab' => $field->tab,
            'position' => $field->position,
            'addedAt' => self::today(),
        ]);
        if ($socle && !$copy->isCapabilityLocked($key)) {
            $copy->setLockedCapabilities([...$copy->getLockedCapabilities(), $key]);
        }
    }

    public static function today(): string
    {
        return (new \DateTimeImmutable())->format('Y-m-d');
    }
}
