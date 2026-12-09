<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\NodeType;
use App\Entity\TypeDiplome;
use App\Tests\Support\FormationFactory;
use App\Tests\Support\ResetsDatabase;
use App\Validation\ValidationRule;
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
            self::assertSame(['formation', 'parcours', 'fiche_matiere'], $crawler->filter('[data-niveau-bar] a[data-niveau]')->each(static fn (Crawler $n) => $n->attr('data-niveau')), $page);
            // un seul niveau à la fois : organisation, formulaires, complétude, configuration des exports ; jamais d'écran intégré grisé
            self::assertSame(['forms'], $this->navGroups($crawler), $page);
            self::assertCount(0, $crawler->filter('[data-editor-nav] a[data-vue="canevas"]'), $page);
            foreach (['completude', 'exports'] as $vue) {
                self::assertCount(1, $crawler->filter(sprintf('[data-editor-nav] a[data-vue="%s"]', $vue)), $page.' '.$vue);
            }
            self::assertCount(0, $crawler->filter('[data-editor-nav] .dnav-muted'), $page);

            // le premier formulaire de la fiche formation s'ouvre dans l'éditeur, avec ses onglets et la configuration à droite
            $link = $crawler->filter('[data-nav-group="forms"] a[data-vue^="formation:"]')->first()->attr('href');
            $editor = $this->editorOf($this->client->request('GET', $link));
            self::assertCount(1, $editor->filter('[role="tablist"]'), $page);
            self::assertCount(1, $editor->filter('[data-editor-config]'), $page);
        }
    }

    public function testLeftColumnIsResizable(): void
    {
        foreach (['/node-types', $this->versionPath('L')] as $page) {
            $shell = $this->client->request('GET', $page)->filter('[data-controller~="resizable"]');
            self::assertCount(1, $shell, $page);
            self::assertSame('oreof-proto:forms-editor-nav-width', $shell->attr('data-resizable-storage-key-value'), $page);
            self::assertCount(1, $shell->filter('[data-resizable-target="handle"][role="separator"]'), $page);
            self::assertCount(1, $shell->filter('nav[data-editor-nav][data-resizable-target="aside"]'), $page);
        }
    }

    public function testNoUntranslatedKeyInEditor(): void
    {
        foreach (['/node-types', $this->versionPath('L')] as $page) {
            foreach (['', '?niveau=parcours&vue=completude', '?vue=exports', '?niveau=formation&vue=formation:bcc'] as $query) {
                $html = (string) $this->client->request('GET', $page.$query)->html();
                self::assertDoesNotMatchRegularExpression('/(diplome|node_type)\.[a-z_]+\.[a-z_.]+/', strip_tags($html, '<a><button><span><p><h3><option><label>'), $page.$query);
            }
        }
    }

    public function testStructureOnlyUnderParcours(): void
    {
        foreach (['/node-types', $this->versionPath('L')] as $page) {
            self::assertSame(['forms', 'structure'], $this->navGroups($this->client->request('GET', $page.'?niveau=parcours')), $page);
            self::assertSame(['forms'], $this->navGroups($this->client->request('GET', $page.'?niveau=fiche_matiere')), $page);
            $links = $this->client->request('GET', $page.'?niveau=parcours')->filter('[data-nav-group="forms"] a[data-vue]');
            self::assertGreaterThan(0, $links->count());
            foreach ($links as $l) {
                self::assertStringStartsWith('parcours:', $l->getAttribute('data-vue'), $page);
            }
        }
    }

    public function testFormTabsAreNavSubItemsOpeningTheTab(): void
    {
        $crawler = $this->client->request('GET', $this->versionPath('L'));
        $tab = $crawler->filter('[data-entry="presentation"] [data-nav-tabs] a[data-nav-tab]')->first();
        self::assertCount(1, $tab);
        $name = (string) $tab->attr('data-nav-tab');

        $page = $this->client->request('GET', (string) $tab->attr('href'));
        self::assertStringContainsString('onglet='.rawurlencode($name), (string) $page->filter('turbo-frame#forms-editor')->attr('src'));
        $editor = $this->editorOf($page);
        self::assertSame($name, $editor->filter('[data-form-tabs-initial-value]')->attr('data-form-tabs-initial-value'));
    }

    public function testCompletudeViewListsChecksOfLevelForms(): void
    {
        $copy = $this->form('param_presentation_formation__l_2026');
        $copy->addValidationRule(new ValidationRule('t-l', ValidationRule::ONE_OF, 'presentation', ['objectif', 'contenu']));
        $this->em->flush();

        $view = $this->client->request('GET', $this->versionPath('L').'?niveau=formation&vue=completude')->filter('[data-view="completude"]');
        self::assertCount(1, $view);
        $card = $view->filter('[data-checks-form="param_presentation_formation__l_2026"]');
        self::assertCount(1, $card);
        self::assertStringContainsString('Renseigner au moins un champ parmi', $card->text());
        self::assertCount(0, $view->filter('[data-checks-form^="param_presentation_parcours"]'));
    }

    public function testExportsConfigurationReplacesPdfView(): void
    {
        foreach (['/node-types', $this->versionPath('L')] as $page) {
            $crawler = $this->client->request('GET', $page.'?vue=exports');
            self::assertCount(0, $crawler->filter('[data-editor-nav] a[data-vue="affichage"]'), $page);
            self::assertSame('Configuration des exports', trim($crawler->filter('[data-editor-nav] a[data-vue="exports"] .dnav-item-label')->text()), $page);
            self::assertCount(1, $crawler->filter('[data-view="exports"] [data-controller="excel-layout"]'), $page);
        }
    }

    public function testUsageBoxComesAfterBuilderInDangerZone(): void
    {
        FormationFactory::create(static::getContainer())->fromType('L', 3, 'Licence de test');
        $crawler = $this->client->request('GET', sprintf('/node-types/%d/edit', $this->form('param_presentation_formation__l_2026')->getId()));
        $html = (string) $crawler->html();

        // « Utilisé par » et la confirmation d'impact : en bas, dans l'encadré rouge
        $zone = $crawler->filter('[data-danger-zone]');
        self::assertCount(1, $zone);
        self::assertCount(1, $zone->filter('[data-form-usage]'));
        self::assertCount(1, $zone->filter('input[data-impact-confirm]'));
        self::assertCount(1, $crawler->filter('input[data-impact-confirm]'));
        self::assertGreaterThan(strpos($html, 'role="tablist"'), strpos($html, 'data-danger-zone'));
        // les propriétés restent au-dessus du formulaire
        self::assertLessThan(strpos($html, 'role="tablist"'), strpos($html, 'data-properties'));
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
        $crawler = $this->client->request('GET', $this->versionPath('L').'?niveau=parcours');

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
        $f = $crawler->filter('[data-nav-group="forms"] form[data-new="vide"]')->form();
        $this->client->request('POST', $f->getUri(), $f->getPhpValues() + ['confirmImpact' => '1']);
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
        self::assertCount(1, $crawler->filter('[data-nav-group="forms"] .dnav-tag-added'));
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
        $crawler = $this->client->request('GET', '/node-types?niveau=parcours');
        $this->client->submit($crawler->filter('[data-nav-group="forms"] form[data-new="vide"]')->form());
        self::assertResponseRedirects();

        $this->em->clear();
        $added = $this->em->getRepository(NodeType::class)->findOneBy(['label' => 'Nouveau formulaire']);
        self::assertNotNull($added);
        self::assertFalse($added->isCopy());
        self::assertSame('parcours', $added->getScope()?->value);
        self::assertNotNull($added->getDefaultEntryKey());
    }

    /** @return list<string> groupes de la colonne de gauche */
    private function navGroups(Crawler $page): array
    {
        return $page->filter('[data-editor-nav] [data-nav-group]')->each(static fn (Crawler $n) => (string) $n->attr('data-nav-group'));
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
