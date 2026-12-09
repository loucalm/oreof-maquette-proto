<?php

declare(strict_types=1);

namespace App\Formulaire;

use App\Entity\FieldDef;
use App\Entity\NodeType;
use App\Repository\FieldDefRepository;
use App\Validation\TabValidator;
use App\Validation\ValidationRule;

/**
 * Ce qui rend une saisie complète pour un formulaire, en lecture : champs obligatoires, règles de
 * validation des onglets et bornes des champs. Sert la page « Règles de validation » de
 * l'administration et la vue « Complétude » de l'éditeur.
 */
final class ValidationOverview
{
    public function __construct(
        private readonly FieldDefRepository $fields,
        private readonly TabValidator $validator,
        private readonly FormResolver $forms,
    ) {
    }

    /**
     * @return array{type: NodeType, rules: list<array{tab: string, text: string}>, bounded: list<FieldDef>, required: list<string>, requiredByTab: array<string, list<string>>}
     */
    public function describe(NodeType $type): array
    {
        $bounded = array_values(array_filter(
            $this->fields->activeOrderedFor($type),
            static fn (FieldDef $f) => null !== $f->getMin() || null !== $f->getMax(),
        ));
        $rules = array_map(fn (ValidationRule $r) => ['tab' => $r->tab, 'text' => $this->validator->describe($r)], $type->getValidationRules());
        $required = [];
        $requiredByTab = [];
        foreach ($this->forms->fields($type) as $field) {
            if ($field->required && !$field->hidden && 'separator' !== $field->getType()) {
                $required[] = $field->label;
                $requiredByTab[$field->tab][] = $field->label;
            }
        }

        return ['type' => $type, 'rules' => $rules, 'bounded' => $bounded, 'required' => $required, 'requiredByTab' => $requiredByTab];
    }

    /** Règles et bornes comparables d'un formulaire à l'autre (une copie diffère-t-elle de sa base ?). */
    public static function signature(array $described): array
    {
        return [$described['rules'], array_map(static fn (FieldDef $f) => [$f->getKey(), $f->getMin(), $f->getMax()], $described['bounded'])];
    }

    public static function isEmpty(array $described): bool
    {
        return [] === $described['rules'] && [] === $described['bounded'];
    }
}
