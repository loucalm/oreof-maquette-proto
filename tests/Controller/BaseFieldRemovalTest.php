<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Diplome\Spec\CanvasEntry;
use App\Diplome\Spec\CanvasSpec;
use App\Diplome\Spec\VersionConfig;
use App\Diplome\TypeDiplomeResolver;
use App\Entity\FieldDef;
use App\Entity\NodeType;
use App\Formulaire\CanvasResolver;
use App\Formulaire\Copy\VersionFormsCopier;
use App\Maquette\Maquette;
use App\Tests\Support\FormationFactory;
use App\Tests\Support\ResetsDatabase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Retirer un champ du modèle de base n'a aucun effet sur les types de diplôme qui l'ont recopié. */
final class BaseFieldRemovalTest extends WebTestCase
{
    use ResetsDatabase;

    private const BASE = 'param_presentation_formation';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->resetDatabase();
    }

    public function testRemovalAsksConfirmationListingTypes(): void
    {
        $this->client->request('POST', $this->removeUrl());
        self::assertResponseRedirects();
        self::assertStringContainsString('retrait=', (string) $this->client->getResponse()->headers->get('Location'));
        $crawler = $this->client->followRedirect();

        $dialog = $crawler->filter('dialog[data-remove-warning]');
        self::assertCount(1, $dialog);
        foreach (['Licence', 'Master', 'BUT'] as $label) {
            self::assertStringContainsString($label, $dialog->text());
        }
        self::assertCount(1, $dialog->filter('input[name="confirmRemove"][value="1"]'));
        $this->em->clear();
        self::assertTrue($this->form(self::BASE)->getCapabilities()['contenu'] ?? false);
    }

    public function testConfirmedRemovalKeepsCopies(): void
    {
        $this->client->request('POST', $this->removeUrl(), ['confirmRemove' => '1']);
        self::assertResponseRedirects();

        $this->em->clear();
        self::assertFalse($this->form(self::BASE)->getCapabilities()['contenu'] ?? false);
        foreach (['l', 'm', 'but'] as $sigle) {
            self::assertTrue($this->form(self::BASE.'__'.$sigle.'_2026')->getCapabilities()['contenu'] ?? false, $sigle);
        }
        self::assertNotNull($this->em->getRepository(FieldDef::class)->findOneBy(['key' => 'contenu']));
    }

    public function testSavedValuesSurviveCopy(): void
    {
        $formation = FormationFactory::create(static::getContainer())->fromType('L', 3, 'Licence de test');
        // version telle qu'avant la recopie : son canevas désigne le formulaire du modèle de base
        $version = static::getContainer()->get(TypeDiplomeResolver::class)->versionFor($formation);
        $canvas = static::getContainer()->get(CanvasResolver::class)->forConfig($version->config());
        $canvas = $canvas->withEntries(CanvasSpec::FORMATION, array_map(
            static fn (CanvasEntry $e) => 'presentation' === $e->key ? new CanvasEntry($e->key, self::BASE, null, $e->label, $e->hidden) : $e,
            $canvas->entries(CanvasSpec::FORMATION),
        ));
        $version->setConfig(VersionConfig::fromArray(['canvas' => $canvas->toArray()] + $version->config()->toArray()));
        $this->em->flush();
        $maquette = static::getContainer()->get(Maquette::class);
        $doc = $maquette->open($formation);
        $doc->setFormationParam('presentation', ['contenu' => 'Programme détaillé']);
        $maquette->save($formation, $doc);

        static::getContainer()->get(VersionFormsCopier::class)->copyVersion($version);

        $crawler = $this->client->request('GET', sprintf('/formations/%d/parametre/presentation', $formation->getId()));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Programme détaillé', $crawler->filter('textarea[name="p[contenu]"]')->text());
    }

    private function removeUrl(): string
    {
        $field = $this->em->getRepository(FieldDef::class)->findOneBy(['key' => 'contenu']);

        return sprintf('/administration/node-types/%d/champs/%d/supprimer', $this->form(self::BASE)->getId(), $field->getId());
    }

    private function form(string $key): NodeType
    {
        return $this->em->getRepository(NodeType::class)->findOneBy(['key' => $key]);
    }
}
