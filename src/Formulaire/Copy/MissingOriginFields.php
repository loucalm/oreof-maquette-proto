<?php

declare(strict_types=1);

namespace App\Formulaire\Copy;

use App\Entity\NodeType;
use App\Formulaire\FormResolver;
use App\Formulaire\ResolvedField;

/**
 * Champs du formulaire d'origine absents de la copie : la copie ne suit plus son origine, mais on peut
 * toujours lui ajouter après coup un champ que le modèle propose (« Champs du modèle absents »).
 */
final class MissingOriginFields
{
    public function __construct(private readonly FormResolver $forms)
    {
    }

    /** @return list<ResolvedField> champs visibles de l'origine qui ne sont pas des champs actifs de la copie */
    public function missing(NodeType $copy): array
    {
        $origin = $copy->getOrigin();
        if (null === $origin || !$copy->isCopy()) {
            return [];
        }
        $own = array_filter($copy->getCapabilities());
        $missing = array_values(array_filter(
            $this->forms->fields($origin),
            static fn (ResolvedField $f) => !isset($own[$f->getKey()]) && 'separator' !== $f->getType(),
        ));
        // les plus récemment ajoutés au parent d'abord ; sans date, l'ordre du formulaire
        $settings = $origin->getFieldSettings();
        $added = static fn (ResolvedField $f) => (string) ($settings[$f->getKey()]['addedAt'] ?? '');
        usort($missing, static fn (ResolvedField $a, ResolvedField $b) => $added($b) <=> $added($a));

        return $missing;
    }

    /** Ajoute à la copie le champ de son origine : réglages de l'origine, tag « ajouté », verrou s'il est dans le socle. */
    public function add(NodeType $copy, string $key): bool
    {
        foreach ($this->missing($copy) as $field) {
            if ($field->getKey() === $key) {
                FieldGrafter::graft($copy, $field, $copy->getOrigin()->isCapabilityLocked($key) || \in_array($key, $this->socleOf($copy->getOrigin()), true));

                return true;
            }
        }

        return false;
    }

    /** @return list<string> socle de toute la lignée du formulaire (verrous hérités compris) */
    private function socleOf(NodeType $form): array
    {
        $out = [];
        foreach ($this->forms->lineage($form) as $t) {
            array_push($out, ...$t->getLockedCapabilities());
        }

        return $out;
    }
}
