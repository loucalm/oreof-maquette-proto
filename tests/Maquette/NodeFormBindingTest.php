<?php

declare(strict_types=1);

namespace App\Tests\Maquette;

use App\Diplome\Spec\VersionConfig;
use App\Entity\Formation;
use App\Entity\NodeType;
use App\Entity\TypeDiplome;
use App\Entity\TypeDiplomeVersion;
use App\Maquette\Doc\TreeNode;
use App\Maquette\Maquette;
use App\Repository\NodeTypeRepository;
use App\Tests\Support\DatabaseTestCase;
use App\Tests\Support\FormationFactory;

/** Un nœud de maquette lit ses champs dans le formulaire recopié par la version de sa formation. */
final class NodeFormBindingTest extends DatabaseTestCase
{
    public function testUeCapabilitiesComeFromVersionCopy(): void
    {
        $licence = $this->factory()->fromType('L', 3, 'Licence', withLeaves: true);
        $master = $this->factory()->fromType('M', 2, 'Master', withLeaves: true);
        $copy = $this->copyOf('L', 'ue');
        $copy->setCapabilities(array_diff_key($copy->getCapabilities(), ['competencies' => true]));
        $this->em->flush();

        self::assertFalse($this->ue($licence)->can('competencies'));
        self::assertTrue($this->ue($master)->can('competencies'));
        self::assertSame($copy, $this->ue($licence)->getForm());
        self::assertSame('ue', $this->ue($licence)->getType()->getKey());
    }

    public function testNodeWithoutElementFormsUsesItsType(): void
    {
        // version créée avant la recopie : pas d'elementForms (le document de maquette est mis en cache à la création)
        $version = $this->version('L');
        $version->setConfig(VersionConfig::fromArray(['elementForms' => []] + array_diff_key($version->config()->toArray(), ['elementForms' => 1])));
        $this->em->flush();
        $licence = $this->factory()->fromType('L', 3, 'Licence', withLeaves: true);

        $ue = $this->ue($licence);
        self::assertSame($ue->getType(), $ue->getForm());
        self::assertTrue($ue->can('competencies'));
    }

    public function testAddedNodeIsBoundToCopy(): void
    {
        $licence = $this->factory()->fromType('L', 3, 'Licence', withLeaves: true);
        $doc = $this->maquette()->open($licence);
        $parent = $this->factory()->first($doc, 'ue')->getParent();

        $added = $doc->addNode($parent?->nid, 'ue', 'Nouvelle UE');

        self::assertSame($this->copyOf('L', 'ue'), $added->getForm());
    }

    private function ue(Formation $formation): TreeNode
    {
        $this->em->clear();
        $fresh = $this->em->find(Formation::class, $formation->getId());
        $maquette = static::getContainer()->get(Maquette::class);

        return $this->factory()->first($maquette->open($fresh), 'ue');
    }

    private function copyOf(string $type, string $typeKey): NodeType
    {
        $key = $this->version($type)->config()->elementFormFor($typeKey);
        self::assertNotNull($key);

        return static::getContainer()->get(NodeTypeRepository::class)->findOneByKey($key);
    }

    private function version(string $key): TypeDiplomeVersion
    {
        return $this->em->getRepository(TypeDiplome::class)->findOneBy(['key' => $key])->latestVersion();
    }

    private function maquette(): Maquette
    {
        return static::getContainer()->get(Maquette::class);
    }

    private function factory(): FormationFactory
    {
        return FormationFactory::create(static::getContainer());
    }
}
