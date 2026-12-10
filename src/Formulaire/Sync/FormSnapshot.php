<?php

declare(strict_types=1);

namespace App\Formulaire\Sync;

use App\Entity\NodeType;
use App\Formulaire\FormResolver;

/**
 * Instantané d'un formulaire : champs visibles et leurs réglages résolus, socle, règles d'onglet. Sert à
 * recopier un formulaire et, gardé sur la copie (`syncBase`), à savoir ce que son parent a changé depuis.
 *
 * @phpstan-type Snapshot array{capabilities: array<string, true>, settings: array<string, array<string, mixed>>, locked: list<string>, rules: list<array<string, mixed>>}
 */
final class FormSnapshot
{
    /** Réglages d'un champ comparés par la synchro (la position est comparée en rang dans l'onglet). */
    public const SETTINGS = ['label', 'help', 'required', 'tab'];

    public function __construct(private readonly FormResolver $forms)
    {
    }

    /** @return Snapshot */
    public function take(NodeType $source): array
    {
        $capabilities = [];
        $settings = [];
        $locked = [];
        $rules = [];
        foreach ($this->forms->lineage($source) as $t) {
            array_push($locked, ...$t->getLockedCapabilities());
            foreach ($t->getValidationRules() as $rule) {
                $rules[] = $rule->toArray();
            }
        }
        // drapeaux sans champ du catalogue (code, mutualisable…) : recopiés tels quels
        foreach ($this->forms->capabilities($source) as $key => $on) {
            if ($on) {
                $capabilities[$key] = true;
            }
        }
        $socle = array_flip($locked);
        foreach ($this->forms->fields($source) as $field) {
            $key = $field->getKey();
            $capabilities[$key] = true;
            // un champ du socle est toujours obligatoire
            $settings[$key] = ['label' => $field->label, 'help' => $field->help, 'required' => $field->required || isset($socle[$key]), 'tab' => $field->tab, 'position' => $field->position];
            $addedAt = $source->getFieldSettings()[$key]['addedAt'] ?? null;
            if (null !== $addedAt) {
                $settings[$key]['addedAt'] = $addedAt;
            }
        }

        return [
            'capabilities' => $capabilities,
            'settings' => $settings,
            'locked' => array_values(array_unique(array_filter($locked, static fn (string $k) => isset($capabilities[$k])))),
            'rules' => $rules,
        ];
    }

    /**
     * Éléments comparables un à un : `field:<k>` (présence), `field:<k>:<réglage>`, `field:<k>:rank` (rang
     * dans l'onglet), `locked:<k>`, `rule:<id>`. Un élément absent ne figure pas.
     *
     * @param Snapshot $snapshot
     *
     * @return array<string, mixed>
     */
    public static function flatten(array $snapshot): array
    {
        $flat = [];
        foreach ($snapshot['capabilities'] as $key => $on) {
            if ($on) {
                $flat['field:'.$key] = true;
            }
        }
        $byTab = [];
        foreach ($snapshot['settings'] as $key => $settings) {
            if (!isset($flat['field:'.$key])) {
                continue;
            }
            foreach (self::SETTINGS as $name) {
                $flat['field:'.$key.':'.$name] = $settings[$name] ?? null;
            }
            $byTab[$settings['tab'] ?? ''][$key] = (int) ($settings['position'] ?? 0);
        }
        foreach ($byTab as $positions) {
            asort($positions);
            foreach (array_keys($positions) as $rank => $key) {
                $flat['field:'.$key.':rank'] = $rank;
            }
        }
        foreach ($snapshot['locked'] as $key) {
            $flat['locked:'.$key] = true;
        }
        foreach ($snapshot['rules'] as $rule) {
            $flat['rule:'.$rule['id']] = $rule;
        }

        return $flat;
    }
}
