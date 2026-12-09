<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Diplome\Check\StructureChecker;
use App\Diplome\StructureInstantiator;
use App\Entity\Formation;
use App\Entity\TypeDiplome;
use App\Maquette\Doc\TreeNode;
use App\Maquette\Maquette;
use App\Tests\Support\ResetsDatabase;
use App\Tests\Support\SameOriginCsrf;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class DiplomeEditTest extends WebTestCase
{
    use ResetsDatabase;
    use SameOriginCsrf;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->sameOrigin($this->client);
        $this->resetDatabase();
    }

    private function type(string $key): TypeDiplome
    {
        return $this->em->getRepository(TypeDiplome::class)->findOneBy(['key' => $key]);
    }

    private function editPath(TypeDiplome $type, string $step): string
    {
        return sprintf('/diplomes/%d/versions/%d/%s', $type->getId(), $type->latestVersion()->getId(), $step);
    }

    /** Formation du type donné, instanciée depuis sa dernière version. */
    private function formationOf(string $key, int $duration = 1): Formation
    {
        $type = $this->type($key);
        $formation = new Formation('Formation '.$key);
        $formation->setTypeDiplome($type)->setAnneeUniversitaire($type->latestVersion()->getAnneeUniversitaire());
        $this->em->persist($formation);
        $this->em->flush();
        $maquette = static::getContainer()->get(Maquette::class);
        $doc = $maquette->open($formation);
        static::getContainer()->get(StructureInstantiator::class)->instantiate($doc, $type->latestVersion(), $duration, false);
        $maquette->saveGenerated($formation, $doc, 'Création');

        return $formation;
    }

    public function testStepsAreShownAsNumberedWizardSteps(): void
    {
        $crawler = $this->client->request('GET', $this->editPath($this->type('BUT'), 'formulaires'));

        self::assertResponseIsSuccessful();
        $steps = $crawler->filter('nav.wsteps a.wstep');
        self::assertGreaterThan(1, $steps->count());
        self::assertSame('1', trim($steps->first()->filter('.wstep-num')->text()));
        $current = $crawler->filter('nav.wsteps a.wstep-current[aria-current=page]');
        self::assertCount(1, $current);
        self::assertSame('formulaires', $current->attr('data-step'));
        // les entrées du canevas s'alignent en colonnes
        self::assertGreaterThan(0, $crawler->filter('[data-fiche=formation] .canvas-row')->count());
    }

    public function testMcccStepRestrictsTypesForTheWholeFormation(): void
    {
        $type = $this->type('BUT');
        // un EC de nature « sae » dans une formation BUT
        $formation = $this->formationOf('BUT', 6);
        $maquette = static::getContainer()->get(Maquette::class);
        $doc = $maquette->open($formation);
        $ue = current(array_filter($doc->allNodes(), static fn (TreeNode $n) => 'ue' === $n->typeKey));
        $ec = $doc->addNode($ue->nid, 'ec', 'SAÉ 1');
        $ec->setAttribute('natureElement', 'sae');
        $maquette->save($formation, $doc, 'Ajout');

        $crawler = $this->client->request('GET', $this->editPath($type, 'mccc'));
        self::assertResponseIsSuccessful();
        // une ligne par type de MCCC du référentiel, cochée s'il est autorisé dans la formation
        $rows = $crawler->filter('[data-mcc-type]')->each(static fn ($n) => $n->attr('data-mcc-type'));
        self::assertEqualsCanonicalizing(['CT', 'CC_CT', 'CC', 'CCI'], $rows);
        self::assertEqualsCanonicalizing(['CC', 'CT'], $crawler->filter('[data-mcc-type]:has(input[type=checkbox]:checked)')->each(static fn ($n) => $n->attr('data-mcc-type')));

        $values = $crawler->filter('form#wizard-form')->form()->getPhpValues();
        unset($values['mcc_config']['types'][array_search('CT', $rows, true)]['enabled']);
        $values['confirmImpact'] = '1'; // la formation créée plus haut utilise cette version
        $this->client->request('POST', $this->editPath($type, 'mccc'), $values);
        self::assertResponseRedirects($this->editPath($type, 'mccc'));

        $this->em->clear();
        self::assertSame(['CC'], array_keys($this->type('BUT')->latestVersion()->config()->mccc));

        // le panneau de cet EC ne propose que CC
        $crawler = $this->client->request('GET', sprintf('/formations/%d/nodes/%s', $formation->getId(), $ec->nid));
        self::assertSame(['CC'], $crawler->filter('input[type=radio][name="attr_mccc[type]"]')->each(static fn ($n) => $n->attr('value')));
        // la nature se choisit parmi celles de la version
        self::assertSame(['', 'ressource', 'sae', 'stage', 'portfolio'], $crawler->filter('select[name=attr_natureElement] option')->each(static fn ($n) => $n->attr('value')));
    }

    public function testBccLevelsAndLinkLevelAreStored(): void
    {
        $type = $this->type('M2E');
        $crawler = $this->client->request('GET', $this->editPath($type, 'bcc'));
        // une ligne par niveau, plus une option par niveau dans « niveau relié »
        self::assertCount(3, $crawler->filter('input[name^="bcc_config[levels]"]'));
        self::assertSame(['', '0', '1', '2'], $crawler->filter('select[name="bcc_config[linkLevel]"] option')->each(static fn ($n) => $n->attr('value')));

        $this->submitBcc($type, ['Bloc', 'Objectif', 'Attendu', 'Indicateur'], '2');
        self::assertResponseRedirects($this->editPath($type, 'bcc'));

        $this->em->clear();
        $config = $this->type('M2E')->latestVersion()->config();
        self::assertSame(['Bloc', 'Objectif', 'Attendu', 'Indicateur'], $config->bccLevels);
        self::assertSame(2, $config->bccLinkLevel);
    }

    public function testBccLevelsCanBeRemovedDownToOne(): void
    {
        $type = $this->type('M2E');
        // indices non contigus : lignes retirées puis ajoutées côté écran
        $this->submitBcc($type, [0 => 'Bloc', 5 => 'Compétence'], '');
        self::assertResponseRedirects($this->editPath($type, 'bcc'));
        $this->em->clear();
        $config = $this->type('M2E')->latestVersion()->config();
        self::assertSame(['Bloc', 'Compétence'], $config->bccLevels);
        self::assertSame(1, $config->bccLinkLevel);

        $this->submitBcc($type, ['Bloc'], '');
        self::assertResponseRedirects($this->editPath($type, 'bcc'));
        $this->em->clear();
        self::assertSame(['Bloc'], $this->type('M2E')->latestVersion()->config()->bccLevels);
    }

    public function testBccRequiresAtLeastOneNamedLevel(): void
    {
        $type = $this->type('M2E');
        $this->submitBcc($type, [], '');
        self::assertResponseStatusCodeSame(422);
        $this->submitBcc($type, ['Bloc', ''], '');
        self::assertResponseStatusCodeSame(422);

        $this->em->clear();
        self::assertSame(['Bloc', 'Objectif', 'Attendu'], $this->type('M2E')->latestVersion()->config()->bccLevels);
    }

    public function testBccRejectsLinkLevelBeyondDeclaredLevels(): void
    {
        $type = $this->type('M2E');
        $this->submitBcc($type, ['Bloc'], '2');
        self::assertResponseStatusCodeSame(422);

        $this->em->clear();
        self::assertSame(['Bloc', 'Objectif', 'Attendu'], $this->type('M2E')->latestVersion()->config()->bccLevels);
    }

    public function testSavingUsedVersionRequiresImpactConfirmation(): void
    {
        $this->formationOf('L', 3);
        $type = $this->type('L');
        $crawler = $this->client->request('GET', $this->editPath($type, 'bcc'));
        // les formations concernées sont listées avant l'enregistrement
        self::assertStringContainsString('Formation L', $crawler->filter('[data-impact]')->text());

        $this->submitBcc($type, ['Savoirs'], '0');
        self::assertResponseStatusCodeSame(422);
        $this->em->clear();
        self::assertSame(['Bloc', 'Compétence'], $this->type('L')->latestVersion()->config()->bccLevels);

        $this->submitBcc($type, ['Savoirs'], '0', confirm: true);
        self::assertResponseRedirects($this->editPath($type, 'bcc'));
        $this->em->clear();
        self::assertSame(['Savoirs'], $this->type('L')->latestVersion()->config()->bccLevels);
    }

    /**
     * Soumet l'étape BCC comme l'écran : liste des niveaux (indices quelconques) et niveau relié.
     *
     * @param array<int, string> $levels
     */
    public function testStepsSaveThemselvesBehindOneImpactConfirmation(): void
    {
        $this->formationOf('L', 3);
        $type = $this->type('L');

        foreach (['formulaires', 'bcc', 'structure', 'informations'] as $step) {
            $crawler = $this->client->request('GET', $this->editPath($type, $step));
            self::assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter('button[form="wizard-form"]:not([formtarget]):not([name])'), $step.' : plus de bouton Enregistrer');
            self::assertCount(1, $crawler->filter('[data-impact] input[data-impact-confirm]'), $step.' : une seule case, en haut');
            self::assertCount(1, $crawler->filter('[data-controller~="wizard-autosave"][data-form-key]'));
        }
    }

    private function submitBcc(TypeDiplome $type, array $levels, string $link, bool $confirm = false): void
    {
        $crawler = $this->client->request('GET', $this->editPath($type, 'bcc'));
        $form = $crawler->filter('form#wizard-form')->form();
        $values = $form->getPhpValues();
        $values['bcc_config']['levels'] = $levels;
        $values['bcc_config']['linkLevel'] = $link;
        if ($confirm) {
            $values['confirmImpact'] = '1';
        }
        $this->client->request($form->getMethod(), $form->getUri(), $values);
    }

    public function testNewYearVersionCopiesPrevious(): void
    {
        $type = $this->type('L');
        $previous = $type->latestVersion();
        $this->client->request('POST', sprintf('/diplomes/%d/versions', $type->getId()), ['_csrf_token' => $this->csrfToken()]);
        self::assertResponseRedirects();

        $this->em->clear();
        $versions = $this->type('L')->getVersions();
        self::assertCount(2, $versions);
        self::assertSame('2027-2028', $versions[1]->getAnneeUniversitaire());
        // même configuration, sauf les formulaires : la nouvelle version a ses propres copies, recopiées des précédentes
        $without = static fn (array $c) => array_diff_key($c, ['canvas' => 1, 'elementForms' => 1]);
        self::assertSame($without($previous->config()->toArray()), $without($versions[1]->config()->toArray()));
        $types = $this->em->getRepository(\App\Entity\NodeType::class);
        foreach ($versions[1]->config()->elementForms as $typeKey => $formKey) {
            $form = $types->findOneBy(['key' => $formKey]);
            self::assertSame($versions[1]->getId(), $form->getOwnerVersion()?->getId());
            self::assertSame($previous->config()->elementFormFor($typeKey), $form->getOrigin()?->getKey());
        }
    }

    public function testListOffersEditAndNewVersion(): void
    {
        $type = $this->type('L');
        $crawler = $this->client->request('GET', '/diplomes');
        self::assertCount(1, $crawler->filter(sprintf('a[data-action=edit][href="%s"]', $this->editPath($type, 'informations'))));
        self::assertCount(1, $crawler->filter(sprintf('form[action="/diplomes/%d/versions"] button[data-action=new-version]', $type->getId())));
    }

    public function testEditRejectsNonEditableStepAndForeignVersion(): void
    {
        $type = $this->type('L');
        $this->client->request('GET', $this->editPath($type, 'recapitulatif'));
        self::assertResponseStatusCodeSame(404);
        $other = $this->type('BUT');
        $this->client->request('GET', sprintf('/diplomes/%d/versions/%d/bcc', $other->getId(), $type->latestVersion()->getId()));
        self::assertResponseStatusCodeSame(404);
    }

    public function testNoMorePropagationToFormations(): void
    {
        $this->formationOf('LP');
        $type = $this->type('LP');

        $crawler = $this->client->request('GET', $this->editPath($type, 'structure'));
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-action="propagate"]'));

        $this->client->request('POST', sprintf('/diplomes/%d/propager/%d', $type->getId(), $type->latestVersion()->getId()), ['_csrf_token' => $this->csrfToken()]);
        self::assertResponseStatusCodeSame(404);
    }

    public function testBccLinkLevelDefaultsToLastLevel(): void
    {
        $type = $this->type('M2E'); // 3 niveaux, lien sur le dernier
        $crawler = $this->client->request('GET', $this->editPath($type, 'bcc'));
        $values = $crawler->filter('form#wizard-form')->form()->getPhpValues();
        $values['bcc_config'] = ['levels' => ['A', 'B'], 'linkLevel' => '0', '_token' => $this->formToken()];
        $this->client->request('POST', $this->editPath($type, 'bcc'), $values);
        self::assertResponseRedirects();

        // deux niveaux, lien explicite sur le premier ; puis trois niveaux avec l'option par défaut : le dernier
        $values['bcc_config'] = ['levels' => ['A', 'B', 'C'], 'linkLevel' => '', '_token' => $this->formToken()];
        $this->client->request('POST', $this->editPath($type, 'bcc'), $values);
        self::assertResponseRedirects();
        $this->em->clear();
        $config = $this->type('M2E')->latestVersion()->config();
        self::assertSame(['A', 'B', 'C'], $config->bccLevels);
        self::assertSame(2, $config->bccLinkLevel);
    }

    public function testBccDefaultOptionOnFreshConfigLinksLastLevel(): void
    {
        $type = $this->type('M2E');
        $crawler = $this->client->request('GET', $this->editPath($type, 'bcc'));
        $values = $crawler->filter('form#wizard-form')->form()->getPhpValues();
        $values['bcc_config'] = ['levels' => ['Bloc', 'Objectif', 'Attendu'], 'linkLevel' => '', '_token' => $this->formToken()];
        $this->client->request('POST', $this->editPath($type, 'bcc'), $values);
        $this->em->clear();
        self::assertSame(2, $this->type('M2E')->latestVersion()->config()->bccLinkLevel);
    }

    public function testInformationsOfUsedTypeNeedConfirmationAndKeepSigle(): void
    {
        $this->formationOf('L', 3);
        $type = $this->type('L');
        $crawler = $this->client->request('GET', $this->editPath($type, 'informations'));
        self::assertCount(0, $crawler->filter('input[name="informations[anneeUniversitaire]"]'));
        self::assertCount(1, $crawler->filter('input[name="informations[sigle]"][disabled]'));

        $values = $crawler->filter('form#wizard-form')->form()->getPhpValues();
        $values['informations']['label'] = 'Licence rénovée';
        $values['informations']['description'] = 'Nouvelle description';
        $values['informations']['sigle'] = 'HACK';
        $this->client->request('POST', $this->editPath($type, 'informations'), $values);
        self::assertResponseStatusCodeSame(422);
        $this->em->clear();
        self::assertSame('Licence', $this->type('L')->getLabel());

        $values['confirmImpact'] = '1';
        $this->client->request('POST', $this->editPath($type, 'informations'), $values);
        self::assertResponseRedirects($this->editPath($type, 'informations'));
        $this->em->clear();
        $saved = $this->type('L');
        self::assertSame('Licence rénovée', $saved->getLabel());
        self::assertSame('Nouvelle description', $saved->getDescription());
        self::assertSame('L', $saved->getSigle());
    }

    public function testSigleOfUnusedTypeIsEditableWithUniqueness(): void
    {
        $type = $this->type('M2E');
        $crawler = $this->client->request('GET', $this->editPath($type, 'informations'));
        self::assertCount(0, $crawler->filter('input[name="informations[sigle]"][disabled]'));
        $values = $crawler->filter('form#wizard-form')->form()->getPhpValues();

        $values['informations']['sigle'] = 'BUT';
        $this->client->request('POST', $this->editPath($type, 'informations'), $values);
        self::assertResponseStatusCodeSame(422);

        // son propre sigle reste accepté
        $values['informations']['sigle'] = 'M2E';
        $values['informations']['label'] = 'Master M2E bis';
        $this->client->request('POST', $this->editPath($type, 'informations'), $values);
        self::assertResponseRedirects();

        $values['informations']['sigle'] = 'M2X';
        $this->client->request('POST', $this->editPath($type, 'informations'), $values);
        self::assertResponseRedirects();
        $this->em->clear();
        $saved = $this->em->getRepository(TypeDiplome::class)->findOneBy(['sigle' => 'M2X']);
        self::assertSame('Master M2E bis', $saved->getLabel());
    }

    public function testStructureTabRendersTree(): void
    {
        $type = $this->type('BUT');
        $crawler = $this->client->request('GET', $this->editPath($type, 'structure'));
        self::assertResponseIsSuccessful();
        self::assertSame(['annee', 'semestre', 'ue', 'ec'], $crawler->filter('[data-tree-level]')->each(static fn ($n) => $n->attr('data-tree-level')));
        self::assertStringContainsString('coef. vers les UE', $crawler->filter('[data-tree-level="ec"]')->text());
        $links = $crawler->filter('[data-ec-type] a[data-link="fiche"]');
        self::assertGreaterThan(0, $links->count());
        self::assertSame($this->editPath($type, 'formulaires'), $links->first()->attr('href'));

        // enregistrer l'onglet tel quel ne change rien (le BUT de démo a une formation : confirmation demandée)
        $before = $type->latestVersion()->config()->structure->toArray();
        $form = $crawler->filter('form#wizard-form')->form();
        // la case d'accord est en haut de la page : le navigateur ajoute `confirmImpact` à l'envoi
        $this->client->request('POST', $form->getUri(), $form->getPhpValues() + ['confirmImpact' => '1']);
        self::assertResponseRedirects($this->editPath($type, 'structure'));
        $this->em->clear();
        self::assertSame($before, $this->type('BUT')->latestVersion()->config()->structure->toArray());
    }

    public function testNumberStyleOfALevelIsSavedAndAppliedToFormations(): void
    {
        $type = $this->type('BUT');
        $crawler = $this->client->request('GET', $this->editPath($type, 'structure'));
        $form = $crawler->filter('form#wizard-form')->form();
        $form['structure[levels][1][numberStyle]']->select('roman');
        $this->client->request('POST', $form->getUri(), $form->getPhpValues() + ['confirmImpact' => '1']);
        self::assertResponseRedirects($this->editPath($type, 'structure'));
        $this->em->clear();

        $levels = $this->type('BUT')->latestVersion()->config()->structure->levels;
        self::assertSame(['annee', 'semestre', 'ue', 'ec'], array_map(static fn ($l) => $l->typeKey, $levels));
        self::assertSame('roman', $levels[1]->numberStyle);
    }

    public function testLockedFirstLevelKeepsFormationsValid(): void
    {
        $formation = $this->formationOf('L', 3);
        $type = $this->type('L');
        $crawler = $this->client->request('GET', $this->editPath($type, 'structure'));
        $form = $crawler->filter('form#wizard-form')->form();
        $form['structure[levels][0][locked]']->select('1');
        // la valeur que l'ancien contrôleur écrivait dans le nombre (caché) du premier niveau
        $form['structure[levels][0][count][mode]']->select('exact');
        $form['structure[levels][0][count][value]'] = '1';
        $this->client->request('POST', $form->getUri(), $form->getPhpValues() + ['confirmImpact' => '1']);
        self::assertResponseRedirects($this->editPath($type, 'structure'));
        $this->em->clear();
        $level = $this->type('L')->latestVersion()->config()->structure->levels[0];
        self::assertTrue($level->locked);
        self::assertNull($level->count);

        $doc = static::getContainer()->get(Maquette::class)->open($this->em->find(Formation::class, $formation->getId()));
        $violations = static::getContainer()->get(StructureChecker::class)->check($doc, $this->type('L')->latestVersion()->config());
        self::assertSame([], array_values(array_filter($violations, static fn ($v) => $v->blocking)));
    }
}
