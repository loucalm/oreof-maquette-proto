<?php

declare(strict_types=1);

namespace App\Formulaire;

use App\Diplome\Spec\CanvasSpec;
use App\Diplome\Spec\VersionConfig;
use App\Entity\NodeType;
use App\Repository\NodeTypeRepository;

/**
 * Colonne de gauche de l'étape « Formulaires » d'un diplôme : les entrées des fiches formation,
 * parcours et matière, puis les éléments pédagogiques (ELP) de la structure. Chaque élément a un
 * identifiant de vue (`fiche:entrée`, `elp:id`) qui choisit ce que montre la zone centrale.
 *
 * - variante (formulaire propre au diplôme) ou ELP : modifiable dans l'éditeur intégré ;
 * - formulaire partagé : lecture seule, seul « Adapter » est proposé (il crée la variante) ;
 * - écran intégré : listé pour information.
 */
final class DiplomeFormsNav
{
    public const ELP = 'elp';

    public function __construct(
        private readonly CanvasResolver $canvas,
        private readonly NodeTypeRepository $types,
        private readonly FormResolver $forms,
    ) {
    }

    /**
     * @return list<array{key: string, items: list<array{vue: ?string, label: string, form: ?NodeType, builtin: bool, editable: bool, fiche: ?string, entry: ?string, tabs: array<string, list<string>>}>}>
     */
    public function groups(VersionConfig $config): array
    {
        $canvas = $this->canvas->forConfig($config);
        $groups = [];
        foreach (CanvasSpec::FICHES as $fiche) {
            $items = [];
            foreach ($canvas->entries($fiche) as $entry) {
                $form = $this->canvas->form($entry);
                if (!$entry->isBuiltin() && null === $form) {
                    continue;
                }
                $editable = null !== $form && $form->isVariant();
                $items[] = [
                    'vue' => $entry->isBuiltin() ? null : $fiche.':'.$entry->key,
                    'label' => $this->canvas->label($fiche, $entry),
                    'form' => $form,
                    'builtin' => $entry->isBuiltin(),
                    'editable' => $editable,
                    'fiche' => $fiche,
                    'entry' => $entry->key,
                    'tabs' => null !== $form && !$editable ? $this->tabs($form) : [],
                ];
            }
            $groups[] = ['key' => $fiche, 'items' => $items];
        }

        $elp = [];
        foreach ($config->structure->levels as $level) {
            $type = $this->types->findOneByKey($level->typeKey);
            if (null !== $type && !isset($elp[$type->getId()])) {
                $elp[$type->getId()] = ['vue' => self::ELP.':'.$type->getId(), 'label' => $type->getLabel(), 'form' => $type, 'builtin' => false, 'editable' => true, 'fiche' => null, 'entry' => null, 'tabs' => []];
            }
        }
        $groups[] = ['key' => self::ELP, 'items' => array_values($elp)];

        return $groups;
    }

    /** @return array<string, list<string>> libellés des champs d'un formulaire, par onglet (aperçu en lecture seule) */
    private function tabs(NodeType $form): array
    {
        $out = [];
        foreach ($this->forms->fields($form) as $field) {
            $out[$field->tab][] = $field->label;
        }

        return $out;
    }
}
