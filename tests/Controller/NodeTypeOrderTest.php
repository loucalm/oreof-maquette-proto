<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Enum\NodeFamily;
use App\Entity\NodeType;
use App\Repository\NodeTypeRepository;
use App\Tests\Support\ResetsDatabase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/** L'ordre des types d'éléments se règle par glisser-déposer ou flèches, jamais par une valeur saisie. */
final class NodeTypeOrderTest extends WebTestCase
{
    use ResetsDatabase;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->resetDatabase();
    }

    public function testNoPositionInputInTypeForm(): void
    {
        $crawler = $this->client->request('GET', sprintf('/node-types/%d/edit', $this->type('semestre')->getId()));

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('input[name=position]'));
    }

    public function testStructureColumnOfBaseModelIsDraggableWithArrows(): void
    {
        $crawler = $this->client->request('GET', '/node-types?niveau=parcours');

        $list = $crawler->filter('[data-nav-group="structure"] [data-controller~="chain"]');
        self::assertCount(1, $list);
        self::assertSame($this->structuralKeys(), $list->filter('[data-chain-key]')->each(static fn (Crawler $n) => (string) $n->attr('data-chain-key')));
        self::assertGreaterThan(0, $list->filter('form[data-type-move="down"]')->count());
    }

    public function testArrowMovesTypeDownEverywhere(): void
    {
        $before = $this->structuralKeys();
        $crawler = $this->client->request('GET', '/node-types?niveau=parcours');

        $this->client->submit($crawler->filter(sprintf('[data-nav-group="structure"] [data-chain-key="%s"] form[data-type-move="down"]', $before[0]))->form());

        self::assertResponseRedirects('/node-types?niveau=parcours');
        $expected = $before;
        [$expected[0], $expected[1]] = [$expected[1], $expected[0]];
        self::assertSame($expected, $this->structuralKeys());
    }

    public function testDropKeepsOtherTypesInPlace(): void
    {
        $allBefore = $this->allKeys();
        $structural = $this->structuralKeys();

        $this->client->request('POST', '/administration/node-types/ordre', ['chain' => array_reverse($structural)]);

        self::assertSame(array_reverse($structural), $this->structuralKeys());
        // les autres familles gardent leur rang
        $others = static fn (array $keys) => array_values(array_diff($keys, $structural));
        self::assertSame($others($allBefore), $others($this->allKeys()));
    }

    public function testNewTypeComesLast(): void
    {
        $this->client->request('POST', '/node-types/new', ['label' => 'Atelier', 'family' => 'structural']);

        $keys = $this->allKeys();
        self::assertSame('Atelier', $this->repo()->findOneByKey(end($keys))?->getLabel());
    }

    private function repo(): NodeTypeRepository
    {
        $this->em->clear();
        $repo = static::getContainer()->get(NodeTypeRepository::class);
        $repo->reset();

        return $repo;
    }

    /** @return list<string> */
    private function allKeys(): array
    {
        return array_map(static fn (NodeType $t) => $t->getKey(), $this->repo()->findAllOrdered());
    }

    /** @return list<string> types de la colonne Structure du modèle de base */
    private function structuralKeys(): array
    {
        $internal = (new \ReflectionClassConstant(\App\Formulaire\FormsEditorNav::class, 'INTERNAL_KEYS'))->getValue();

        return array_values(array_map(
            static fn (NodeType $t) => $t->getKey(),
            array_filter($this->repo()->findAllOrdered(), static fn (NodeType $t) => NodeFamily::Structural === $t->getFamily() && !\in_array($t->getKey(), $internal, true)),
        ));
    }

    private function type(string $key): NodeType
    {
        return $this->em->getRepository(NodeType::class)->findOneBy(['key' => $key]);
    }
}
