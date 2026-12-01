<?php

declare(strict_types=1);

namespace App\Formulaire\Copy;

use App\Entity\NodeType;
use App\Formulaire\FormResolver;
use App\Repository\NodeTypeRepository;

/**
 * Proposition d'un champ ajouté à un formulaire du modèle de base aux copies qui en descendent
 * (copies de copies comprises) : seules celles que l'administration coche le reçoivent.
 */
final class FieldProposer
{
    public function __construct(
        private readonly NodeTypeRepository $types,
        private readonly FormResolver $forms,
    ) {
    }

    /** @return list<NodeType> copies descendantes qui n'ont pas encore ce champ */
    public function candidates(NodeType $base, string $key): array
    {
        if ($base->isCopy()) {
            return [];
        }

        return array_values(array_filter(
            $this->types->findDescendantCopies($base),
            static fn (NodeType $copy) => !($copy->getCapabilities()[$key] ?? false),
        ));
    }

    /**
     * Ajoute le champ aux copies choisies, avec ses réglages dans le modèle de base, le tag « ajouté »
     * et le verrou s'il est dans le socle. Les copies hors candidats sont ignorées.
     *
     * @param list<int> $targetIds
     *
     * @return list<NodeType> copies modifiées
     */
    public function apply(NodeType $base, string $key, array $targetIds): array
    {
        $field = null;
        foreach ($this->forms->fields($base) as $f) {
            if ($f->getKey() === $key) {
                $field = $f;
            }
        }
        if (null === $field) {
            return [];
        }
        $done = [];
        foreach ($this->candidates($base, $key) as $copy) {
            if (\in_array($copy->getId(), $targetIds, true)) {
                FieldGrafter::graft($copy, $field, $base->isCapabilityLocked($key));
                $done[] = $copy;
            }
        }

        return $done;
    }
}
