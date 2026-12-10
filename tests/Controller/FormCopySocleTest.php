<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\FieldDef;
use App\Entity\NodeType;
use App\Formulaire\FormResolver;
use App\Formulaire\ResolvedField;
use App\Tests\Support\ResetsDatabase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Dans la copie d'un type de diplôme, le socle reste figé ; ce qui est ajouté porte le tag « ajouté ». */
final class FormCopySocleTest extends WebTestCase
{
    use ResetsDatabase;

    private const COPY = 'param_presentation_formation__l_2026';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->resetDatabase();
    }

    public function testSocleFieldCannotBeRemovedHiddenOrMadeOptionalInCopy(): void
    {
        $copy = $this->form(self::COPY);
        $copy->setLockedCapabilities(['objectif']);
        $copy->setFieldSetting('objectif', ['required' => true]);
        $this->em->flush();
        $field = $this->fieldDef('objectif');

        foreach ([
            ['/administration/node-types/%d/champs/%d/supprimer', []],
            ['/administration/node-types/%d/champs/%d/affichage', ['visible' => '0']],
            ['/administration/node-types/%d/champs/%d', ['label' => 'Objectif', 'type' => 'textarea', 'required' => '0']],
        ] as [$url, $data]) {
            $this->client->request('POST', sprintf($url, $copy->getId(), $field->getId()), $data + ['confirmImpact' => '1']);
            self::assertResponseRedirects();
            $crawler = $this->client->followRedirect();
            self::assertStringContainsString('fait partie du socle', $crawler->filter('body')->text());

            $resolved = $this->resolved(self::COPY, 'objectif');
            self::assertNotNull($resolved, $url);
            self::assertFalse($resolved->hidden, $url);
            self::assertTrue($resolved->required, $url);
        }
    }

    public function testLockToggleRefusedAndAbsentInCopy(): void
    {
        $copy = $this->form(self::COPY);
        $copy->setLockedCapabilities(['objectif']);
        $this->em->flush();

        $crawler = $this->client->request('GET', sprintf('/node-types/%d/edit', $copy->getId()));
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('form[action$="/verrou"]'));
        self::assertCount(1, $crawler->filter('[data-key="objectif"] [data-socle]'));

        $this->client->request('POST', sprintf('/administration/node-types/%d/champs/%d/verrou', $copy->getId(), $this->fieldDef('contenu')->getId()), ['confirmImpact' => '1']);
        $this->em->clear();
        self::assertSame(['objectif'], $this->form(self::COPY)->getLockedCapabilities());
    }

    public function testFieldAddedInCopyIsTaggedAdded(): void
    {
        $copy = $this->form(self::COPY);
        $this->client->request('POST', sprintf('/administration/node-types/%d/champs', $copy->getId()), ['label' => 'Partenaires', 'key' => 'partenaires_lp', 'type' => 'text', 'confirmImpact' => '1']);

        $resolved = $this->resolved(self::COPY, 'partenaires_lp');
        self::assertNotNull($resolved);
        self::assertContains(ResolvedField::ADDED, $resolved->origins);
        $crawler = $this->client->request('GET', sprintf('/node-types/%d/edit', $copy->getId()));
        self::assertStringContainsString('ajouté', $crawler->filter('[data-key="partenaires_lp"]')->text());
    }

    public function testMissingOriginFieldCanBeAddedLater(): void
    {
        $copy = $this->form(self::COPY);
        $copy->setCapabilities(array_diff_key($copy->getCapabilities(), ['contenu' => true]));
        $this->em->flush();

        $crawler = $this->client->request('GET', sprintf('/node-types/%d/edit', $copy->getId()));
        self::assertCount(1, $crawler->filter('[data-missing-origin-fields] [data-missing="contenu"]'));

        $this->client->request('POST', sprintf('/administration/node-types/%d/champs-du-modele/contenu', $copy->getId()), ['confirmImpact' => '1']);
        self::assertResponseRedirects();

        $resolved = $this->resolved(self::COPY, 'contenu');
        self::assertNotNull($resolved);
        self::assertContains(ResolvedField::ADDED, $resolved->origins);
    }

    public function testSeveralMissingOriginFieldsAreAddedAtOnce(): void
    {
        $copy = $this->form(self::COPY);
        $keys = array_slice(array_map(static fn (ResolvedField $f) => $f->getKey(), static::getContainer()->get(FormResolver::class)->fields($copy)), 0, 3);
        $copy->setCapabilities(array_diff_key($copy->getCapabilities(), array_fill_keys($keys, true)));
        $this->em->flush();

        $crawler = $this->client->request('GET', sprintf('/node-types/%d/edit', $copy->getId()));
        $form = $crawler->filter('form[data-missing-origin-form]');
        self::assertCount(1, $form);
        self::assertCount(3, $form->filter('input[type=checkbox][name="keys[]"]'));

        $this->client->request('POST', sprintf('/administration/node-types/%d/champs-du-modele', $copy->getId()), ['keys' => ['missing:'.$keys[0], 'missing:'.$keys[2]], 'confirmImpact' => '1']);
        self::assertResponseRedirects();

        self::assertNotNull($this->resolved(self::COPY, $keys[0]));
        self::assertNull($this->resolved(self::COPY, $keys[1]));
        self::assertNotNull($this->resolved(self::COPY, $keys[2]));
    }

    public function testLoosenedRequiredFieldCanBeMadeRequiredAgain(): void
    {
        $copy = $this->form(self::COPY);
        $origin = $copy->getOrigin();
        $key = null;
        foreach (static::getContainer()->get(FormResolver::class)->fields($origin) as $f) {
            if ('separator' !== $f->getType() && !$f->isLocked() && !$copy->isCapabilityLocked($f->getKey()) && !$origin->isCapabilityLocked($f->getKey())) {
                $key = $f->getKey();
                break;
            }
        }
        $origin->setFieldSetting($key, ['required' => true]);
        $copy->setFieldSetting($key, ['required' => false]);
        $copy->setSyncBase(static::getContainer()->get(\App\Formulaire\Sync\FormSnapshot::class)->take($origin));
        $this->em->flush();

        $crawler = $this->client->request('GET', sprintf('/node-types/%d/edit', $copy->getId()));
        self::assertCount(1, $crawler->filter('[data-missing-origin-fields] input[name="keys[]"][value="required:'.$key.'"]'));

        $this->client->request('POST', sprintf('/administration/node-types/%d/champs-du-modele', $copy->getId()), ['keys' => ['required:'.$key], 'confirmImpact' => '1']);

        self::assertTrue($this->resolved(self::COPY, $key)->required);
    }

    public function testCopyWithDeletedOriginStillEditable(): void
    {
        $copy = $this->form(self::COPY);
        $copy->setOrigin(null);
        $this->em->flush();

        $crawler = $this->client->request('GET', sprintf('/node-types/%d/edit', $copy->getId()));
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-missing-origin-fields]'));
    }

    public function testStructureCopyFieldDefinitionIsShared(): void
    {
        $version = $this->em->getRepository(\App\Entity\TypeDiplome::class)->findOneBy(['key' => 'L'])->latestVersion();
        $copy = $this->form($version->config()->elementFormFor('ue'));
        $before = $copy->getFieldSettings()['competencies'] ?? [];

        $this->client->request('POST', sprintf('/administration/node-types/%d/champs/%d', $copy->getId(), $this->fieldDef('competencies')->getId()), ['label' => 'Autre libellé', 'type' => 'competencies', 'required' => '1', 'confirmImpact' => '1']);
        $crawler = $this->client->followRedirect();

        self::assertStringContainsString('communs à tous les diplômes', $crawler->filter('body')->text());
        $this->em->clear();
        self::assertSame($before, $this->form($copy->getKey())->getFieldSettings()['competencies'] ?? []);
        self::assertCount(0, $crawler->filter('[data-field-props-target="pane"][data-key="competencies"] form[action$="/champs/'.$this->fieldDef('competencies')->getId().'"]'));
    }

    private function resolved(string $formKey, string $key): ?ResolvedField
    {
        $this->em->clear();
        foreach (static::getContainer()->get(FormResolver::class)->fields($this->form($formKey), true) as $f) {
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

    private function fieldDef(string $key): FieldDef
    {
        return $this->em->getRepository(FieldDef::class)->findOneBy(['key' => $key]);
    }
}
