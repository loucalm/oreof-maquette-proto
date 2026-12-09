<?php

declare(strict_types=1);

namespace App\Export\Layout;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * MAQUETTE — classeur déjà calculé par l'éditeur de disposition des exports Excel
 * (assets/controllers/excel_layout_controller.js) : par onglet, ses cellules, fusions et largeurs.
 */
final readonly class LayoutPreview
{
    /**
     * @param list<array{title?: string, cells?: list<array<string, mixed>>, merges?: list<string>, widths?: array<string, int|float>}> $sheets
     */
    public function __construct(
        #[Assert\Count(min: 1, max: 20)]
        #[Assert\All([
            new Assert\Collection(fields: [
                'title' => new Assert\Optional([new Assert\Type('string')]),
                'cells' => new Assert\Optional([new Assert\Type('array'), new Assert\Count(max: 20000)]),
                'merges' => new Assert\Optional([new Assert\All([new Assert\Regex('/^[A-Z]{1,3}\d{1,5}:[A-Z]{1,3}\d{1,5}$/')])]),
                'widths' => new Assert\Optional([new Assert\Type('array')]),
            ], allowExtraFields: true),
        ])]
        public array $sheets = [],
    ) {
    }
}
