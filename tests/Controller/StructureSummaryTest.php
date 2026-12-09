<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Formation;
use App\Maquette\Doc\TreeNode;
use App\Maquette\Maquette;
use App\Tests\Support\FormationFactory;
use App\Tests\Support\ResetsDatabase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Résumé « structure et maquette » d'un ELP temporel : affiché dans un bloc à part, avant le
 * formulaire (éditeur) ou les champs (consultation), jamais pour un ELP structurel.
 */
final class StructureSummaryTest extends WebTestCase
{
    use ResetsDatabase;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->resetDatabase();
    }

    public function testTemporalPanelShowsSummaryBeforeForm(): void
    {
        $formation = $this->formation();
        $temporal = $this->firstWhere($formation, static fn (TreeNode $n) => $n->getType()->isTemporel() && $n->getChildren() !== []);

        $crawler = $this->client->request('GET', sprintf('/formations/%d/nodes/%s', $formation->getId(), $temporal->nid));
        self::assertResponseIsSuccessful();

        $summary = $crawler->filter('#node-panel .panel-scroll > .panel-card .ss');
        self::assertCount(1, $summary, 'le résumé est dans son propre bloc');
        self::assertGreaterThan(0, $summary->filter('.ss-card, .ss-section')->count());
        // le bloc du résumé précède celui du formulaire
        $cards = $crawler->filter('#node-panel .panel-scroll > .panel-card');
        self::assertCount(1, $cards->eq(0)->filter('.ss'));
        self::assertCount(1, $cards->eq(1)->filter('#node-form'));
    }

    public function testLeafHoursAreSummedOnTheCard(): void
    {
        $formation = $this->formation();
        $doc = $this->maquette()->open($formation);
        $leaf = null;
        foreach ($doc->allNodes() as $n) {
            if ($n->getType()->isElementLevel()) {
                $leaf = $n;
                break;
            }
        }
        self::assertNotNull($leaf);
        $leaf->setAttribute('hours', ['pres' => ['cm' => 12, 'td' => 7]]);
        $this->maquette()->save($formation, $doc);

        $temporal = $leaf->getParent();
        while (null !== $temporal && !$temporal->getType()->isTemporel()) {
            $temporal = $temporal->getParent();
        }
        self::assertNotNull($temporal);

        $crawler = $this->client->request('GET', sprintf('/formations/%d/nodes/%s', $formation->getId(), $temporal->nid));
        self::assertResponseIsSuccessful();
        $totals = $crawler->filter('.ss .ss-table .ss-total')->each(static fn ($c) => trim($c->text()));
        self::assertContains('19 h', $totals);
    }

    public function testStructuralPanelHasNoSummary(): void
    {
        $formation = $this->formation();
        $structural = $this->firstWhere($formation, static fn (TreeNode $n) => !$n->getType()->isTemporel() && !$n->isParcours());

        $crawler = $this->client->request('GET', sprintf('/formations/%d/nodes/%s', $formation->getId(), $structural->nid));
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.ss'));
    }

    public function testViewPageShowsSummaryForTemporalNodes(): void
    {
        $formation = $this->formation();
        $temporal = $this->firstWhere($formation, static fn (TreeNode $n) => $n->getType()->isTemporel() && $n->getChildren() !== []);

        $crawler = $this->client->request('GET', sprintf('/formations/%d/voir', $formation->getId()));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter(sprintf('[data-rotree-target="detail"][data-node="%s"] .ss', $temporal->nid)));
    }

    private function formation(): Formation
    {
        return FormationFactory::create(static::getContainer())->fromType('L', 3, avecParcours: true, withLeaves: true);
    }

    /** @param callable(TreeNode): bool $match */
    private function firstWhere(Formation $formation, callable $match): TreeNode
    {
        foreach ($this->maquette()->open($formation)->allNodes() as $n) {
            if ($match($n)) {
                return $n;
            }
        }

        self::fail('aucun nœud correspondant');
    }

    private function maquette(): Maquette
    {
        return static::getContainer()->get(Maquette::class);
    }
}
