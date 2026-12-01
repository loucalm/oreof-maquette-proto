<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Formation;
use App\Maquette\Maquette;
use App\Tests\Support\FormationFactory;
use App\Tests\Support\ResetsDatabase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Mutualisation d'un ELP avec une liste d'accès, et raccrochement depuis un EC. */
final class NodeMutualisationScopeTest extends WebTestCase
{
    use ResetsDatabase;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->resetDatabase();
    }

    public function testMutualizePanelOffersComposantesFormationsAndParcours(): void
    {
        [$source, $ue] = $this->source('ue', 'UE partagée');
        $cible = $this->factory()->fromType('L', 3, 'Cible')->setComposante('UFR Sciences');
        $this->em->flush();

        $crawler = $this->client->request('GET', sprintf('/formations/%d/nodes/%s/mutualiser', $source->getId(), $ue));

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('input[name="scope[]"][value="composante:UFR Sciences"]'));
        self::assertCount(1, $crawler->filter('input[name="scope[]"][value="formation:'.$cible->getId().'"]'));
        self::assertCount(0, $crawler->filter('input[name="scope[]"][value="formation:'.$source->getId().'"]'));
    }

    public function testOnlyChosenFormationCanAttach(): void
    {
        [$source, $ue] = $this->source('ue', 'UE partagée');
        $allowed = $this->factory()->fromType('L', 3, 'Autorisée', withLeaves: true);
        $other = $this->factory()->fromType('L', 3, 'Autre', withLeaves: true);

        $this->client->request('POST', sprintf('/formations/%d/nodes/%s/mutualize', $source->getId(), $ue), [
            'scope' => ['formation:'.$allowed->getId()],
        ]);
        $this->em->clear();
        self::assertSame(['formation:'.$allowed->getId()], $this->open($source)->node($ue)->getSharedWith());

        $semestre = fn (Formation $f) => $this->factory()->first($this->open($f), 'semestre')->nid;
        $this->client->request('GET', sprintf('/formations/%d/nodes/%s/raccrocher', $allowed->getId(), $semestre($allowed)));
        self::assertSelectorTextContains('turbo-frame#node-panel', 'UE partagée');

        $this->client->request('GET', sprintf('/formations/%d/nodes/%s/raccrocher', $other->getId(), $semestre($other)));
        self::assertSelectorTextNotContains('turbo-frame#node-panel', 'UE partagée');

        $this->client->request('POST', sprintf('/formations/%d/nodes/%s/raccrocher/%d/%s', $other->getId(), $semestre($other), $source->getId(), $ue));
        self::assertResponseStatusCodeSame(404);
    }

    public function testUnmutualizeClearsAccess(): void
    {
        [$source, $ue] = $this->source('ue', 'UE partagée');
        $this->client->request('POST', sprintf('/formations/%d/nodes/%s/mutualize', $source->getId(), $ue), ['scope' => ['composante:UFR']]);
        $this->client->request('POST', sprintf('/formations/%d/nodes/%s/mutualize', $source->getId(), $ue), ['off' => '1']);

        $this->em->clear();
        $node = $this->open($source)->node($ue);
        self::assertFalse($node->isMutualized());
        self::assertSame([], $node->getSharedWith());
    }

    public function testEcAttachesNextToItselfInItsParent(): void
    {
        [$source, $ec] = $this->source('ec', 'EC partagé');
        $this->client->request('POST', sprintf('/formations/%d/nodes/%s/mutualize', $source->getId(), $ec), ['scope' => ['composante:UFR Test']]);
        $target = $this->factory()->fromType('L', 3, 'Cible', withLeaves: true)->setComposante('UFR Test');
        $this->em->flush();
        $targetEc = $this->factory()->first($this->open($target), 'ec');
        $parent = $targetEc->getParent()->nid;

        $crawler = $this->client->request('GET', sprintf('/formations/%d/nodes/%s/raccrocher', $target->getId(), $targetEc->nid));
        self::assertSelectorTextContains('turbo-frame#node-panel', 'EC partagé');
        $action = $crawler->filter('form[action*="/raccrocher/"]')->attr('action');
        self::assertStringContainsString(sprintf('/nodes/%s/raccrocher/', $parent), $action);

        $this->client->request('POST', $action);
        $this->em->clear();
        $labels = array_map(static fn ($n) => $n->label, $this->open($target)->node($parent)->getChildren());
        self::assertContains('EC partagé', $labels);
    }

    public function testMutualizeWithoutAnyAccessIsRefused(): void
    {
        [$source, $ue] = $this->source('ue', 'UE partagée');
        $this->client->request('POST', sprintf('/formations/%d/nodes/%s/mutualize', $source->getId(), $ue), ['scope' => []]);

        $this->em->clear();
        self::assertFalse($this->open($source)->node($ue)->isMutualized());
    }

    public function testModalHasSearchFiltersSummaryAndDisabledConfirm(): void
    {
        [$source, $ue] = $this->source('ue', 'UE partagée');
        $crawler = $this->client->request('GET', sprintf('/formations/%d/nodes/%s/mutualiser', $source->getId(), $ue));

        self::assertCount(1, $crawler->filter('turbo-frame#node-mutualize-frame [data-controller="mutualize"]'));
        self::assertCount(1, $crawler->filter('input[type="search"][data-mutualize-target="search"]'));
        self::assertCount(4, $crawler->filter('[data-mutualize-target="filter"]'));
        self::assertCount(1, $crawler->filter('[data-mutualize-target="summary"]'));
        self::assertNotNull($crawler->filter('button[data-mutualize-target="confirm"]')->attr('disabled'));
    }

    public function testAttachedElementIsSyncedAndGreyed(): void
    {
        [$source, $ue] = $this->source('ue', 'UE partagée');
        $this->client->request('POST', sprintf('/formations/%d/nodes/%s/mutualize', $source->getId(), $ue), ['scope' => ['composante:UFR Test']]);
        $target = $this->factory()->fromType('L', 3, 'Cible', withLeaves: true)->setComposante('UFR Test');
        $this->em->flush();
        $semestre = $this->factory()->first($this->open($target), 'semestre')->nid;
        $this->client->request('POST', sprintf('/formations/%d/nodes/%s/raccrocher/%d/%s', $target->getId(), $semestre, $source->getId(), $ue));

        $this->em->clear();
        $copy = array_values(array_filter($this->open($target)->allNodes(), static fn ($n) => null !== $n->getMutualizedFrom()))[0];
        self::assertNotNull($copy->getAttribute('_syncedAt'));
        $child = $copy->getChildren()[0];

        // panneau : bandeau « raccroché » et champs grisés, sur l'élément comme sur ses enfants
        foreach ([$copy, $child] as $node) {
            $crawler = $this->client->request('GET', sprintf('/formations/%d/nodes/%s', $target->getId(), $node->nid));
            self::assertCount(1, $crawler->filter('[data-synced]'));
            self::assertCount(1, $crawler->filter('fieldset.synced-lock[disabled] input[name="label"]'));
        }

        // enregistrer ne change pas le contenu
        $this->client->request('POST', sprintf('/formations/%d/nodes/%s', $target->getId(), $copy->nid), ['label' => 'Modifié', 'parentId' => $semestre]);
        $this->client->request('POST', sprintf('/formations/%d/nodes/%s', $target->getId(), $child->nid), ['label' => 'Modifié']);
        // rien ne s'ajoute à l'intérieur, rien ne s'en supprime
        $this->client->request('POST', sprintf('/formations/%d/nodes', $target->getId()), ['parentId' => $copy->nid, 'label' => 'Ajout']);
        $this->client->request('POST', sprintf('/formations/%d/nodes/%s/delete', $target->getId(), $child->nid));

        $this->em->clear();
        $doc = $this->open($target);
        self::assertSame('UE partagée', $doc->node($copy->nid)->label);
        self::assertNotSame('Modifié', $doc->node($child->nid)?->label);
        self::assertCount(\count($copy->getChildren()), $doc->node($copy->nid)->getChildren());

        // l'élément raccroché entier reste supprimable
        $this->client->request('POST', sprintf('/formations/%d/nodes/%s/delete', $target->getId(), $copy->nid));
        $this->em->clear();
        self::assertNull($this->open($target)->node($copy->nid));
    }

    /** @return array{Formation, string} formation source et nid de son premier nœud du type, renommé */
    private function source(string $type, string $label): array
    {
        $maquette = static::getContainer()->get(Maquette::class);
        $source = $this->factory()->fromType('L', 3, 'Source', withLeaves: true);
        $doc = $maquette->open($source);
        $node = $this->factory()->first($doc, $type);
        $node->setLabel($label);
        $maquette->save($source, $doc);

        return [$source, $node->nid];
    }

    private function open(Formation $formation)
    {
        $fresh = $this->em->find(Formation::class, $formation->getId());

        return static::getContainer()->get(Maquette::class)->open($fresh);
    }

    private function factory(): FormationFactory
    {
        return FormationFactory::create(static::getContainer());
    }
}
