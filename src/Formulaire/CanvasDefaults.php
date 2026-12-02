<?php

declare(strict_types=1);

namespace App\Formulaire;

use App\Diplome\Spec\CanvasEntry;
use App\Diplome\Spec\CanvasSpec;
use App\Enum\FormScope;
use App\Formulaire\Builtin\BuiltinScreenRegistry;
use App\Repository\BaseCanvasRepository;
use App\Repository\NodeTypeRepository;

/**
 * Canevas par défaut, construit depuis les données : les formulaires de la bibliothèque
 * qui déclarent une entrée par défaut (NodeType::getDefaultEntryKey(), à son rang
 * getDefaultEntryPosition()) et les écrans intégrés (à leur defaultPosition()). À rang
 * égal, les formulaires passent avant les écrans intégrés.
 *
 * Une fois l'organisation du modèle de base réglée dans l'éditeur (BaseCanvas), elle fait foi :
 * ses entrées dont le formulaire a disparu sont écartées, et un formulaire du modèle de base qui
 * déclare une entrée absente y est ajouté en fin de fiche.
 */
final class CanvasDefaults
{
    public function __construct(
        private readonly NodeTypeRepository $types,
        private readonly BuiltinScreenRegistry $builtins,
        private readonly BaseCanvasRepository $stored,
    ) {
    }

    public function canvas(): CanvasSpec
    {
        $stored = $this->stored->stored();
        if (null !== $stored) {
            return $this->withStored($stored);
        }

        return $this->computed();
    }

    /** Canevas déduit des formulaires et des écrans intégrés, sans organisation enregistrée. */
    public function computed(): CanvasSpec
    {
        $spec = new CanvasSpec();
        foreach (CanvasSpec::FICHES as $fiche) {
            $rows = [];
            foreach ($this->types->findAllOrdered() as $type) {
                if (null !== $type->getDefaultEntryKey() && $type->getScope() === FormScope::from($fiche)) {
                    $rows[] = [$type->getDefaultEntryPosition() ?? 0, 0, $type->getDefaultEntryKey(), new CanvasEntry($type->getDefaultEntryKey(), $type->getKey(), null, null, false)];
                }
            }
            foreach ($this->builtins->forFiche($fiche) as $screen) {
                $rows[] = [$screen->defaultPosition(), 1, $screen->key(), new CanvasEntry($screen->key(), null, $screen->key(), null, false)];
            }
            usort($rows, static fn (array $a, array $b) => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);
            $spec = $spec->withEntries($fiche, array_map(static fn (array $row) => $row[3], $rows));
        }

        return $spec;
    }

    private function withStored(CanvasSpec $stored): CanvasSpec
    {
        $computed = $this->computed();
        foreach (CanvasSpec::FICHES as $fiche) {
            $entries = array_values(array_filter($stored->entries($fiche), fn (CanvasEntry $e) => $e->isBuiltin() || null !== $this->types->findOneByKey((string) $e->form)));
            foreach ($computed->entries($fiche) as $entry) {
                if (!$entry->isBuiltin() && [] === array_filter($entries, static fn (CanvasEntry $e) => $e->key === $entry->key)) {
                    $entries[] = $entry;
                }
            }
            $stored = $stored->withEntries($fiche, $entries);
        }

        return $stored;
    }
}
