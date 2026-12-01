<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Diplome\Spec\CanvasSpec;
use App\Diplome\WizardDraft;
use App\Entity\NodeType;
use App\Entity\TypeDiplome;
use App\Tests\Support\ResetsDatabase;
use App\Tests\Support\SameOriginCsrf;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** « Adapter » depuis le canevas : une variante est créée et choisie pour l'entrée ; colonne des formulaires du diplôme dans l'éditeur. */
final class CanvasAdaptTest extends WebTestCase
{
    use ResetsDatabase;
    use SameOriginCsrf;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->sameOrigin($this->client);
        $this->resetDatabase();
    }

    public function testAdaptCreatesVariantAndSelectsItInVersion(): void
    {
        $but = $this->type('BUT');
        $canvasPath = sprintf('/diplomes/%d/versions/%d/formulaires', $but->getId(), $but->latestVersion()->getId());

        $this->client->request('POST', $canvasPath.'/adapter', ['fiche' => 'formation', 'entry' => 'presentation', '_csrf_token' => $this->csrfToken()]);

        $this->em->clear();
        $variant = $this->em->getRepository(NodeType::class)->findOneBy(['label' => 'Présentation · BUT']);
        self::assertNotNull($variant);
        self::assertSame('param_presentation_formation__but_2026', $variant->getParent()->getKey());
        self::assertSame($variant->getKey(), $this->type('BUT')->latestVersion()->config()->canvas->entry(CanvasSpec::FORMATION, 'presentation')->form);
        // retour à l'étape, la variante ouverte dans l'éditeur intégré
        self::assertResponseRedirects($canvasPath.'?vue=formation:presentation');
    }

    public function testAdaptWithoutTokenIsRefused(): void
    {
        $but = $this->type('BUT');

        $this->client->request('POST', sprintf('/diplomes/%d/versions/%d/formulaires/adapter', $but->getId(), $but->latestVersion()->getId()), ['fiche' => 'formation', 'entry' => 'presentation']);

        self::assertTrue($this->client->getResponse()->isClientError());
        self::assertNull($this->em->getRepository(NodeType::class)->findOneBy(['label' => 'Présentation · BUT']));
    }

    public function testAdaptInWizardSelectsVariantInDraft(): void
    {
        $licence = $this->type('L');
        $this->client->request('GET', '/diplomes/nouveau', ['depuis' => $licence->latestVersion()->getId()]);
        $crawler = $this->client->request('GET', '/diplomes/nouveau/informations');
        $this->client->submit($crawler->filter('form#wizard-form')->form(['informations[label]' => 'Deust', 'informations[sigle]' => 'DEUST']));

        $this->client->request('POST', '/diplomes/nouveau/formulaires/adapter', ['fiche' => 'parcours', 'entry' => 'organisation', '_csrf_token' => $this->csrfToken()]);

        $variant = $this->em->getRepository(NodeType::class)->findOneBy(['label' => 'Organisation et localisation · DEUST']);
        self::assertNotNull($variant);
        $draft = $this->client->getRequest()->getSession()->get(WizardDraft::SESSION_KEY);
        self::assertSame($variant->getKey(), $draft->config()->canvas->entry(CanvasSpec::PARCOURS, 'organisation')->form);
    }

    public function testCanvasRowsOfferAdaptOnly(): void
    {
        $but = $this->type('BUT');
        $path = sprintf('/diplomes/%d/versions/%d/formulaires', $but->getId(), $but->latestVersion()->getId());

        $crawler = $this->client->request('GET', $path);

        $presentation = $crawler->filter('[data-fiche="formation"] [data-entry="presentation"]');
        self::assertCount(1, $presentation->filter('button[form^="adapt-"]'));
        // pas de « Modifier » : modifier le formulaire partagé passe par « Adapter » (variante propre au diplôme)
        self::assertCount(0, $presentation->filter('a[href*="/node-types/"]'));
        self::assertCount(0, $crawler->filter('[data-fiche="formation"] [data-entry="structure"] button[form^="adapt-"]'));
        // « Adapter » quitte l'écran : une saisie non enregistrée du canevas est signalée avant
        self::assertSame('dirty-form', $crawler->filter('form#wizard-form')->attr('data-controller'));
    }

    public function testFormsStepListsDiplomeFormsByCategory(): void
    {
        $but = $this->type('BUT');
        $canvasPath = sprintf('/diplomes/%d/versions/%d/formulaires', $but->getId(), $but->latestVersion()->getId());

        $crawler = $this->client->request('GET', $canvasPath);

        $nav = $crawler->filter('[data-diplome-nav]');
        self::assertCount(1, $nav);
        self::assertSame(['formation', 'parcours', 'fiche_matiere', 'elp'], $nav->filter('[data-nav-group]')->each(static fn ($g) => $g->attr('data-nav-group')));
        // par défaut : l'organisation des fiches (le canevas)
        self::assertSame('canevas', $nav->filter('a.dnav-current')->attr('data-vue'));
        self::assertNull($crawler->filter('[data-view="canevas"]')->attr('hidden'));
        // écrans intégrés : pour information, sans lien
        self::assertGreaterThan(0, $nav->filter('[data-nav-group="formation"] div.dnav-muted')->count());
        self::assertCount(0, $nav->filter('[data-nav-group="formation"] a.dnav-muted'));
        // formulaire encore partagé : marqué « partagé »
        self::assertStringContainsString('partagé', $nav->filter('a[data-vue="formation:presentation"]')->text());
        // ELP de la structure
        self::assertContains('UE', $nav->filter('[data-nav-group="elp"] a')->each(static fn ($a) => trim($a->text())));
    }

    public function testSharedFormIsReadOnlyWithAdapt(): void
    {
        $but = $this->type('BUT');
        $canvasPath = sprintf('/diplomes/%d/versions/%d/formulaires', $but->getId(), $but->latestVersion()->getId());

        $crawler = $this->client->request('GET', $canvasPath.'?vue=formation:presentation');

        $view = $crawler->filter('[data-view="shared"]');
        self::assertCount(1, $view);
        self::assertSame('adapt-formation-presentation', $view->filter('button[type=submit]')->attr('form'));
        self::assertCount(1, $crawler->filter('form#adapt-formation-presentation[action="'.$canvasPath.'/adapter"]'));
        self::assertCount(0, $crawler->filter('turbo-frame#admin-content'));
        // le canevas reste dans la page (le bouton de l'étape l'enregistre), masqué
        self::assertNotNull($crawler->filter('[data-view="canevas"]')->attr('hidden'));
    }

    public function testAdaptedFormOpensInEmbeddedEditor(): void
    {
        $but = $this->type('BUT');
        $canvasPath = sprintf('/diplomes/%d/versions/%d/formulaires', $but->getId(), $but->latestVersion()->getId());
        $this->client->request('POST', $canvasPath.'/adapter', ['fiche' => 'formation', 'entry' => 'presentation', '_csrf_token' => $this->csrfToken()]);
        $crawler = $this->client->followRedirect();

        $variant = $this->em->getRepository(NodeType::class)->findOneBy(['label' => 'Présentation · BUT']);
        self::assertSame('formation:presentation', $crawler->filter('[data-diplome-nav] a.dnav-current')->attr('data-vue'));
        $frame = $crawler->filter('[data-view="editor"] turbo-frame#admin-content');
        self::assertSame(sprintf('/node-types/%d/edit?retour=%s', $variant->getId(), $canvasPath), urldecode((string) $frame->attr('src')));

        // l'éditeur chargé dans le cadre : sans le bandeau « retour au canevas », le retour reste celui du diplôme
        $crawler = $this->client->request('GET', sprintf('/node-types/%d/edit', $variant->getId()), server: ['HTTP_TURBO_FRAME' => 'admin-content', 'HTTP_REFERER' => 'http://localhost'.$canvasPath.'?vue=formation:presentation']);
        self::assertCount(0, $crawler->filter('[data-back-to-canvas]'));
        self::assertCount(1, $crawler->filter('turbo-frame#admin-content nav.ftabs'));
        self::assertGreaterThan(0, $crawler->filter('turbo-frame#admin-content a[href="'.$canvasPath.'"]')->count());
        // ses formulaires visent l'éditeur, pas la page hôte
        self::assertCount(1, $crawler->filter('form[action="'.sprintf('/node-types/%d/edit', $variant->getId()).'"]'));
    }

    public function testRowChoosesFormThenVariant(): void
    {
        $but = $this->type('BUT');
        $canvasPath = sprintf('/diplomes/%d/versions/%d/formulaires', $but->getId(), $but->latestVersion()->getId());
        $this->client->request('POST', $canvasPath.'/adapter', ['fiche' => 'formation', 'entry' => 'presentation', '_csrf_token' => $this->csrfToken()]);
        $variant = $this->em->getRepository(NodeType::class)->findOneBy(['label' => 'Présentation · BUT']);

        $crawler = $this->client->request('GET', $canvasPath);

        $pick = $crawler->filter('[data-fiche="formation"] [data-entry="presentation"] [data-controller="form-pick"]');
        // 1re liste : formulaire de départ ; 2e : variante, « Défaut » puis les variantes au libellé raccourci
        self::assertSame('param_presentation_formation__but_2026', $pick->filter('[data-form-pick-target=root] option[selected]')->attr('value'));
        $variants = $pick->filter('[data-form-pick-target=variant] option');
        self::assertSame('Défaut', $variants->first()->text());
        self::assertSame('BUT', trim($pick->filter('[data-form-pick-target=variant] option[selected]')->text()));
        // le vrai champ envoyé reste la liste `form`, masquée
        $field = $pick->filter('select[data-form-pick-target=field]');
        self::assertNotNull($field->attr('hidden'));
        self::assertSame($variant->getKey(), $field->filter('option[selected]')->attr('value'));
        // le libellé de l'entrée n'est plus saisi ici
        self::assertSame('hidden', $crawler->filter('[data-fiche="formation"] [data-entry="presentation"] input[name$="[label]"]')->attr('type'));
    }

    public function testEditorOpenedFromAdministrationHasHorizontalTabs(): void
    {
        $socle = $this->em->getRepository(NodeType::class)->findOneBy(['key' => 'param_presentation_formation']);
        $crawler = $this->client->request('GET', sprintf('/node-types/%d/edit', $socle->getId()));

        self::assertCount(0, $crawler->filter('[data-diplome-nav]'));
        self::assertCount(1, $crawler->filter('nav.ftabs [role=tablist][aria-orientation=horizontal]'));
    }

    private function type(string $key): TypeDiplome
    {
        return $this->em->getRepository(TypeDiplome::class)->findOneBy(['key' => $key]);
    }
}
