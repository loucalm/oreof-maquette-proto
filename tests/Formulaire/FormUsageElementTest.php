<?php

declare(strict_types=1);

namespace App\Tests\Formulaire;

use App\Entity\NodeType;
use App\Entity\TypeDiplome;
use App\Formulaire\FormUsage;
use App\Tests\Support\DatabaseTestCase;

/** Un formulaire d'élément recopié est utilisé par sa version (garde d'impact, « Utilisé par »). */
final class FormUsageElementTest extends DatabaseTestCase
{
    public function testElementCopyIsUsedByItsVersion(): void
    {
        $version = $this->em->getRepository(TypeDiplome::class)->findOneBy(['key' => 'L'])->latestVersion();
        $copy = $this->em->getRepository(NodeType::class)->findOneBy(['key' => $version->config()->elementFormFor('ue')]);

        $using = static::getContainer()->get(FormUsage::class)->versionsUsing($copy);

        self::assertSame([$version->getId()], array_map(static fn ($v) => $v->getId(), $using));
    }
}
