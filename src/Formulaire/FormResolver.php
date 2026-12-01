<?php

declare(strict_types=1);

namespace App\Formulaire;

use App\Entity\FieldDef;
use App\Entity\NodeType;
use App\Repository\FieldDefRepository;
use App\Validation\ValidationRule;

/**
 * Champs effectifs d'un formulaire (NodeType) : ses capacités (true = champ présent) et
 * ses réglages de champ (libellé, aide, obligatoire, onglet, position) par-dessus la
 * définition partagée (FieldDef). Un formulaire ne dérive d'aucun autre : une copie de
 * type de diplôme est recopiée à plat (cf. App\Formulaire\Copy\FormCopier). Un champ
 * ajouté à une copie après coup (réglage `addedAt`) porte l'origine « ajouté ».
 */
final class FormResolver
{
    public function __construct(private readonly FieldDefRepository $fieldDefs)
    {
    }

    /** @return list<NodeType> le formulaire seul (plus de variantes héritées : gardé pour les appelants qui parcourent une lignée) */
    public function lineage(NodeType $form): array
    {
        return [$form];
    }

    /** @return array<string, bool> capacités fusionnées le long de la lignée */
    public function capabilities(NodeType $form): array
    {
        $merged = [];
        foreach ($this->lineage($form) as $t) {
            foreach ($t->getCapabilities() as $key => $value) {
                $merged[$key] = (bool) $value;
            }
        }

        return $merged;
    }

    /** @return list<ResolvedField> */
    public function fields(NodeType $form, bool $withHidden = false): array
    {
        $lineage = $this->lineage($form);
        $capabilities = $this->capabilities($form);
        $out = [];
        foreach ($this->fieldDefs->allOrdered() as $def) {
            $key = $def->getKey();
            if (!\array_key_exists($key, $capabilities)) {
                continue;
            }
            $field = $this->resolve($def, $lineage, $capabilities[$key]);
            if ($withHidden || !$field->hidden) {
                $out[] = $field;
            }
        }
        usort($out, static fn (ResolvedField $a, ResolvedField $b) => [$a->position, $a->def->getId()] <=> [$b->position, $b->def->getId()]);

        return $out;
    }

    /** @return list<ValidationRule> règles d'onglet de la lignée, racine d'abord */
    public function validationRules(NodeType $form): array
    {
        $rules = [];
        foreach ($this->lineage($form) as $t) {
            array_push($rules, ...$t->getValidationRules());
        }

        return $rules;
    }

    /** @param list<NodeType> $lineage */
    private function resolve(FieldDef $def, array $lineage, bool $active): ResolvedField
    {
        $key = $def->getKey();
        $settings = [];
        $everActive = false;
        $everRequired = $def->isRequired();
        foreach ($lineage as $t) {
            $own = $t->getFieldSettings()[$key] ?? [];
            $settings = array_replace($settings, $own);
            $everActive = $everActive || (bool) ($t->getCapabilities()[$key] ?? false);
            $everRequired = $everRequired || true === ($own['required'] ?? null);
        }

        // un champ verrouillé (propriété dédiée) ne peut être ni masqué ni rendu facultatif
        $locked = $def->isLocked();
        $hidden = $locked ? !$everActive : !$active;
        $required = $locked ? $everRequired : (bool) ($settings['required'] ?? $def->isRequired());

        $label = (string) ($settings['label'] ?? $def->getLabel());
        $help = \array_key_exists('help', $settings) ? $settings['help'] : $def->getHelp();
        $tab = (string) ($settings['tab'] ?? $def->getTab());
        $position = (int) ($settings['position'] ?? $def->getPosition());

        // référence des origines : la définition partagée
        $ref = ['label' => $def->getLabel(), 'help' => $def->getHelp(), 'required' => $def->isRequired(), 'tab' => $def->getTab(), 'position' => $def->getPosition()];

        $origins = [];
        if ($hidden) {
            $origins[] = ResolvedField::HIDDEN;
        } elseif (isset($settings['addedAt'])) {
            $origins[] = ResolvedField::ADDED;
        }
        if ($label !== $ref['label']) {
            $origins[] = ResolvedField::LABEL;
        }
        if ($help !== $ref['help']) {
            $origins[] = ResolvedField::HELP;
        }
        if ($required !== $ref['required']) {
            $origins[] = $required ? ResolvedField::REQUIRED : ResolvedField::OPTIONAL;
        }
        if ($tab !== $ref['tab'] || $position !== $ref['position']) {
            $origins[] = ResolvedField::MOVED;
        }

        return new ResolvedField($def, $label, $help, $required, $tab, $position, $hidden, [] === $origins ? [ResolvedField::INHERITED] : $origins);
    }
}
