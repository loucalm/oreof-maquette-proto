<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\NodeType;
use App\Entity\TypeDiplomeVersion;
use App\Formulaire\FormsEditorNav;
use App\Formulaire\ValidationOverview;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Fonctions de l'éditeur de formulaires :
 * - `forms_niveau(niveau, vue)` : niveau affiché (cf. FormsEditorNav::niveau()) ;
 * - `form_checks(form)` : champs obligatoires, règles et bornes d'un formulaire (vue « Complétude ») ;
 * - `forms_copy_sources(fiche, version)` : formulaires recopiables par « + Nouveau ».
 */
final class FormsEditorExtension extends AbstractExtension
{
    public function __construct(
        private readonly ValidationOverview $overview,
        private readonly FormsEditorNav $nav,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('forms_niveau', static fn (?string $niveau, string $vue) => FormsEditorNav::niveau($niveau, $vue)),
            new TwigFunction('form_checks', fn (NodeType $form) => $this->overview->describe($form)),
            new TwigFunction('forms_copy_sources', fn (string $fiche, ?TypeDiplomeVersion $version = null) => $this->nav->copySources($fiche, $version)),
        ];
    }
}
