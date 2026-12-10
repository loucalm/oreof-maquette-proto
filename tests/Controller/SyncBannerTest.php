<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Diplome\NextVersionCreator;
use App\Entity\NodeType;
use App\Entity\TypeDiplome;
use App\Entity\TypeDiplomeVersion;
use App\Formulaire\FormResolver;
use App\Repository\NodeTypeRepository;
use App\Tests\Support\ResetsDatabase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Côté parent (modèle de base ou version), on voit quels diplômes ont des changements à recevoir. */
final class SyncBannerTest extends WebTestCase
{
    use ResetsDatabase;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->resetDatabase();
    }

    public function testBaseIndexShowsVersionsWithPendingChanges(): void
    {
        $base = static::getContainer()->get(NodeTypeRepository::class)->findOneByKey('param_organisation_formation');
        $this->changeLabel($base);

        $crawler = $this->client->request('GET', '/node-types');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter(sprintf('[data-sync-children] a[href="%s"]', $this->syncUrl($this->version('L')))));
    }

    public function testParentVersionShowsPendingChildren(): void
    {
        $licence = $this->version('L');
        $next = static::getContainer()->get(NextVersionCreator::class)->create($licence->getTypeDiplome());
        foreach (static::getContainer()->get(NodeTypeRepository::class)->findCopiesOf($licence) as $copy) {
            if ('param_organisation_formation' === $copy->getOrigin()?->getKey()) {
                $this->changeLabel($copy);
            }
        }

        $crawler = $this->client->request('GET', sprintf('/diplomes/%d/versions/%d/formulaires', $licence->getTypeDiplome()->getId(), $licence->getId()));

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter(sprintf('[data-sync-children] a[href="%s"]', $this->syncUrl($next))));
    }

    public function testBaseFormListsDescendantDiplomasWithTheirSyncState(): void
    {
        $base = static::getContainer()->get(NodeTypeRepository::class)->findOneByKey('param_organisation_formation');
        $this->changeLabel($base);

        $crawler = $this->client->request('GET', sprintf('/node-types/%d/edit', $base->getId()));

        self::assertResponseIsSuccessful();
        $list = $crawler->filter('[data-form-descendants]');
        self::assertCount(1, $list);
        $link = $list->filter(sprintf('a[href^="%s"]', $this->syncUrl($this->version('L'))));
        self::assertCount(1, $link);
        self::assertSame('1', $link->attr('data-pending'));
        self::assertStringNotContainsString("Aucun diplôme n'utilise ce formulaire", $crawler->filter('[data-form-usage]')->text());
    }

    public function testCopyScopeSaysNoDiplomaInheritsIt(): void
    {
        $copy = static::getContainer()->get(NodeTypeRepository::class)->findOneByKey('param_organisation_formation__l_2026');

        $crawler = $this->client->request('GET', sprintf('/node-types/%d/edit', $copy->getId()));

        self::assertStringContainsString("Aucun diplôme n'hérite de ce formulaire.", $crawler->filter('[data-form-heirs]')->text());
    }

    public function testAddingFieldToBaseNoLongerRedirectsToProposal(): void
    {
        $base = static::getContainer()->get(NodeTypeRepository::class)->findOneByKey('param_presentation_formation');
        $this->client->request('POST', sprintf('/administration/node-types/%d/champs', $base->getId()), ['label' => 'Code RNCP', 'key' => 'rncp_test', 'type' => 'text', 'tab' => 'presentation']);

        self::assertResponseRedirects();
        self::assertStringNotContainsString('propose=', (string) $this->client->getResponse()->headers->get('Location'));
    }

    private function changeLabel(NodeType $form): void
    {
        $key = static::getContainer()->get(FormResolver::class)->fields($form)[0]->getKey();
        $form->setFieldSetting($key, ['label' => 'Libellé changé']);
        $this->em->flush();
    }

    private function version(string $type): TypeDiplomeVersion
    {
        return $this->em->getRepository(TypeDiplome::class)->findOneBy(['key' => $type])->latestVersion();
    }

    private function syncUrl(TypeDiplomeVersion $version): string
    {
        return sprintf('/diplomes/%d/versions/%d/formulaires/synchro', $version->getTypeDiplome()->getId(), $version->getId());
    }
}
