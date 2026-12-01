<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\NodeType;
use App\Formulaire\FormResolver;
use App\Formulaire\ResolvedField;
use App\Tests\Support\ResetsDatabase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Onglets du constructeur de formulaire : bandeau au-dessus des champs, ajout, déplacement, renommage, suppression. */
final class FormTabsTest extends WebTestCase
{
    use ResetsDatabase;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->resetDatabase();
    }

    public function testTabsAreListedAboveFields(): void
    {
        $crawler = $this->client->request('GET', sprintf('/node-types/%d/edit', $this->form('param_presentation_formation')->getId()));

        self::assertResponseIsSuccessful();
        $tab = $crawler->filter('.ftab[data-tab="presentation"]');
        self::assertCount(1, $tab);
        self::assertCount(1, $tab->filter('form[action$="/onglets/presentation/renommer"] input[name=name]'));
        self::assertCount(1, $tab->filter('form[action$="/onglets/presentation/supprimer"]'));
        self::assertCount(1, $crawler->filter('.ftab-add'));
        self::assertCount(1, $crawler->filter('[data-form-tabs-target=panel][data-tab="presentation"]'));
    }

    public function testFieldAddedToNewTabGoesAtTheEnd(): void
    {
        $form = $this->form('param_presentation_formation');

        $this->client->request('POST', sprintf('/administration/node-types/%d/champs', $form->getId()), ['label' => 'Logo', 'type' => 'image', 'tab' => 'Médias', 'confirmImpact' => '1']);

        $this->em->clear();
        $fields = $this->fields('param_presentation_formation');
        $logo = $fields['logo'] ?? self::fail('champ non ajouté');
        self::assertSame('Médias', $logo->tab);
        self::assertSame('image', $logo->getType());
        self::assertSame($logo, end($fields), 'le nouveau champ doit être le dernier');
    }

    public function testRenameMovesFieldsAndRules(): void
    {
        $form = $this->form('param_presentation_formation');
        $before = array_keys(array_filter($this->fields('param_presentation_formation'), static fn (ResolvedField $f) => 'presentation' === $f->tab));
        $this->client->request('POST', sprintf('/administration/node-types/%d/regles', $form->getId()), ['kind' => 'one_of', 'tab' => 'presentation', 'fields' => ['objectif', 'contenu'], 'confirmImpact' => '1']);

        $this->client->request('POST', sprintf('/administration/node-types/%d/onglets/presentation/renommer', $form->getId()), ['name' => 'Présentation générale', 'confirmImpact' => '1']);

        $this->em->clear();
        $after = array_keys(array_filter($this->fields('param_presentation_formation'), static fn (ResolvedField $f) => 'Présentation générale' === $f->tab));
        self::assertNotEmpty($before);
        self::assertSame($before, $after);
        self::assertSame(['Présentation générale'], array_values(array_unique(array_map(static fn ($r) => $r->tab, $this->form('param_presentation_formation')->getValidationRules()))));
        // l'autre formulaire qui partage ces champs garde son onglet
        self::assertSame('presentation', $this->fields('param_presentation_parcours')['objectif']->tab);
    }

    public function testRenameRefusesExistingName(): void
    {
        $form = $this->form('param_presentation_formation');
        $this->client->request('POST', sprintf('/administration/node-types/%d/champs', $form->getId()), ['label' => 'Logo', 'tab' => 'Médias', 'confirmImpact' => '1']);

        $this->client->request('POST', sprintf('/administration/node-types/%d/onglets/Médias/renommer', $form->getId()), ['name' => 'presentation', 'confirmImpact' => '1']);

        $this->em->clear();
        self::assertSame('Médias', $this->fields('param_presentation_formation')['logo']->tab);
    }

    public function testMoveTabUpChangesTabOrder(): void
    {
        $form = $this->form('param_presentation_formation');
        $this->client->request('POST', sprintf('/administration/node-types/%d/champs', $form->getId()), ['label' => 'Logo', 'tab' => 'Médias', 'confirmImpact' => '1']);
        $this->client->request('POST', sprintf('/administration/node-types/%d/champs', $form->getId()), ['label' => 'Bannière', 'tab' => 'Médias', 'confirmImpact' => '1']);
        $order = $this->tabOrder();
        self::assertSame('Médias', end($order));

        $this->client->request('POST', sprintf('/administration/node-types/%d/onglets/Médias/deplacer', $form->getId()), ['dir' => 'up', 'confirmImpact' => '1']);

        $this->em->clear();
        $after = $this->tabOrder();
        $expected = $order;
        $n = \count($expected);
        [$expected[$n - 2], $expected[$n - 1]] = [$expected[$n - 1], $expected[$n - 2]];
        self::assertSame($expected, $after);
        // les champs de l'onglet gardent leur ordre interne
        self::assertSame(['logo', 'banniere'], array_keys(array_filter($this->fields('param_presentation_formation'), static fn (ResolvedField $f) => 'Médias' === $f->tab)));
    }

    /** @return list<string> */
    private function tabOrder(): array
    {
        return array_values(array_unique(array_map(static fn (ResolvedField $f) => $f->tab, array_values($this->fields('param_presentation_formation')))));
    }

    public function testRemoveTabTakesItsFieldsOutOfTheForm(): void
    {
        $form = $this->form('param_presentation_formation');
        $this->client->request('POST', sprintf('/administration/node-types/%d/champs', $form->getId()), ['label' => 'Logo', 'tab' => 'Médias', 'confirmImpact' => '1']);
        $this->client->request('POST', sprintf('/administration/node-types/%d/champs', $form->getId()), ['label' => 'Bannière', 'tab' => 'Médias', 'confirmImpact' => '1']);

        $this->client->request('POST', sprintf('/administration/node-types/%d/onglets/Médias/supprimer', $form->getId()), ['confirmImpact' => '1']);

        $this->em->clear();
        $fields = $this->fields('param_presentation_formation');
        self::assertArrayNotHasKey('logo', $fields);
        self::assertArrayNotHasKey('banniere', $fields);
        self::assertArrayHasKey('objectif', $fields);
    }

    public function testFicheMatiereTabsAreFixed(): void
    {
        $form = $this->form('param_fiche_matiere');
        $crawler = $this->client->request('GET', sprintf('/node-types/%d/edit', $form->getId()));
        self::assertCount(0, $crawler->filter('.ftab form'));
        self::assertCount(0, $crawler->filter('.ftab-add'));

        $this->client->request('POST', sprintf('/administration/node-types/%d/onglets/presentation/renommer', $form->getId()), ['name' => 'Autre', 'confirmImpact' => '1']);

        $this->em->clear();
        self::assertNotContains('Autre', array_map(static fn (ResolvedField $f) => $f->tab, $this->fields('param_fiche_matiere')));
    }

    public function testSocleShowsLockInsteadOfEye(): void
    {
        $crawler = $this->client->request('GET', sprintf('/node-types/%d/edit', $this->form('param_presentation_formation')->getId()));

        $row = $crawler->filter('[data-chain-key="objectif"]');
        self::assertCount(1, $row->filter('form[action$="/verrou"] [data-field-lock]'));
        self::assertCount(0, $row->filter('form[action$="/affichage"]'));
    }

    public function testLockedFieldCannotBeHiddenNorRemovedInVariant(): void
    {
        $socle = $this->form('param_presentation_formation');
        $objectif = $this->em->getRepository(\App\Entity\FieldDef::class)->findOneBy(['key' => 'objectif']);
        $this->client->request('POST', sprintf('/administration/node-types/%d/champs/%d/verrou', $socle->getId(), $objectif->getId()), ['confirmImpact' => '1']);
        $this->em->clear();
        self::assertTrue($this->form('param_presentation_formation')->isCapabilityLocked('objectif'));

        $this->client->request('POST', sprintf('/administration/node-types/%d/variante', $socle->getId()), ['label' => 'Variante test']);
        $variant = $this->em->getRepository(NodeType::class)->findOneBy(['label' => 'Variante test']);
        $crawler = $this->client->request('GET', sprintf('/node-types/%d/edit', $variant->getId()));
        $row = $crawler->filter('[data-chain-key="objectif"]');
        self::assertCount(0, $row->filter('form[action$="/affichage"]'));
        self::assertCount(0, $row->filter('form[action$="/supprimer"]'));
        self::assertCount(1, $crawler->filter('[data-chain-key="contenu"] form[action$="/affichage"]'));

        $this->client->request('POST', sprintf('/administration/node-types/%d/champs/%d/affichage', $variant->getId(), $objectif->getId()), ['visible' => '0', 'confirmImpact' => '1']);
        $this->client->request('POST', sprintf('/administration/node-types/%d/champs/%d/supprimer', $variant->getId(), $objectif->getId()), ['confirmImpact' => '1']);

        $this->em->clear();
        self::assertArrayHasKey('objectif', $this->fields($variant->getKey()));
    }

    public function testRequiredFieldShowsRedAsteriskWithTooltip(): void
    {
        $socle = $this->form('param_presentation_formation');
        $objectif = $this->em->getRepository(\App\Entity\FieldDef::class)->findOneBy(['key' => 'objectif']);
        $this->client->request('POST', sprintf('/administration/node-types/%d/champs/%d', $socle->getId(), $objectif->getId()), ['label' => 'Objectif', 'type' => 'textarea', 'required' => '1', 'confirmImpact' => '1']);

        $crawler = $this->client->request('GET', sprintf('/node-types/%d/edit', $socle->getId()));

        $mark = $crawler->filter('[data-chain-key="objectif"] .field-row [title="Saisie obligatoire"]');
        self::assertCount(1, $mark);
        self::assertSame('*', trim($mark->text()));
    }

    public function testFieldRowsOpenPropertiesInSidePanel(): void
    {
        $crawler = $this->client->request('GET', sprintf('/node-types/%d/edit', $this->form('param_presentation_formation')->getId()));

        self::assertCount(1, $crawler->filter('[data-field-props-target=row][data-key="objectif"]'));
        self::assertCount(0, $crawler->filter('[data-chain-key="objectif"] details'));
        $pane = $crawler->filter('aside.field-props [data-field-props-target=pane][data-key="objectif"]');
        self::assertCount(1, $pane);
        self::assertCount(1, $pane->filter('form[action$="/champs/'.$this->em->getRepository(\App\Entity\FieldDef::class)->findOneBy(['key' => 'objectif'])->getId().'"] input[name=label]'));
    }

    private function form(string $key): NodeType
    {
        return $this->em->getRepository(NodeType::class)->findOneBy(['key' => $key]);
    }

    /** @return array<string, ResolvedField> */
    private function fields(string $formKey): array
    {
        $out = [];
        foreach (static::getContainer()->get(FormResolver::class)->fields($this->form($formKey)) as $f) {
            $out[$f->getKey()] = $f;
        }

        return $out;
    }
}
