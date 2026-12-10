<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\TypeDiplomeVersion;
use App\Formulaire\Sync\VersionSync;
use Twig\Attribute\AsTwigFunction;

/** `sync_pending(version)` : changements du parent en attente pour une version (badge de l'onglet Formulaires). */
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
}
