<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Maquette\Doc\TreeNode;
use App\Maquette\Maquette;
use App\Tests\Support\FormationFactory;
use App\Tests\Support\ResetsDatabase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Le rendu des champs (panneau d'un nœud, pages paramètre) passe par un gabarit par type de champ. */
final class GenericFieldRenderingTest extends WebTestCase
{
    use ResetsDatabase;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->resetDatabase();
    }

    private function panel(string $typeKey, bool $multi = false, bool $untyped = false): \Symfony\Component\DomCrawler\Crawler
    {
        $formation = FormationFactory::create(static::getContainer())->fromType($multi ? 'M' : 'L', $multi ? 2 : 3, avecParcours: $multi, withLeaves: true);
        if ($untyped) {
            $formation->setTypeDiplome(null);
            $this->em->flush();
        }
        $this->em->clear();
        $fresh = $this->em->find($formation::class, $formation->getId());
        $doc = static::getContainer()->get(Maquette::class)->open($fresh);
        $node = current(array_filter($doc->allNodes(), static fn (TreeNode $n) => $n->typeKey === $typeKey));

        return $this->client->request('GET', sprintf('/formations/%d/nodes/%s', $formation->getId(), $node->nid));
    }

    public function testEcPanelRendersEveryFieldTypeThroughItsTemplate(): void
    {
        $crawler = $this->panel('ec');

        self::assertCount(1, $crawler->filter('input[type=number][name=attr_ects]'));
        self::assertCount(1, $crawler->filter('select[name=attr_ecType]'));
        self::assertCount(1, $crawler->filter('select[name=attr_ficheMatiere]'));
    }

    public function testFieldWithoutAnyComputedOptionIsNotRendered(): void
    {
        // formation sans type de diplôme : aucune nature à proposer, le champ n'apparaît pas
        self::assertCount(0, $this->panel('ec', untyped: true)->filter('[name=attr_natureElement]'));
    }

    public function testEcPanelMcccAndHoursBlocks(): void
    {
        $crawler = $this->panel('ec');

        self::assertGreaterThan(0, $crawler->filter('input[type=radio][name="attr_mccc[type]"]')->count());
        self::assertCount(1, $crawler->filter('input[name="attr_hours[none]"]'));
    }

    public function testUePanelHasTypePlaceholderFromFieldData(): void
    {
        $crawler = $this->panel('ue');

        self::assertSame("Choisir un type d'UE", trim($crawler->filter('select[name=attr_ueType] option[value=""]')->text()));
        self::assertStringContainsString('ECTS (UE)', $crawler->filter('#node-form')->text());
        self::assertStringContainsString('(UE)', $crawler->filter('#node-form')->text());
        self::assertStringContainsString('Transformer en bloc de choix', $crawler->text());
        // la note sur la nature « à choix » est l'infobulle du bouton, pour garder la barre d'actions compacte
        self::assertStringContainsString('n\'assemble aucune alternative', (string) $crawler->filter('.panel-action--purple')->attr('title'));
    }

    public function testFormationParamPageRendersTextareaWithPrefixedName(): void
    {
        $formation = FormationFactory::create(static::getContainer())->fromType('L', 3, withLeaves: true);
        $crawler = $this->client->request('GET', '/formations/'.$formation->getId().'/parametre/presentation');

        self::assertCount(1, $crawler->filter('form[data-fiche=formation] textarea[name="p[objectif]"]'));
    }

    public function testFormationParamPageRendersRadioAndChoiceWithPrefixedNames(): void
    {
        $formation = FormationFactory::create(static::getContainer())->fromType('L', 3, withLeaves: true);
        $crawler = $this->client->request('GET', '/formations/'.$formation->getId().'/parametre/organisation');

        self::assertCount(2, $crawler->filter('input[type=radio][name="p[rncp]"]'));
        self::assertCount(1, $crawler->filter('select[name="p[mention]"]'));
    }

    public function testReadOnlyViewRendersChoiceLabelsThroughViewTemplates(): void
    {
        $formation = FormationFactory::create(static::getContainer())->fromType('L', 3, withLeaves: true);
        // les données d'une fiche passent par la maquette (source de vérité pendant la requête)
        $maquette = static::getContainer()->get(Maquette::class);
        $doc = $maquette->open($formation);
        $doc->setFormationParam('organisation', ['rncp' => 'oui']);
        $maquette->save($formation, $doc);
        $crawler = $this->client->request('GET', '/formations/'.$formation->getId().'/voir');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Oui', $crawler->filter('[data-node="param:organisation"]')->text());
    }

    public function testEctsLabelUsesNonElidingTypeWording(): void
    {
        $crawler = $this->panel('parcours', true);
        self::assertStringContainsString('ECTS (Parcours)', $crawler->filter('#node-form')->text());
        self::assertStringNotContainsString('Transformer en bloc de choix', $crawler->text());
    }

    public function testEveryParamPageRenders(): void
    {
        $factory = FormationFactory::create(static::getContainer());
        $formation = $factory->fromType('L', 3, withLeaves: true);
        $this->client->request('GET', sprintf('/formations/%d/structure', $formation->getId()));
        self::assertResponseIsSuccessful('structure');
        foreach (['organisation', 'presentation'] as $section) {
            $this->client->request('GET', sprintf('/formations/%d/parametre/%s', $formation->getId(), $section));
            self::assertResponseIsSuccessful($section);
        }

        $master = $factory->fromType('M', 2, avecParcours: true);
        $this->em->clear();
        $doc = static::getContainer()->get(Maquette::class)->open($this->em->find($master::class, $master->getId()));
        $parcours = current(array_filter($doc->allNodes(), static fn (TreeNode $n) => $n->isParcours()));
        foreach (['organisation', 'presentation'] as $section) {
            $this->client->request('GET', sprintf('/formations/%d/parcours/%s/parametre/%s', $master->getId(), $parcours->nid, $section));
            self::assertResponseIsSuccessful('parcours '.$section);
        }
    }
}
