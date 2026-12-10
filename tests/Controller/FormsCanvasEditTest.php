<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Diplome\Spec\CanvasEntry;
use App\Entity\NodeType;
use App\Entity\TypeDiplome;
use App\Entity\TypeDiplomeVersion;
use App\Formulaire\CanvasDefaults;
use App\Formulaire\CanvasResolver;
use App\Tests\Support\FormationFactory;
use App\Tests\Support\ResetsDatabase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * L'organisation d'une fiche se fait dans la colonne de l'éditeur : ordre, masquage, retrait des
 * entrées, et « + Nouveau » (formulaire vide, copie d'un formulaire, écran intégré masqué).
 */
final class FormsCanvasEditTest extends WebTestCase
{
    use ResetsDatabase;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->resetDatabase();
    }

    public function testNavListsWholeFicheInOrderWithoutOrganisationView(): void
    {
        $crawler = $this->client->request('GET', $this->versionPath());
        self::assertCount(0, $crawler->filter('[data-editor-nav] a[data-vue="canevas"]'));
        self::assertSame($this->entryKeys('formation'), $this->navEntries($crawler));

        // un écran intégré s'ouvre sur sa description, sans éditeur
        $builtin = $crawler->filter('[data-nav-group="forms"] [data-entry][data-builtin] a[data-vue]')->first();
        self::assertCount(1, $builtin);
        $page = $this->client->request('GET', (string) $builtin->attr('href'));
        self::assertCount(1, $page->filter('[data-view="builtin"]'));
        self::assertCount(0, $page->filter('turbo-frame#forms-editor'));
    }

    public function testMoveEntryUp(): void
    {
        $before = $this->entryKeys('formation');
        $i = array_search('presentation', $before, true);
        self::assertGreaterThan(0, $i);

        $this->submitEntry('presentation', 'up');

        $after = $this->entryKeys('formation');
        self::assertSame($i - 1, array_search('presentation', $after, true));
        self::assertSame($before[$i - 1], $after[$i]);
    }

    public function testHideThenBringBackBuiltinFromNewDialog(): void
    {
        $crawler = $this->client->request('GET', $this->versionPath());
        $hideable = $crawler->filter('[data-nav-group="forms"] [data-entry][data-builtin]')->reduce(static fn (Crawler $n) => $n->filter('form[data-entry-action="hide"]')->count() > 0)->first();
        $key = (string) $hideable->attr('data-entry');
        self::assertNotSame('', $key);

        $this->submitEntry($key, 'hide');
        self::assertTrue($this->entry('formation', $key)->hidden);

        $crawler = $this->client->request('GET', $this->versionPath());
        $form = $crawler->filter('dialog[data-new-entry] form[data-new="ecran"]')->form();
        $form['builtin']->select($key);
        $this->submitConfirmed($form);
        self::assertResponseRedirects();
        self::assertFalse($this->entry('formation', $key)->hidden);
    }

    public function testRemoveFormEntryButNeverBuiltin(): void
    {
        $crawler = $this->client->request('GET', $this->versionPath());
        self::assertCount(0, $crawler->filter('[data-entry][data-builtin] form[data-entry-action="remove"]'));

        $this->submitEntry('presentation', 'remove');
        self::assertNull($this->entry('formation', 'presentation'));
    }

    public function testNewCopiesChosenForm(): void
    {
        $crawler = $this->client->request('GET', $this->versionPath());
        $form = $crawler->filter('dialog[data-new-entry] form[data-new="copie"]')->form();
        $options = $crawler->filter('dialog[data-new-entry] form[data-new="copie"] select[name="source"] option')->each(static fn (Crawler $o) => (string) $o->attr('value'));
        self::assertContains('param_presentation_formation', $options);
        self::assertContains('param_presentation_formation__m_2026', $options);
        self::assertNotContains('param_presentation_parcours', $options);

        $form['source']->select('param_presentation_formation__m_2026');
        $this->submitConfirmed($form);
        self::assertResponseRedirects();

        $this->em->clear();
        $version = $this->version();
        $source = $this->form('param_presentation_formation__m_2026');
        $copies = array_values(array_filter($this->em->getRepository(NodeType::class)->findAll(), static fn (NodeType $t) => $t->getOrigin()?->getId() === $source->getId() && $t->getOwnerVersion()?->getId() === $version->getId()));
        self::assertCount(1, $copies);
        self::assertContains($copies[0]->getKey(), array_map(static fn (CanvasEntry $e) => $e->form, $this->entries('formation')));
        self::assertFalse($copies[0]->isAddedInVersion());
    }

    public function testBaseOrderIsWhatNewTypesCopy(): void
    {
        $defaults = static fn () => array_map(static fn (CanvasEntry $e) => $e->key, static::getContainer()->get(CanvasDefaults::class)->canvas()->entries('formation'));
        $before = $defaults();
        $i = array_search('presentation', $before, true);

        $crawler = $this->client->request('GET', '/node-types');
        $this->client->submit($crawler->filter('[data-nav-group="forms"] [data-entry="presentation"] form[data-entry-action="up"]')->form());
        self::assertResponseRedirects();

        self::assertSame($i - 1, array_search('presentation', $defaults(), true));
        self::assertSame($defaults(), $this->navEntries($this->client->request('GET', '/node-types')));
    }

    public function testCopyBecomesVariantOnFirstChange(): void
    {
        $copy = $this->form('param_presentation_formation__l_2026');
        self::assertCount(0, $this->client->request('GET', $this->versionPath())->filter('[data-entry="presentation"] .dnav-tag-variant'));

        $this->client->request('POST', sprintf('/administration/node-types/%d/champs', $copy->getId()), ['label' => 'Local', 'key' => 'local_test', 'type' => 'text', 'confirmImpact' => '1']);
        self::assertResponseRedirects();

        $this->em->clear();
        self::assertTrue($this->form('param_presentation_formation__l_2026')->isVariant());
        self::assertCount(1, $this->client->request('GET', $this->versionPath())->filter('[data-entry="presentation"] .dnav-tag-variant'));
    }

    public function testCopyUsageBoxSaysChangesStayInThisDiplome(): void
    {
        FormationFactory::create(static::getContainer())->fromType('L', 3, 'Licence de test');
        $zone = $this->client->request('GET', sprintf('/node-types/%d/edit', $this->form('param_presentation_formation__l_2026')->getId()))->filter('[data-danger-zone]');
        self::assertStringContainsString('s’appliquent aussitôt à Licence', $zone->text());
        self::assertCount(1, $zone->filter('input[data-impact-confirm]'));
    }

    public function testDragAndDropSavesWholeOrderAndKeepsArrows(): void
    {
        $crawler = $this->client->request('GET', $this->versionPath());
        $list = $crawler->filter('[data-nav-group="forms"] [data-controller~="chain"]');
        self::assertCount(1, $list);
        self::assertSame($this->entryKeys('formation'), $list->filter('[data-chain-key]')->each(static fn (Crawler $n) => (string) $n->attr('data-chain-key')));
        self::assertCount(\count($this->entryKeys('formation')), $list->filter('[data-chain-key] .drag-handle'));
        self::assertGreaterThan(0, $list->filter('form[data-entry-action="up"]')->count(), 'les flèches restent pour le clavier');

        $reversed = array_reverse($this->entryKeys('formation'));
        $this->client->request('POST', (string) $list->attr('data-chain-save-url-value'), [
            'chain' => $reversed,
            '_csrf_token' => (string) $list->attr('data-chain-csrf-value'),
            'confirmImpact' => '1',
        ]);

        self::assertResponseRedirects();
        self::assertSame($reversed, $this->entryKeys('formation'));
    }

    public function testDragAndDropOfUsedVersionNeedsImpactConfirmation(): void
    {
        $before = $this->entryKeys('formation');
        $list = $this->client->request('GET', $this->versionPath())->filter('[data-nav-group="forms"] [data-controller~="chain"]');

        $this->client->request('POST', (string) $list->attr('data-chain-save-url-value'), [
            'chain' => array_reverse($before),
            '_csrf_token' => (string) $list->attr('data-chain-csrf-value'),
        ]);

        self::assertSame($before, $this->entryKeys('formation'));
    }

    private function submitEntry(string $key, string $action): void
    {
        $crawler = $this->client->request('GET', $this->versionPath());
        $this->submitConfirmed($crawler->filter(sprintf('[data-nav-group="forms"] [data-entry="%s"] form[data-entry-action="%s"]', $key, $action))->form());
        self::assertResponseRedirects();
    }

    public function testEntryActionOfUsedVersionNeedsImpactConfirmation(): void
    {
        $before = $this->entryKeys('formation');
        $crawler = $this->client->request('GET', $this->versionPath());
        $this->client->submit($crawler->filter('[data-nav-group="forms"] [data-entry="presentation"] form[data-entry-action="up"]')->form());

        self::assertResponseRedirects();
        self::assertSame($before, $this->entryKeys('formation'), 'sans confirmation, rien ne change');
    }

    /** Envoi d'un formulaire de la page avec la confirmation d'impact cochée en haut de page (ajoutée par le navigateur). */
    private function submitConfirmed(\Symfony\Component\DomCrawler\Form $form): void
    {
        $this->client->request($form->getMethod(), $form->getUri(), $form->getPhpValues() + ['confirmImpact' => '1']);
    }


    /** @return list<string> */
    private function navEntries(Crawler $page): array
    {
        return $page->filter('[data-nav-group="forms"] [data-entry]')->each(static fn (Crawler $n) => (string) $n->attr('data-entry'));
    }

    /** @return list<CanvasEntry> */
    private function entries(string $fiche): array
    {
        $this->em->clear();

        return static::getContainer()->get(CanvasResolver::class)->forConfig($this->version()->config())->entries($fiche);
    }

    /** @return list<string> */
    private function entryKeys(string $fiche): array
    {
        return array_map(static fn (CanvasEntry $e) => $e->key, $this->entries($fiche));
    }

    private function entry(string $fiche, string $key): ?CanvasEntry
    {
        foreach ($this->entries($fiche) as $e) {
            if ($e->key === $key) {
                return $e;
            }
        }

        return null;
    }

    private function version(): TypeDiplomeVersion
    {
        return $this->em->getRepository(TypeDiplome::class)->findOneBy(['key' => 'L'])->latestVersion();
    }

    private function versionPath(): string
    {
        $version = $this->version();

        return sprintf('/diplomes/%d/versions/%d/formulaires', $version->getTypeDiplome()->getId(), $version->getId());
    }

    private function form(string $key): NodeType
    {
        return $this->em->getRepository(NodeType::class)->findOneBy(['key' => $key]);
    }
}
