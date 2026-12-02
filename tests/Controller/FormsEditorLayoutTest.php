<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\NodeType;
use App\Entity\TypeDiplome;
use App\Tests\Support\ResetsDatabase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Un seul éditeur de formulaires pour le modèle de base (administration) et pour un type de diplôme :
 * catégories et formulaires à gauche, onglets en haut, configuration du champ à droite.
 */
final class FormsEditorLayoutTest extends WebTestCase
{
    use ResetsDatabase;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->resetDatabase();
    }

    public function testBaseAndVersionEditorsShareLayout(): void
    {
        foreach (['/node-types', $this->versionPath('L')] as $page) {
            $crawler = $this->client->request('GET', $page);
            self::assertResponseIsSuccessful();
            $groups = $crawler->filter('[data-editor-nav] [data-nav-group]')->each(static fn (Crawler $n) => $n->attr('data-nav-group'));
            foreach (['formation', 'parcours', 'structure'] as $group) {
                self::assertContains($group, $groups, $page);
            }

            // le premier formulaire de la fiche formation s'ouvre dans l'éditeur, avec ses onglets et la configuration à droite
            $link = $crawler->filter('[data-nav-group="formation"] a[data-vue]')->first()->attr('href');
            $editor = $this->editorOf($this->client->request('GET', $link));
            self::assertCount(1, $editor->filter('[role="tablist"]'), $page);
            self::assertCount(1, $editor->filter('[data-editor-config]'), $page);
        }
    }

    public function testFieldConfigShowsSocleFrozenInCopy(): void
    {
        $copy = $this->form('param_presentation_formation__l_2026');
        $copy->setLockedCapabilities(['objectif']);
        $this->em->flush();

        $pane = $this->client->request('GET', sprintf('/node-types/%d/edit', $copy->getId()))->filter('[data-field-props-target="pane"][data-key="objectif"]');
        $socle = $pane->filter('input[type="checkbox"][data-socle-toggle]');
        self::assertCount(1, $socle);
        self::assertNotNull($socle->attr('disabled'));
        self::assertNotNull($socle->attr('checked'));

        $base = $this->form('param_presentation_formation');
        $pane = $this->client->request('GET', sprintf('/node-types/%d/edit', $base->getId()))->filter('[data-field-props-target="pane"][data-key="objectif"]');
        $socle = $pane->filter('input[type="checkbox"][data-socle-toggle]');
        self::assertCount(1, $socle);
        self::assertNull($socle->attr('disabled'));
        self::assertStringEndsWith('/verrou', (string) $socle->closest('form')?->attr('action'));
    }

    public function testStructureCategoryListsVersionLevelForms(): void
    {
        $version = $this->em->getRepository(TypeDiplome::class)->findOneBy(['key' => 'L'])->latestVersion();
        $crawler = $this->client->request('GET', $this->versionPath('L'));

        $links = $crawler->filter('[data-nav-group="structure"] a[data-vue]');
        self::assertCount(\count(array_unique(array_map(static fn ($l) => $l->typeKey, $version->config()->structure->levels))), $links);
        $editor = $this->editorOf($this->client->request('GET', $links->first()->attr('href')));
        $key = $editor->filter('[data-form-key]')->attr('data-form-key');
        self::assertContains($key, $version->config()->elementForms);
    }

    public function testAddFormInVersionCategoryCreatesOwnForm(): void
    {
        $version = $this->em->getRepository(TypeDiplome::class)->findOneBy(['key' => 'L'])->latestVersion();
        $crawler = $this->client->request('GET', $this->versionPath('L'));
        $this->client->submit($crawler->filter('[data-nav-group="formation"] form[data-add-form] button')->form());
        self::assertResponseRedirects();

        $this->em->clear();
        $version = $this->em->getRepository(TypeDiplome::class)->findOneBy(['key' => 'L'])->latestVersion();
        $added = array_filter($this->em->getRepository(NodeType::class)->findAll(), static fn (NodeType $t) => $t->getOwnerVersion()?->getId() === $version->getId() && null === $t->getOrigin());
        self::assertCount(1, $added);
        $form = array_values($added)[0];
        $keys = array_map(static fn ($e) => $e->form, $version->config()->canvas->entries('formation'));
        self::assertContains($form->getKey(), $keys);

        // formulaire propre à la version : tag « ajouté », et le canevas le garde choisi (pas « Aucun »)
        $crawler = $this->client->request('GET', $this->versionPath('L'));
        self::assertCount(1, $crawler->filter('[data-nav-group="formation"] .dnav-tag-added'));
        self::assertContains($form->getKey(), $this->pickedRoots($crawler, 'formation'));
    }

    public function testCopyWithDeletedOriginIsNotTaggedAdded(): void
    {
        $copy = $this->form('param_presentation_formation__l_2026');
        $copy->setOrigin(null);
        $this->em->flush();

        $crawler = $this->client->request('GET', $this->versionPath('L'));
        self::assertCount(1, $crawler->filter('[data-vue="formation:presentation"]'));
        self::assertCount(0, $crawler->filter('[data-vue="formation:presentation"] .dnav-tag-added'));
        self::assertContains($copy->getKey(), $this->pickedRoots($crawler, 'formation'));
    }

    public function testAddFormInBaseCategoryCreatesBaseForm(): void
    {
        $crawler = $this->client->request('GET', '/node-types');
        $this->client->submit($crawler->filter('[data-nav-group="parcours"] form[data-add-form] button')->form());
        self::assertResponseRedirects();

        $this->em->clear();
        $added = $this->em->getRepository(NodeType::class)->findOneBy(['label' => 'Nouveau formulaire']);
        self::assertNotNull($added);
        self::assertFalse($added->isCopy());
        self::assertSame('parcours', $added->getScope()?->value);
        self::assertNotNull($added->getDefaultEntryKey());
    }

    /** @return list<string> formulaire choisi dans la première liste de chaque ligne du canevas */
    private function pickedRoots(Crawler $page, string $fiche): array
    {
        return $page->filter(sprintf('[data-fiche="%s"] select[data-form-pick-target="root"] option[selected]', $fiche))->each(static fn (Crawler $o) => (string) $o->attr('value'));
    }

    private function editorOf(Crawler $page): Crawler
    {
        $src = $page->filter('turbo-frame#forms-editor')->attr('src');
        self::assertNotNull($src, $this->client->getRequest()->getUri());

        return $this->client->request('GET', $src);
    }

    private function versionPath(string $type): string
    {
        $t = $this->em->getRepository(TypeDiplome::class)->findOneBy(['key' => $type]);

        return sprintf('/diplomes/%d/versions/%d/formulaires', $t->getId(), $t->latestVersion()->getId());
    }

    private function form(string $key): NodeType
    {
        return $this->em->getRepository(NodeType::class)->findOneBy(['key' => $key]);
    }
}
