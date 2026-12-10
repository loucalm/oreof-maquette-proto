<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\NodeType;
use App\Entity\TypeDiplomeVersion;
use App\Formulaire\Sync\VersionSync;
use Twig\Attribute\AsTwigFunction;

/**
 * `sync_pending(version)` : changements du parent en attente pour une version (badge de l'onglet Formulaires) ;
 * `sync_pending_children(version|null)` : enfants qui en ont (bandeau côté parent, null = modèle de base).
 */
final class SyncExtension
{
    public function __construct(private readonly VersionSync $sync)
    {
    }

    #[AsTwigFunction('sync_pending')]
    public function pending(TypeDiplomeVersion $version): int
    {
        return $this->sync->pendingCount($version);
    }

    /** @return list<array{version: TypeDiplomeVersion, count: int}> */
    #[AsTwigFunction('sync_pending_children')]
    public function pendingChildren(?TypeDiplomeVersion $parent): array
    {
        return $this->sync->pendingChildren($parent);
    }

    /** Changements du parent en attente pour un formulaire copié (lien du bandeau « copié de »). */
    #[AsTwigFunction('sync_form_pending')]
    public function formPending(NodeType $form): int
    {
        return $this->sync->formPendingCount($form);
    }

    /** @return list<array{form: NodeType, version: TypeDiplomeVersion, direct: bool, pending: int, own: int}> copies issues d'un formulaire du modèle de base */
    #[AsTwigFunction('sync_descendants')]
    public function descendants(NodeType $base): array
    {
        return $this->sync->descendants($base);
    }

    /** Différences propres à un formulaire copié. */
    #[AsTwigFunction('sync_form_own')]
    public function formOwn(NodeType $form): int
    {
        return $this->sync->formOwnCount($form);
    }

    /** Écarts d'une version avec son parent (fiches et formulaires). */
    #[AsTwigFunction('sync_gaps')]
    public function gaps(TypeDiplomeVersion $version): int
    {
        return $this->sync->gapCount($version);
    }

    /** Écarts d'un formulaire copié avec son parent. */
    #[AsTwigFunction('sync_form_gaps')]
    public function formGaps(NodeType $form): int
    {
        return $this->sync->formGapCount($form);
    }
}
