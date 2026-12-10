<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Diplome\VersionUsage;
use App\Entity\NodeType;
use App\Entity\TypeDiplome;
use App\Entity\TypeDiplomeVersion;
use App\Formulaire\FormResolver;
use App\Repository\NodeTypeRepository;
use App\Tests\Support\ResetsDatabase;
use App\Tests\Support\SameOriginCsrf;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Écran « Synchroniser avec le parent » d'une version de diplôme. */
final class FormSyncPageTest extends WebTestCase
{
    use ResetsDatabase;
    use SameOriginCsrf;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->resetDatabase();
        $this->sameOrigin($this->client);
    }

    public function testPageShowsParentAndUpstreamItems(): void
    {
        [$copy, $key] = $this->changeLabelInBase('Libellé venu du modèle');

        $crawler = $this->client->request('GET', $this->url());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-sync-parent]', 'Modèle de base');
        $box = $crawler->filter(sprintf('input[name="selected[]"][value="%s|field:%s:label"]', $copy->getKey(), $key));
        self::assertCount(1, $box);
        self::assertStringContainsString('Libellé venu du modèle', $crawler->filter('[data-sync-form="'.$copy->getKey().'"]')->text());
    }

    public function testPostingSelectionAppliesAndRedirects(): void
    {
        [$copy, $key] = $this->changeLabelInBase('Libellé venu du modèle');

        $this->client->request('POST', $this->url(), [
            '_csrf_token' => $this->csrfToken(),
            'confirmImpact' => '1',
            'selected' => [$copy->getKey().'|field:'.$key.':label'],
        ]);

        self::assertResponseRedirects($this->url());
        $crawler = $this->client->followRedirect();
        self::assertSame('Libellé venu du modèle', $this->label($copy->getKey(), $key));
        self::assertCount(0, $crawler->filter('input[name="selected[]"]'));
    }

    public function testApplyIsRefusedWithoutImpactConfirmation(): void
    {
        self::assertNotEmpty(static::getContainer()->get(VersionUsage::class)->formationsUsing($this->version()));
        [$copy, $key] = $this->changeLabelInBase('Libellé venu du modèle');

        $crawler = $this->client->request('GET', $this->url());
        self::assertCount(1, $crawler->filter('form[data-sync-apply-form] [data-impact-confirm]'));

        $this->client->request('POST', $this->url(), ['_csrf_token' => $this->csrfToken(), 'selected' => [$copy->getKey().'|field:'.$key.':label']]);
        self::assertResponseRedirects($this->url());
        self::assertNotSame('Libellé venu du modèle', $this->label($copy->getKey(), $key));

        $this->client->request('POST', $this->url(), ['_csrf_token' => $this->csrfToken(), 'confirmImpact' => '1', 'selected' => [$copy->getKey().'|field:'.$key.':label']]);
        self::assertSame('Libellé venu du modèle', $this->label($copy->getKey(), $key));
    }

    public function testCopyEditorLinksToSyncScreen(): void
    {
        [$copy] = $this->changeLabelInBase('Libellé venu du modèle');

        $crawler = $this->client->request('GET', sprintf('/node-types/%d/edit', $copy->getId()));

        self::assertResponseIsSuccessful();
        $link = $crawler->filter('a[data-sync-form-link]');
        self::assertCount(1, $link);
        self::assertSame($this->url().'#sync-'.$copy->getKey(), $link->attr('href'));
        self::assertSame('1', $link->attr('data-sync-form-link'));
    }

    public function testFieldRemovedOnlyInCopyIsShownAsOwnDifference(): void
    {
        $copy = $this->copyOf('L');
        $key = static::getContainer()->get(FormResolver::class)->fields($copy)[0]->getKey();
        $copy->setCapabilities(array_diff_key($copy->getCapabilities(), [$key => true]));
        $this->em->flush();

        $crawler = $this->client->request('GET', $this->url());
        self::assertStringContainsString('1 différence propre au diplôme', $crawler->filter('[data-sync-form="'.$copy->getKey().'"] h2')->text());

        $crawler = $this->client->request('GET', sprintf('/node-types/%d/edit', $copy->getId()));
        $link = $crawler->filter('a[data-sync-form-link]');
        self::assertSame('0', $link->attr('data-sync-form-link'));
        self::assertStringContainsString('1 différence propre au diplôme', $link->text());
    }

    public function testConflictWithoutChoiceIsNotApplied(): void
    {
        [$copy, $key] = $this->changeLabelInBase('Libellé venu du modèle');
        $this->copyOf('L')->setFieldSetting($key, ['label' => 'Libellé du diplôme']);
        $this->em->flush();

        $crawler = $this->client->request('GET', $this->url());
        self::assertCount(2, $crawler->filter(sprintf('input[name="resolutions[%s|field:%s:label]"]', $copy->getKey(), $key)));

        $this->client->request('POST', $this->url(), ['_csrf_token' => $this->csrfToken(), 'confirmImpact' => '1', 'selected' => [$copy->getKey().'|field:'.$key.':label']]);

        self::assertSame('Libellé du diplôme', $this->label($copy->getKey(), $key));
    }

    public function testBadgeOnFormsStepShowsPendingCount(): void
    {
        $this->changeLabelInBase('Libellé venu du modèle');

        $crawler = $this->client->request('GET', sprintf('/diplomes/%d/versions/%d/formulaires', $this->version()->getTypeDiplome()->getId(), $this->version()->getId()));

        self::assertResponseIsSuccessful();
        $link = $crawler->filter('a[data-sync-pending]');
        self::assertCount(1, $link);
        self::assertSame('1', $link->attr('data-sync-pending'));
        self::assertSame($this->url(), $link->attr('href'));
    }

    /** @return array{NodeType, string} copie de la Licence et champ dont le modèle de base a changé le libellé */
    private function changeLabelInBase(string $label): array
    {
        $copy = $this->copyOf('L');
        $base = $copy->getOrigin();
        $key = static::getContainer()->get(FormResolver::class)->fields($base)[0]->getKey();
        $base->setFieldSetting($key, ['label' => $label]);
        $this->em->flush();

        return [$copy, $key];
    }

    private function copyOf(string $type): NodeType
    {
        foreach (static::getContainer()->get(NodeTypeRepository::class)->findCopiesOf($this->version($type)) as $copy) {
            if (null !== $copy->getOrigin() && 'param_organisation_formation' === $copy->getOrigin()->getKey()) {
                return $copy;
            }
        }
        self::fail('copie introuvable');
    }

    private function label(string $formKey, string $field): ?string
    {
        $this->em->clear();
        static::getContainer()->get(NodeTypeRepository::class)->reset();
        $form = static::getContainer()->get(NodeTypeRepository::class)->findOneByKey($formKey);
        foreach (static::getContainer()->get(FormResolver::class)->fields($form) as $f) {
            if ($f->getKey() === $field) {
                return $f->label;
            }
        }

        return null;
    }

    private function version(string $type = 'L'): TypeDiplomeVersion
    {
        return $this->em->getRepository(TypeDiplome::class)->findOneBy(['key' => $type])->latestVersion();
    }

    private function url(): string
    {
        return sprintf('/diplomes/%d/versions/%d/formulaires/synchro', $this->version()->getTypeDiplome()->getId(), $this->version()->getId());
    }
}
