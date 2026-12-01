<?php

declare(strict_types=1);

namespace App\Formulaire;

use App\Diplome\Spec\CanvasSpec;
use App\Diplome\Spec\VersionConfig;
use App\Entity\NodeType;
use App\Enum\NodeFamily;
use App\Repository\NodeTypeRepository;

/**
 * Colonne de gauche de l'éditeur de formulaires, la même pour le modèle de base (administration) et pour
 * un type de diplôme : une catégorie par fiche (formation, parcours, matière) avec les entrées de son
 * canevas, puis la catégorie « Structure » avec le formulaire de chaque type d'élément. Chaque élément a
 * un identifiant de vue (`fiche:entrée`, `structure:id`) qui choisit le formulaire ouvert à droite.
 *
 * - modèle de base : tout formulaire est modifiable (canevas par défaut, tous les types d'élément) ;
 * - type de diplôme : ses copies sont modifiables ; un formulaire du modèle de base encore désigné
 *   (version pas recopiée) est montré en lecture seule ;
 * - écran intégré : listé pour information.
 */
final class FormsEditorNav
{
    public const STRUCTURE = 'structure';

    /** Types d'élément internes, absents de l'éditeur (cf. NodeTypeController::INTERNAL_KEYS). */
    private const INTERNAL_KEYS = ['bloc_choix'];

    public function __construct(
        private readonly CanvasResolver $canvas,
        private readonly NodeTypeRepository $types,
        private readonly FormResolver $forms,
    ) {
    }

    /** @return list<array{key: string, items: list<array<string, mixed>>}> */
    public function forBase(): array
    {
        $structure = [];
        foreach ($this->types->findAllOrdered() as $type) {
            if (NodeFamily::Structural === $type->getFamily() && !\in_array($type->getKey(), self::INTERNAL_KEYS, true)) {
                $structure[] = $this->structureItem($type->getLabel(), $type, true);
            }
        }

        return [...$this->ficheGroups($this->canvas->forConfig(null), true), ['key' => self::STRUCTURE, 'items' => $structure]];
    }

    /** @return list<array{key: string, items: list<array<string, mixed>>}> */
    public function forVersion(VersionConfig $config): array
    {
        $structure = [];
        foreach ($config->structure->levels as $level) {
            $type = $this->types->findOneByKey($level->typeKey);
            if (null === $type || isset($structure[$type->getKey()])) {
                continue;
            }
            $form = $this->types->findOneByKey((string) $config->elementFormFor($type->getKey())) ?? $type;
            $structure[$type->getKey()] = $this->structureItem($type->getLabel(), $form, $form->isCopy());
        }

        return [...$this->ficheGroups($this->canvas->forConfig($config), false), ['key' => self::STRUCTURE, 'items' => array_values($structure)]];
    }

    /** @return list<array{key: string, items: list<array<string, mixed>>}> */
    private function ficheGroups(CanvasSpec $canvas, bool $base): array
    {
        $groups = [];
        foreach (CanvasSpec::FICHES as $fiche) {
            $items = [];
            foreach ($canvas->entries($fiche) as $entry) {
                $form = $this->canvas->form($entry);
                if (!$entry->isBuiltin() && null === $form) {
                    continue;
                }
                $editable = null !== $form && ($base || $form->isCopy());
                $items[] = [
                    'vue' => $entry->isBuiltin() ? null : $fiche.':'.$entry->key,
                    'label' => $this->canvas->label($fiche, $entry),
                    'form' => $form,
                    'builtin' => $entry->isBuiltin(),
                    'editable' => $editable,
                    'added' => null !== $form && $form->isCopy() && null === $form->getOrigin(),
                    'fiche' => $fiche,
                    'entry' => $entry->key,
                    'tabs' => null !== $form && !$editable ? $this->tabs($form) : [],
                ];
            }
            $groups[] = ['key' => $fiche, 'items' => $items];
        }

        return $groups;
    }

    /** @return array<string, mixed> */
    private function structureItem(string $label, NodeType $form, bool $editable): array
    {
        return ['vue' => self::STRUCTURE.':'.$form->getId(), 'label' => $label, 'form' => $form, 'builtin' => false, 'editable' => $editable, 'added' => false, 'fiche' => null, 'entry' => null, 'tabs' => $editable ? [] : $this->tabs($form)];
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
