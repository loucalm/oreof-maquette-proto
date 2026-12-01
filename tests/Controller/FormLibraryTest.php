<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Diplome\Spec\CanvasEntry;
use App\Diplome\Spec\CanvasSpec;
use App\Entity\FieldDef;
use App\Entity\NodeType;
use App\Enum\FormScope;
use App\Formulaire\FormResolver;
use App\Formulaire\ResolvedField;
use App\Tests\Support\EditsCanvas;
use App\Tests\Support\FormationFactory;
use App\Tests\Support\ResetsDatabase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Bibliothèque de formulaires (/node-types) : variantes, réglages propres à chaque formulaire, confirmation d'impact. */
final class FormLibraryTest extends WebTestCase
{
    use EditsCanvas;
    use ResetsDatabase;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->resetDatabase();
    }

    public function testEditingFieldLabelOnSocleStaysOnThatForm(): void
    {
        $socle = $this->form('param_presentation_formation');
        $field = $this->fieldDef('objectif');

        $this->client->request('POST', sprintf('/administration/node-types/%d/champs/%d', $socle->getId(), $field->getId()), ['label' => 'But', 'type' => 'textarea', 'required' => '1', 'help' => 'Aide propre', 'confirmImpact' => '1']);

        $this->em->clear();
        self::assertSame('Objectif', $this->fieldDef('objectif')->getLabel());
        self::assertSame('But', $this->resolved('param_presentation_formation', 'objectif')->label);
        self::assertSame('Aide propre', $this->resolved('param_presentation_formation', 'objectif')->help);
        self::assertSame('Objectif', $this->resolved('param_presentation_parcours', 'objectif')->label);
    }

    public function testModificationOfUsedFormRequiresImpactConfirmation(): void
    {
        FormationFactory::create(static::getContainer())->fromType('BUT', 6);
        $socle = $this->form('param_presentation_formation__but_2026');
        $url = sprintf('/administration/node-types/%d/champs/%d', $socle->getId(), $this->fieldDef('objectif')->getId());
        $edit = ['label' => 'But', 'type' => 'textarea', 'required' => '1'];

        $this->client->request('POST', $url, $edit);
        self::assertResponseRedirects();
        $this->em->clear();
        self::assertSame('Objectif', $this->resolved('param_presentation_formation__but_2026', 'objectif')->label);

        $crawler = $this->client->request('GET', sprintf('/node-types/%d/edit', $socle->getId()));
        self::assertStringContainsString('BUT', $crawler->filter('[data-form-usage]')->text());

        $this->client->request('POST', $url, $edit + ['confirmImpact' => '1']);
        $this->em->clear();
        self::assertSame('But', $this->resolved('param_presentation_formation__but_2026', 'objectif')->label);
    }

    public function testUsedFormCannotBeDeleted(): void
    {
        $variant = $this->variantOf('param_presentation_formation');
        $formation = FormationFactory::create(static::getContainer())->fromType('BUT', 6);
        $this->changeEntry($formation, CanvasSpec::FORMATION, 'presentation', static fn (CanvasEntry $e) => new CanvasEntry($e->key, $variant->getKey(), null, $e->label, $e->hidden));

        $this->client->request('POST', sprintf('/node-types/%d/delete', $variant->getId()));

        $this->em->clear();
        self::assertNotNull($this->form($variant->getKey()));
    }

    public function testUnusedVariantCanBeDeleted(): void
    {
        $variant = $this->variantOf('param_presentation_formation');

        $this->client->request('POST', sprintf('/node-types/%d/delete', $variant->getId()));

        $this->em->clear();
        self::assertNull($this->form($variant->getKey()));
    }

    public function testKeyOfUsedFormCannotChange(): void
    {
        $socle = $this->form('param_presentation_formation__l_2026');
        $this->client->request('POST', '/role/superadmin');

        $this->client->request('POST', sprintf('/node-types/%d/edit', $socle->getId()), ['label' => 'Présentation', 'key' => 'presentation_renommee', 'confirmImpact' => '1']);

        $this->em->clear();
        self::assertNotNull($this->form('param_presentation_formation__l_2026'));
        self::assertNull($this->form('presentation_renommee'));
    }

    private function form(string $key): ?NodeType
    {
        return $this->em->getRepository(NodeType::class)->findOneBy(['key' => $key]);
    }

    private function fieldDef(string $key): ?FieldDef
    {
        return $this->em->getRepository(FieldDef::class)->findOneBy(['key' => $key]);
    }

    /** Autre formulaire de même portée et mêmes champs (il n'y a plus de variante héritée). */
    private function variantOf(string $parentKey): NodeType
    {
        $parent = $this->form($parentKey);
        $other = (new NodeType($parentKey.'_'.bin2hex(random_bytes(2)), $parent->getLabel().' · autre'))
            ->setFamily($parent->getFamily())
            ->setScope($parent->getScope())
            ->setCapabilities($parent->getCapabilities());
        $this->em->persist($other);
        $this->em->flush();
        static::getContainer()->get(\App\Repository\NodeTypeRepository::class)->reset();

        return $other;
    }

    private function resolved(string $formKey, string $field, bool $withHidden = false): ResolvedField
    {
        foreach (static::getContainer()->get(FormResolver::class)->fields($this->form($formKey), $withHidden) as $f) {
            if ($f->getKey() === $field) {
                return $f;
            }
        }
        self::fail("Champ $field absent de $formKey");
    }
}
