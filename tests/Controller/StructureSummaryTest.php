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

    public function testEachElementHasACompletenessBadge(): void
    {
        $formation = $this->formation();
        $temporal = $this->firstWhere($formation, static fn (TreeNode $n) => $n->getType()->isTemporel() && $n->getChildren() !== []);

        $crawler = $this->client->request('GET', sprintf('/formations/%d/nodes/%s', $formation->getId(), $temporal->nid));
        $summary = $crawler->filter('.ss');

        // une carte (UE…) et chaque ligne du tableau portent leur badge
        self::assertSame($summary->filter('.ss-card')->count(), $summary->filter('.ss-card-head .ss-status')->count());
        self::assertSame($summary->filter('.ss-table tbody tr')->count(), $summary->filter('.ss-table tbody .ss-status')->count());
        $labels = ['ok' => 'Complet', 'incomplete' => 'Incomplet', 'empty' => 'Vide'];
        $summary->filter('.ss-status')->each(static function ($b) use ($labels) {
            self::assertSame($labels[$b->attr('data-status')], trim($b->text()));
        });
    }

    public function testMcccBadgeOpensADetailModal(): void
    {
        $formation = $this->formation();
        $doc = $this->maquette()->open($formation);
        $leaf = null;
        foreach ($doc->allNodes() as $n) {
            if ($n->getType()->isElementLevel() && ($n->effectiveCapabilities()['mccc'] ?? false)) {
                $leaf = $n;
                break;
            }
        }
        self::assertNotNull($leaf);
        $leaf->setAttribute('mccc', ['type' => 'CCI', 'evaluations' => [['type' => 'cc', 'weight' => 40, 'duree' => 90], ['type' => 'oral', 'weight' => 60]], 'assiduite' => true]);
        $this->maquette()->save($formation, $doc);

        $temporal = $leaf->getParent();
        while (null !== $temporal && !$temporal->getType()->isTemporel()) {
            $temporal = $temporal->getParent();
        }
        $crawler = $this->client->request('GET', sprintf('/formations/%d/nodes/%s', $formation->getId(), $temporal->nid));
        self::assertResponseIsSuccessful();

        $summary = $crawler->filter('.ss[data-controller="mccc-detail"]');
        self::assertCount(1, $summary->filter('dialog[data-mccc-detail-target="dialog"]'));
        $buttons = $summary->filter('button.ss-mccc[data-action="mccc-detail#open"]');
        self::assertGreaterThan(0, $buttons->count());
        // chaque badge est suivi du détail recopié dans la modale
        self::assertSame($buttons->count(), $summary->filter('button.ss-mccc + template')->count());

        $html = $summary->html();
        self::assertStringContainsString('Contrôle continu', $html);
        self::assertStringContainsString('40 %', $html);
        self::assertStringContainsString('90 min', $html);
        self::assertStringContainsString('Oral', $html);
        self::assertStringContainsString("Contrôle d'assiduité", html_entity_decode($html, \ENT_QUOTES));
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

    public function testTotalsBannersUnderEachSectionAndForTheWholeSummary(): void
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
        $leaf->setAttribute('hours', ['pres' => ['cm' => 12, 'td' => 7], 'te' => 5]);
        $this->maquette()->save($formation, $doc);

        // l'ELP temporel le plus haut au-dessus de la feuille : ses enfants temporels sont des sections
        $top = null;
        for ($p = $leaf->getParent(); null !== $p; $p = $p->getParent()) {
            if ($p->getType()->isTemporel()) {
                $top = $p;
            }
        }
        self::assertNotNull($top);

        $crawler = $this->client->request('GET', sprintf('/formations/%d/nodes/%s', $formation->getId(), $top->nid));
        self::assertResponseIsSuccessful();
        $summary = $crawler->filter('.ss');

        $bilan = $summary->filter('details.ss-tot--dark[data-totals]');
        self::assertCount(1, $bilan);
        self::assertStringContainsString('Bilan', $bilan->filter('summary')->text());
        self::assertStringContainsString('19 h', $bilan->filter('.ss-tot-big')->text());
        self::assertStringContainsString('+ 5 h autonomie', $bilan->text());
        self::assertStringContainsString('CM 12 h', $bilan->filter('.ss-tot-detail')->text());

        $sections = $summary->filter('.ss-section')->reduce(static fn ($s) => 0 === $s->children('.ss-section-body')->children('.ss-empty')->count());
        self::assertGreaterThan(0, $sections->count());
        self::assertSame($sections->count(), $summary->filter('details.ss-tot--light')->count());
        self::assertStringStartsWith('Total ', trim($summary->filter('details.ss-tot--light .ss-tot-chip')->first()->text()));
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
