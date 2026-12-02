<?php

declare(strict_types=1);

namespace App\Diplome\Wizard;

use App\Diplome\Spec\CanvasEntry;
use App\Diplome\Spec\CanvasSpec;
use App\Diplome\Spec\VersionConfig;
use App\Diplome\WizardDraft;
use App\Entity\NodeType;
use App\Enum\NodeFamily;
use App\Form\Diplome\CanvasType;
use App\Formulaire\Builtin\BuiltinScreenRegistry;
use App\Formulaire\CanvasResolver;
use App\Formulaire\FormsEditorNav;
use App\Repository\NodeTypeRepository;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * Étape « Formulaires » : le canevas des fiches formation et parcours (entrées, formulaire de
 * chacune, libellé, masquage, ordre, entrées ajoutées). Elle suit l'étape « Structure » : le
 * canevas dépend de l'autorisation des parcours qui y est réglée.
 */
final class CanvasStep extends AbstractWizardStep
{
    public function __construct(
        private readonly CanvasResolver $canvas,
        private readonly BuiltinScreenRegistry $builtins,
        private readonly NodeTypeRepository $types,
        private readonly FormsEditorNav $nav,
    ) {
    }

    public function key(): string
    {
        return 'formulaires';
    }

    public function position(): int
    {
        return 45;
    }

    public function editable(): bool
    {
        return true;
    }

    public function formType(): string
    {
        return CanvasType::class;
    }

    public function initialData(WizardDraft $draft): array
    {
        $canvas = $this->canvas->forConfig($draft->config());
        $data = [];
        foreach (CanvasSpec::FICHES as $fiche) {
            $data[$fiche] = array_map(
                static fn (CanvasEntry $e, int $i) => ['key' => $e->key, 'builtin' => $e->builtin, 'position' => (string) $i, 'label' => $e->label, 'form' => $e->form, 'hidden' => $e->hidden],
                $canvas->entries($fiche),
                array_keys($canvas->entries($fiche)),
            );
        }

        return $data;
    }

    public function apply(WizardDraft $draft, mixed $formData): void
    {
        $canvas = new CanvasSpec();
        foreach (CanvasSpec::FICHES as $fiche) {
            $rows = array_values($formData[$fiche] ?? []);
            // ordre soumis (rang de chaque ligne), à rang égal l'ordre des lignes
            $order = array_keys($rows);
            usort($order, static fn (int $a, int $b) => [(int) ($rows[$a]['position'] ?? $a), $a] <=> [(int) ($rows[$b]['position'] ?? $b), $b]);

            $entries = [];
            $taken = [];
            foreach ($rows as $row) {
                if (null !== ($existing = self::text($row['key'] ?? null))) {
                    $taken[$existing] = true;
                }
            }
            foreach ($order as $i) {
                $row = $rows[$i];
                $builtin = self::text($row['builtin'] ?? null);
                $label = self::text($row['label'] ?? null);
                $key = self::text($row['key'] ?? null);
                if (null === $key) {
                    // entrée ajoutée : clé tirée de son libellé, à défaut du nom de son formulaire
                    $formKey = self::text($row['form'] ?? null);
                    $key = $this->newKey((string) ($label ?? (null !== $formKey ? $this->types->findOneByKey($formKey)?->getLabel() : null)), $taken);
                    $taken[$key] = true;
                }
                $entries[] = null !== $builtin
                    ? new CanvasEntry($key, null, $builtin, $label, (bool) ($row['hidden'] ?? false))
                    : new CanvasEntry($key, self::text($row['form'] ?? null), null, $label, (bool) ($row['hidden'] ?? false));
            }
            $canvas = $canvas->withEntries($fiche, $entries);
        }

        $config = $draft->configData;
        unset($config['forms']);
        // forConfig() rajoute les écrans intégrés retirés de la saisie
        $config['canvas'] = $this->canvas->forConfig(VersionConfig::fromArray(['canvas' => $canvas->toArray()]))->toArray();
        $draft->configData = $config;
    }

    public function template(): string
    {
        return 'forms';
    }

    public function viewData(WizardDraft $draft): array
    {
        $builtins = [];
        foreach (CanvasSpec::FICHES as $fiche) {
            foreach ($this->builtins->forFiche($fiche) as $screen) {
                $builtins[$fiche][$screen->key()] = ['label' => $screen->label(), 'hideable' => $screen->hideable()];
            }
        }
        $forms = array_values(array_filter($this->types->findAllOrdered(), static fn (NodeType $t) => NodeFamily::Parameter === $t->getFamily() && null !== $t->getScope()));
        // copies de cette version : celles que son canevas désigne
        $referenced = [];
        $canvas = $this->canvas->forConfig($draft->config());
        foreach (CanvasSpec::FICHES as $fiche) {
            foreach ($canvas->entries($fiche) as $entry) {
                if (null !== $entry->form) {
                    $referenced[$entry->form] = true;
                }
            }
        }

        return [
            'builtins' => $builtins,
            'formIds' => array_combine(array_map(static fn (NodeType $t) => $t->getKey(), $forms), array_map(static fn (NodeType $t) => $t->getId(), $forms)),
            'formLabels' => array_combine(array_map(static fn (NodeType $t) => $t->getKey(), $forms), array_map(static fn (NodeType $t) => $t->getLabel(), $forms)),
            'library' => $this->library($forms, $referenced),
            'nav' => $this->nav->forVersion($draft->config()),
            'formTree' => $this->formTree($forms, $referenced),
        ];
    }

