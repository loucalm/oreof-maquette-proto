<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Diplome\NextVersionCreator;
use App\Entity\NodeType;
use App\Entity\TypeDiplome;
use App\Entity\TypeDiplomeVersion;
use App\Formulaire\Sync\VersionSync;
use App\Repository\NodeTypeRepository;
use App\Tests\Support\ResetsDatabase;
use App\Tests\Support\SameOriginCsrf;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Changer le parent d'une version : ses formulaires se rattachent à ceux du nouveau parent, sans changer de contenu. */
final class VersionParentChangeTest extends WebTestCase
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

    public function testChangingParentRebasesFormsOnNewParentWithoutChangingThem(): void
    {
        $m2e = $this->version('M2E');
        $master = $this->version('M');
        $before = $this->capabilities($m2e);

        $crawler = $this->client->request('GET', $this->syncUrl($m2e));
        self::assertCount(1, $crawler->filter(sprintf('form[data-parent-change] select[name="parent"] option[value="%d"]', $master->getId())));

        $this->change($m2e, (string) $master->getId());

        self::assertResponseRedirects($this->syncUrl($m2e));
        $this->em->clear();
        static::getContainer()->get(NodeTypeRepository::class)->reset();
        $m2e = $this->version('M2E');
        self::assertSame($this->version('M')->getId(), $m2e->getParentVersion()?->getId());
        // rattachée au formulaire du Master issu du même formulaire type ; à défaut (le Master n'en a pas), au formulaire type
        $masterRoots = array_map(static fn (NodeType $f) => $f->getOrigin()?->getKey(), $this->copies($m2e->getParentVersion()));
        foreach ($this->copies($m2e) as $copy) {
            $origin = $copy->getOrigin();
            self::assertNotNull($origin, $copy->getKey());
            if (null === $origin->getOwnerVersion()) {
                self::assertNotContains($origin->getKey(), $masterRoots, $copy->getKey());
            } else {
                self::assertSame($m2e->getParentVersion()->getId(), $origin->getOwnerVersion()->getId(), $copy->getKey());
            }
        }
        self::assertSame($m2e->getParentVersion()->getId(), $this->em->getRepository(NodeType::class)->findOneBy(['key' => 'param_organisation_formation__m2e_2026'])->getOrigin()->getOwnerVersion()->getId());
        self::assertSame($before, $this->capabilities($m2e), 'le contenu des formulaires ne change pas');
        $em = static::getContainer()->get('doctrine')->getManager();
        self::assertSame(0, static::getContainer()->get(VersionSync::class)->pendingCount($em->find(TypeDiplomeVersion::class, $m2e->getId())), 'rien « à examiner » : les différences sont des écarts ou des adaptations');
    }

    public function testBackToBaseModel(): void
    {
        $m2e = $this->version('M2E');
        $this->change($m2e, (string) $this->version('M')->getId());
        $this->change($this->version('M2E'), '');

        $this->em->clear();
        static::getContainer()->get(NodeTypeRepository::class)->reset();
        $m2e = $this->version('M2E');
        self::assertNull($m2e->getParentVersion());
        foreach ($this->copies($m2e) as $copy) {
            self::assertNotNull($copy->getOrigin(), $copy->getKey());
            self::assertNull($copy->getOrigin()->getOwnerVersion(), $copy->getKey());
        }
    }

    public function testSelfOrDescendantCannotBecomeParent(): void
    {
        $licence = $this->version('L');
        $child = static::getContainer()->get(NextVersionCreator::class)->create($licence->getTypeDiplome());

        $crawler = $this->client->request('GET', $this->syncUrl($licence));
        $select = $crawler->filter('form[data-parent-change] select[name="parent"]');
        self::assertCount(0, $select->filter(sprintf('option[value="%d"]', $licence->getId())));
        self::assertCount(0, $select->filter(sprintf('option[value="%d"]', $child->getId())));

        $this->change($licence, (string) $child->getId());

        $this->em->clear();
        self::assertNull($this->em->find(TypeDiplomeVersion::class, $licence->getId())->getParentVersion());
    }

    private function change(TypeDiplomeVersion $version, string $parent): void
    {
        $this->client->request('POST', str_replace('/synchro', '/parent', $this->syncUrl($version)), ['_csrf_token' => $this->csrfToken(), 'parent' => $parent]);
    }

    /** @return array<string, array<string, bool>> champs actifs de chaque formulaire de la version */
    private function capabilities(TypeDiplomeVersion $version): array
    {
        $out = [];
        foreach ($this->copies($version) as $copy) {
            /** @var NodeType $copy */
            $out[$copy->getKey()] = $copy->getCapabilities();
        }
        ksort($out);

        return $out;
    }

    /** @return list<NodeType> */
    private function copies(TypeDiplomeVersion $version): array
    {
        return $this->em->getRepository(NodeType::class)->findBy(['ownerVersion' => $version]);
    }

    private function version(string $key): TypeDiplomeVersion
    {
        return $this->em->getRepository(TypeDiplome::class)->findOneBy(['key' => $key])->getVersions()[0];
    }

    private function syncUrl(TypeDiplomeVersion $version): string
    {
        return sprintf('/diplomes/%d/versions/%d/formulaires/synchro', $version->getTypeDiplome()->getId(), $version->getId());
    }
}
