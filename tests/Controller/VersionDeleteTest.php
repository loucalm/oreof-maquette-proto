<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Diplome\NextVersionCreator;
use App\Entity\NodeType;
use App\Entity\TypeDiplome;
use App\Entity\TypeDiplomeVersion;
use App\Repository\NodeTypeRepository;
use App\Tests\Support\ResetsDatabase;
use App\Tests\Support\SameOriginCsrf;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Suppression d'une version de diplôme créée par erreur : jamais la seule, ni une version utilisée ou parente. */
final class VersionDeleteTest extends WebTestCase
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

    public function testUnusedLastVersionIsDeletedWithItsCopies(): void
    {
        $first = $this->type('L')->latestVersion();
        $extra = static::getContainer()->get(NextVersionCreator::class)->create($this->type('L'));
        $extraId = $extra->getId();
        self::assertNotEmpty(static::getContainer()->get(NodeTypeRepository::class)->findCopiesOf($extra));

        $crawler = $this->client->request('GET', $this->editUrl($extra));
        self::assertCount(1, $crawler->filter('form[data-version-delete]'));

        $this->delete($extra);

        self::assertResponseRedirects($this->editUrl($first));
        $this->em->clear();
        self::assertNull($this->em->find(TypeDiplomeVersion::class, $extraId));
        self::assertSame([], array_filter(
            $this->em->getRepository(NodeType::class)->findAll(),
            static fn (NodeType $t) => $t->getOwnerVersion()?->getId() === $extraId,
        ));
    }

    public function testOnlyVersionCannotBeDeleted(): void
    {
        $only = $this->type('L')->latestVersion();

        $crawler = $this->client->request('GET', $this->editUrl($only));
        self::assertCount(0, $crawler->filter('form[data-version-delete]'));

        $this->delete($only);
        $this->em->clear();
        self::assertNotNull($this->em->find(TypeDiplomeVersion::class, $only->getId()));
    }

    public function testVersionWithChildCannotBeDeleted(): void
    {
        $first = $this->type('L')->latestVersion();
        $creator = static::getContainer()->get(NextVersionCreator::class);
        $middle = $creator->create($this->type('L'));
        $creator->create($this->type('L'));

        $this->delete($middle);

        $this->em->clear();
        self::assertNotNull($this->em->find(TypeDiplomeVersion::class, $middle->getId()));
        self::assertNotNull($first);
    }

    public function testVersionUsedByFormationsCannotBeDeleted(): void
    {
        $used = $this->type('L')->latestVersion();
        static::getContainer()->get(NextVersionCreator::class)->create($this->type('L'));
        $this->em->clear();
        $used = $this->em->find(TypeDiplomeVersion::class, $used->getId());
        $used->setParentVersion(null);
        foreach ($this->em->getRepository(TypeDiplomeVersion::class)->findBy(['parentVersion' => $used]) as $child) {
            $child->setParentVersion(null);
        }
        $this->em->flush();

        $this->delete($used);

        $this->em->clear();
        self::assertNotNull($this->em->find(TypeDiplomeVersion::class, $used->getId()));
    }

    private function delete(TypeDiplomeVersion $version): void
    {
        $this->client->request('POST', sprintf('/diplomes/%d/versions/%d/supprimer', $version->getTypeDiplome()->getId(), $version->getId()), ['_csrf_token' => $this->csrfToken()]);
    }

    private function type(string $key): TypeDiplome
    {
        return $this->em->getRepository(TypeDiplome::class)->findOneBy(['key' => $key]);
    }

    private function editUrl(TypeDiplomeVersion $version): string
    {
        return sprintf('/diplomes/%d/versions/%d/informations', $version->getTypeDiplome()->getId(), $version->getId());
    }
}