    /**
     * Choix du formulaire d'une entrée en deux listes : formulaire du modèle de base, puis la copie de cette
     * version (« Défaut » = le formulaire du modèle de base, recopié à l'enregistrement). Par fiche : les
     * formulaires du modèle de base de sa portée, chacun avec les copies de la version qui en descendent.
     *
     * @param list<NodeType>      $forms
     * @param array<string, true> $referenced clés des formulaires désignés par le canevas de la version
     *
     * @return array<string, array{roots: list<array{key: string, label: string, variants: list<array{key: string, label: string}>}>, rootOf: array<string, string>}>
     */
    private function formTree(array $forms, array $referenced): array
    {
        $out = [];
        foreach (CanvasSpec::FICHES as $fiche) {
            $roots = [];
            $rootOf = [];
            foreach ($forms as $root) {
                if ($fiche !== $root->getScope()?->value || $root->isCopy()) {
                    continue;
                }
                $rootOf[$root->getKey()] = $root->getKey();
                $variants = [];
                foreach ($forms as $copy) {
                    if ($copy->isCopy() && isset($referenced[$copy->getKey()]) && self::rootOf($copy) === $root) {
                        $variants[] = ['key' => $copy->getKey(), 'label' => self::copyLabel($copy)];
                        $rootOf[$copy->getKey()] = $root->getKey();
                    }
                }
                $roots[] = ['key' => $root->getKey(), 'label' => $root->getLabel(), 'variants' => $variants];
            }
            // formulaire de la version sans formulaire de base au bout de sa chaîne (créé dans la version, ou origine supprimée) : choix à part entière
            foreach ($forms as $own) {
                if ($fiche === $own->getScope()?->value && self::isStandalone($own, $referenced)) {
                    $rootOf[$own->getKey()] = $own->getKey();
                    $roots[] = ['key' => $own->getKey(), 'label' => $own->getLabel(), 'variants' => []];
                }
            }
            $out[$fiche] = ['roots' => $roots, 'rootOf' => $rootOf];
        }

        return $out;
    }

    /**
     * Bibliothèque : chaque formulaire du modèle de base, puis en retrait les copies de cette version qui en descendent.
     *
     * @param list<NodeType>      $forms
     * @param array<string, true> $referenced
     *
     * @return list<array{form: NodeType, depth: int}>
     */
    private function library(array $forms, array $referenced): array
    {
        $out = [];
        foreach ($forms as $root) {
            if ($root->isCopy()) {
                continue;
            }
            $out[] = ['form' => $root, 'depth' => 0];
            foreach ($forms as $copy) {
                if ($copy->isCopy() && isset($referenced[$copy->getKey()]) && self::rootOf($copy) === $root) {
                    $out[] = ['form' => $copy, 'depth' => 1];
                }
            }
        }
        foreach ($forms as $own) {
            if (self::isStandalone($own, $referenced)) {
                $out[] = ['form' => $own, 'depth' => 0];
            }
        }

        return $out;
    }

    /** @param array<string, true> $referenced */
    private static function isStandalone(NodeType $form, array $referenced): bool
    {
        return $form->isCopy() && isset($referenced[$form->getKey()]) && self::rootOf($form)->isCopy();
    }

    private static function rootOf(NodeType $form): NodeType
    {
        $root = $form;
        while (null !== $root->getOrigin()) {
            $root = $root->getOrigin();
        }

        return $root;
    }

    private static function copyLabel(NodeType $copy): string
    {
        $version = $copy->getOwnerVersion();

        return null === $version ? $copy->getLabel() : $version->getTypeDiplome()->getLabel().' '.$version->getAnneeUniversitaire();
    }

    /** @param array<string, true> $taken */
    private function newKey(string $label, array $taken): string
    {
        $base = (new AsciiSlugger())->slug('' !== $label ? $label : 'entree')->lower()->toString();
        $key = $base;
        for ($n = 2; isset($taken[$key]); ++$n) {
            $key = $base.'-'.$n;
        }

        return $key;
    }

    private static function text(mixed $value): ?string
    {
        $value = trim((string) $value);

        return '' === $value ? null : $value;
    }
}
