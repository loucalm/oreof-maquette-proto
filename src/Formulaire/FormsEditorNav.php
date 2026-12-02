<?php

declare(strict_types=1);

namespace App\Formulaire;

use App\Diplome\Spec\CanvasSpec;
use App\Diplome\Spec\VersionConfig;
use App\Entity\NodeType;
use App\Entity\TypeDiplomeVersion;
use App\Enum\NodeFamily;
use App\Formulaire\Editor\CanvasEditor;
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
 * - écran intégré : listé à sa place dans la fiche (ordre, masquage), sans éditeur.
 */
final class FormsEditorNav
{
    public const STRUCTURE = 'structure';

    /** Niveaux de l'éditeur (barre du haut) ; la structure s'affiche sous le parcours, où elle vit. */
    public const NIVEAUX = [CanvasSpec::FORMATION, CanvasSpec::PARCOURS, CanvasSpec::FICHE_MATIERE];
    public const STRUCTURE_NIVEAU = CanvasSpec::PARCOURS;

    /** Types d'élément internes, absents de l'éditeur (cf. NodeTypeController::INTERNAL_KEYS). */
    private const INTERNAL_KEYS = ['bloc_choix'];

    public function __construct(
        private readonly CanvasResolver $canvas,
        private readonly NodeTypeRepository $types,
        private readonly FormResolver $forms,
        private readonly CanvasEditor $editor,
    ) {
    }

    /**
     * Niveau affiché : celui demandé, sinon celui du formulaire ouvert (`fiche:entrée`, `structure:id`), sinon la formation.
     */
    public static function niveau(?string $requested, string $vue): string
    {
        if (\in_array($requested, self::NIVEAUX, true)) {
            return $requested;
        }
        $prefix = explode(':', $vue)[0];
        if (self::STRUCTURE === $prefix) {
            return self::STRUCTURE_NIVEAU;
        }

        return \in_array($prefix, self::NIVEAUX, true) ? $prefix : CanvasSpec::FORMATION;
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
                    'vue' => $fiche.':'.$entry->key,
                    'label' => $this->canvas->label($fiche, $entry),
                    'form' => $form,
                    'builtin' => $entry->isBuiltin(),
                    'editable' => $editable,
                    'added' => null !== $form && $form->isAddedInVersion(),
                    'variant' => null !== $form && $form->isVariant(),
                    'hidden' => $entry->hidden,
                    'hideable' => $this->editor->hideable($fiche, $entry),
                    'fiche' => $fiche,
                    'entry' => $entry->key,
                    'tabs' => null !== $form && !$editable ? $this->tabs($form) : [],
                    'tabKeys' => null === $form ? [] : array_keys($this->tabs($form)),
                ];
            }
            $groups[] = ['key' => $fiche, 'items' => $items];
        }

        return $groups;
    }

    /**
     * Formulaires qu'on peut recopier avec « + Nouveau » dans une fiche : ceux du modèle de base, puis
     * ceux des autres types de diplôme (les copies de la version elle-même sont exclues).
     *
     * @return array{base: list<NodeType>, diplomes: list<NodeType>}
     */
    public function copySources(string $fiche, ?TypeDiplomeVersion $version): array
    {
        $out = ['base' => [], 'diplomes' => []];
        foreach ($this->types->findAllOrdered() as $form) {
            if (NodeFamily::Parameter !== $form->getFamily() || $form->getScope()?->value !== $fiche) {
                continue;
            }
            if (!$form->isCopy()) {
                $out['base'][] = $form;
            } elseif (null === $version || $form->getOwnerVersion()?->getId() !== $version->getId()) {
                $out['diplomes'][] = $form;
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function structureItem(string $label, NodeType $form, bool $editable): array
    {
        return ['vue' => self::STRUCTURE.':'.$form->getId(), 'label' => $label, 'form' => $form, 'builtin' => false, 'editable' => $editable, 'added' => false, 'variant' => $form->isVariant(), 'hidden' => false, 'hideable' => false, 'fiche' => null, 'entry' => null, 'tabs' => $editable ? [] : $this->tabs($form), 'tabKeys' => array_keys($this->tabs($form))];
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
