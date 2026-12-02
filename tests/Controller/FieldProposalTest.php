<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Diplome\NextVersionCreator;
use App\Entity\NodeType;
use App\Entity\TypeDiplome;
use App\Formulaire\FormResolver;
use App\Formulaire\ResolvedField;
use App\Tests\Support\FormationFactory;
use App\Tests\Support\ResetsDatabase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Un champ ajouté au modèle de base se propose aux types de diplôme qui en descendent ; il ne s'impose pas. */
final class FieldProposalTest extends WebTestCase
{
    use ResetsDatabase;

    private const BASE = 'param_presentation_formation';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->resetDatabase();
    }

    public function testAddingFieldToBaseOpensProposalWithDescendantCopies(): void
    {
        // copie de copie : la version suivante de la Licence recopie la copie de la Licence
        static::getContainer()->get(NextVersionCreator::class)->create($this->em->getRepository(TypeDiplome::class)->findOneBy(['key' => 'L']));

        $crawler = $this->addToBase('rncp_test');

        $boxes = $crawler->filter('dialog[data-propose] input[name="targets[]"]');
        $expected = array_map(static fn (NodeType $t) => (string) $t->getId(), $this->copiesOfBase());
        self::assertCount(6, $expected); // L, LP, M, M2E, BUT, et L de l'année suivante
        self::assertEqualsCanonicalizing($expected, $boxes->each(static fn ($n) => $n->attr('value')));
        self::assertStringContainsString('Licence', $crawler->filter('dialog[data-propose]')->text());
    }

    public function testProposalAddsFieldOnlyToCheckedCopies(): void
    {
        $this->addToBase('rncp_test');
        [$checked, $unchecked] = $this->copiesOfBase();

        $this->client->request('POST', sprintf('/administration/node-types/%d/champs/rncp_test/proposer', $this->form(self::BASE)->getId()), ['targets' => [$checked->getId()], 'confirmImpact' => '1']);
        self::assertResponseRedirects();

        $field = $this->resolved($checked->getKey(), 'rncp_test');
        self::assertNotNull($field);
        self::assertContains(ResolvedField::ADDED, $field->origins);
        self::assertNull($this->resolved($unchecked->getKey(), 'rncp_test'));
    }

    public function testProposedSocleFieldArrivesLocked(): void
    {
        $this->addToBase('rncp_test');
        $base = $this->form(self::BASE);
        $base->setLockedCapabilities([...$base->getLockedCapabilities(), 'rncp_test']);
        $this->em->flush();
        $copy = $this->copiesOfBase()[0];

        $this->client->request('POST', sprintf('/administration/node-types/%d/champs/rncp_test/proposer', $base->getId()), ['targets' => [$copy->getId()], 'confirmImpact' => '1']);

        $this->em->clear();
        self::assertTrue($this->form($copy->getKey())->isCapabilityLocked('rncp_test'));
    }

    public function testProposalRejectsNonCandidate(): void
    {
        $this->addToBase('rncp_test');
        $other = $this->form('param_organisation_formation__l_2026');

        $this->client->request('POST', sprintf('/administration/node-types/%d/champs/rncp_test/proposer', $this->form(self::BASE)->getId()), ['targets' => [$other->getId()]]);

        self::assertNull($this->resolved($other->getKey(), 'rncp_test'));
    }

    public function testProposalToCopyUsedByFormationsAsksImpactConfirmation(): void
    {
        FormationFactory::create(static::getContainer())->fromType('L', 3, 'Licence de test');
        $crawler = $this->addToBase('rncp_test');
        self::assertCount(1, $crawler->filter('dialog[data-propose] input[name="confirmImpact"]'));
        $copy = $this->form(self::BASE.'__l_2026');
        $url = sprintf('/administration/node-types/%d/champs/rncp_test/proposer', $this->form(self::BASE)->getId());

        $this->client->request('POST', $url, ['targets' => [$copy->getId()]]);
        self::assertResponseRedirects();
        self::assertNull($this->resolved($copy->getKey(), 'rncp_test'));

        $this->client->request('POST', $url, ['targets' => [$copy->getId()], 'confirmImpact' => '1']);
        self::assertNotNull($this->resolved($copy->getKey(), 'rncp_test'));
    }

    public function testCopyAddDoesNotPropose(): void
    {
        $this->client->request('POST', sprintf('/administration/node-types/%d/champs', $this->form(self::BASE.'__l_2026')->getId()), ['label' => 'Local', 'key' => 'local_test', 'type' => 'text', 'confirmImpact' => '1']);

        self::assertStringNotContainsString('propose=', (string) $this->client->getResponse()->headers->get('Location'));
    }

    private function addToBase(string $key): \Symfony\Component\DomCrawler\Crawler
    {
        $this->client->request('POST', sprintf('/administration/node-types/%d/champs', $this->form(self::BASE)->getId()), ['label' => 'Code RNCP', 'key' => $key, 'type' => 'text', 'tab' => 'presentation']);
        self::assertResponseRedirects();
        self::assertStringContainsString('propose='.$key, (string) $this->client->getResponse()->headers->get('Location'));

        return $this->client->followRedirect();
    }

    /** @return list<NodeType> */
    private function copiesOfBase(): array
    {
        $this->em->clear();
        $base = $this->form(self::BASE);

        return array_values(array_filter(
            $this->em->getRepository(NodeType::class)->findAll(),
            static function (NodeType $t) use ($base): bool {
                for ($o = $t->getOrigin(); null !== $o; $o = $o->getOrigin()) {
                    if ($o->getId() === $base->getId()) {
                        return $t->isCopy();
                    }
                }

                return false;
            },
        ));
    }

    private function resolved(string $formKey, string $key): ?ResolvedField
    {
        $this->em->clear();
        foreach (static::getContainer()->get(FormResolver::class)->fields($this->form($formKey)) as $f) {
            if ($f->getKey() === $key) {
                return $f;
            }
        }

        return null;
    }

    private function form(string $key): NodeType
    {
        return $this->em->getRepository(NodeType::class)->findOneBy(['key' => $key]);
    }
}
