# Formulaires recopiés à la création d'un type de diplôme — plan d'implémentation

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Recopier les formulaires du modèle de base (fiches formation et parcours, et
formulaires des éléments de structure) dans chaque version de type de diplôme. La copie
ne garde que son origine. Le socle y est figé, et les ajouts de l'administration se
proposent aux copies sans s'imposer.

**Architecture :**

- Une copie est un `NodeType` à plat. Elle porte trois propriétés : `origin`, `copiedAt`
  et `ownerVersion`.
- `FormCopier` copie un formulaire. `VersionFormsCopier` copie tous les formulaires d'une
  version et réécrit son canevas et son nouveau `elementForms`.
- Les nœuds d'une maquette lisent leurs capacités dans le formulaire recopié de leur
  version (`TreeNode::bindForm`). Leur type garde son identité (clé, numérotation, rôle
  d'EC).
- L'héritage des variantes est supprimé, après aplatissement des variantes existantes.

**Tech Stack :** Symfony 8.1, PHP 8.5, Doctrine ORM (SQLite), Twig, Stimulus, Turbo,
PHPUnit (`WebTestCase`, `KernelTestCase`).

**Spec :** `docs/superpowers/specs/2026-12-01-formulaires-copie-design.md`

## Global Constraints

- **Clés de type de nœud :** elles ne changent jamais (`ec`, `competence`, `bloc_choix` et
  les niveaux des exports MCCC sont en dur). Seul le *formulaire* d'un type d'élément est
  recopié.
- **Pas de lien vivant :** une copie ne relit jamais son origine pour afficher ou valider
  une saisie.
- **Formulaire du modèle de base :** `ownerVersion === null`, et il n'est pas une copie de
  version.
- **Copie :** `ownerVersion !== null`.
- **Fiche matière :** son formulaire n'est pas recopié (scope `fiche_matiere`).
- **Socle d'une copie :** `lockedCapabilities` est recopié et immuable dans la copie. Un
  champ du socle ne peut pas y être retiré, masqué ou rendu facultatif, et le cadenas
  n'est pas proposé.
- **Tag « ajouté » :** il vient du réglage de champ `addedAt` (date ISO `Y-m-d`).
- **Textes d'interface :** en français, dans `translations/*.fr.yaml`. Les flashes suivent
  le ton existant (« … »).
- **Conventions du projet (AGENTS.md) :**
  - attributs PHP et autowiring ;
  - contrôleurs fins ;
  - schéma par `bin/console make:migration` puis `doctrine:migrations:migrate` ;
  - `php-cs-fixer` (règles `@Symfony`) si installé.
- **Commande de test :**
  - `DATABASE_URL="sqlite:////private/tmp/claude-501/-Users-loucalmes--claude-spares-spare-3F8I9k/2fb7488a-c3d8-474e-a60a-2a9bf7d301bd/scratchpad/test.db" php bin/phpunit <filtre>`.
  - Elle se lance avec le sandbox désactivé.
  - La suite complète passe à la fin de chaque tâche (616 tests au départ).
- **Git :**
  - branche `formulaires-copie` ;
  - un commit par tâche, message en français, terminé par
    `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>` ;
  - aucun push.

## Review Focus

1. **Formation d'une version déjà créée avant la commande de recopie.** Ses nœuds doivent
   garder leurs capacités : sans `elementForms`, le formulaire du nœud est son type. Test
   en tâche 4.
2. **Ajout d'un champ du socle proposé à une copie.** Le champ doit arriver verrouillé
   (dans `lockedCapabilities` de la copie). Test en tâche 6.
3. **Copie d'une copie** (type créé depuis « Licence », elle-même copiée du modèle de
   base). La proposition doit la trouver par la chaîne d'`origin`. Test en tâche 6.
4. **Origine supprimée.** `origin` passe à null. La copie continue de s'afficher et de se
   modifier, et la section « Champs du modèle absents » est vide. Test en tâche 5.
5. **Valeurs déjà saisies sur une formation dont la version reçoit des copies.** Les
   valeurs saisies sont conservées, car les clés de champ ne changent pas. Test en
   tâche 7.

---

### Task 1 : Propriétés de copie sur `NodeType`

**Files :**
- Modify : `src/Entity/NodeType.php` (après `$parent`, l. 128-131)
- Modify : `src/Repository/NodeTypeRepository.php`
- Create : `migrations/Version<horodatage>.php` (générée)
- Test : `tests/Entity/NodeTypeCopyTest.php`

**Interfaces :**
- Produit :
  - `NodeType::getOrigin(): ?NodeType` et `setOrigin(?NodeType): self` ;
  - `getCopiedAt(): ?\DateTimeImmutable` et `setCopiedAt(?\DateTimeImmutable): self` ;
  - `getOwnerVersion(): ?TypeDiplomeVersion` et `setOwnerVersion(?TypeDiplomeVersion): self` ;
  - `isCopy(): bool`, vrai si `ownerVersion !== null`.
- Produit :
  - `NodeTypeRepository::findDescendantCopies(NodeType $form): list<NodeType>` : copies
    dont la chaîne d'`origin` atteint `$form`, ordonnées par type de diplôme puis année ;
  - `NodeTypeRepository::findCopiesOf(TypeDiplomeVersion $v): list<NodeType>`.

Mapping :

- `origin` : `ManyToOne(targetEntity: self::class)` et `JoinColumn(onDelete: 'SET NULL')`.
- `copiedAt` : `Column(type: 'datetime_immutable', nullable: true)`.
- `ownerVersion` : `ManyToOne(targetEntity: TypeDiplomeVersion::class)` et
  `JoinColumn(onDelete: 'CASCADE')`.

- [ ] **Step 1 : écrire le test qui échoue.**
  - `testCopyChainIsFoundFromTheBaseForm()` construit trois formulaires :
    - `base` (sans owner) ;
    - `copieL` (origin `base`, owner = version L) ;
    - `copieDeust` (origin `copieL`, owner = version DEUST).
  - Assertion :
    `assertSame([$copieL->getId(), $copieDeust->getId()], array_map(fn($t) => $t->getId(), $repo->findDescendantCopies($base)))`.
  - Assertion : `assertTrue($copieL->isCopy())` et `assertFalse($base->isCopy())`.
- [ ] **Step 2 : lancer le test.**
  - Commande : `… php bin/phpunit tests/Entity/NodeTypeCopyTest.php`.
  - Résultat attendu : ÉCHEC, `Call to undefined method …setOrigin()`.
- [ ] **Step 3 : implémenter.**
  - Ajouter les propriétés et accesseurs.
  - `findDescendantCopies` fait un parcours en largeur sur `origin` en mémoire, à partir
    de `findAll()`.
- [ ] **Step 4 : générer la migration.** Lancer
  `bin/console make:migration --no-interaction` puis
  `bin/console doctrine:migrations:migrate --no-interaction`.
  - Résultat attendu : la migration ajoute seulement trois colonnes à `node_type`.
  - Si elle reprend tout le schéma, dossier `migrations/` vide face à une base créée par
    `schema:create`, il faut :
    - d'abord la marquer appliquée avec `doctrine:migrations:version --add --all` ;
    - puis la régénérer.
- [ ] **Step 5 : lancer le test et la suite.** Résultat attendu : SUCCÈS.
- [ ] **Step 6 : commit.** Message : « Formulaires : origine, date de copie et version
  propriétaire sur NodeType ».

### Task 2 : `FormCopier`

**Files :**
- Create : `src/Formulaire/Copy/FormCopier.php`
- Test : `tests/Formulaire/FormCopierTest.php`

**Interfaces :**
- Consomme les éléments de la tâche 1, plus deux méthodes existantes :
  `FormResolver::fields(NodeType, bool $withHidden)` et `FormResolver::capabilities(NodeType)`.
- Produit `FormCopier::copy(NodeType $source, TypeDiplomeVersion $owner, string $suffix): NodeType`.
  - La copie est persistée mais pas enregistrée.
  - La clé suit la forme `<clé de la source sans suffixe de copie>__<suffix>`, rendue
    unique par `_2`, `_3`…
  - Le libellé est celui de la source.
- Le copieur recopie à plat :
  - les capacités résolues, dont seules les vraies sont gardées ;
  - pour chaque champ visible, ses réglages résolus : `label`, `help`, `required`, `tab`,
    `position`, et `addedAt` s'il existe ;
  - le socle : `lockedCapabilities` de toute la lignée ;
  - `validationRules` de toute la lignée ;
  - `family`, `scope`, `icon`, `position`, `kind` et `ectsTarget`.
- `parent` vaut null, `origin` = `$source`, `copiedAt` = maintenant, `ownerVersion` = `$owner`.

- [ ] **Step 1 : écrire les tests qui échouent.**
  - `testCopyHasSameFieldsSettingsSocleAndRules()` :
    - même liste `[clé => [label, required, tab, position]]` par `FormResolver::fields()`
      sur la source et sur la copie ;
    - `assertSame($src->getLockedCapabilities(), $copy->getLockedCapabilities())` ;
    - même nombre de règles.
  - `testSourceChangeDoesNotReachCopy()` :
    - après copie et flush, on change le libellé du champ `nom` dans la source avec
      `setFieldSetting` ;
    - le libellé résolu de `nom` dans la copie reste l'ancien.
  - `testCopyOfVariantIsFlat()` :
    - on copie une variante existante (fixture) ;
    - `assertNull($copy->getParent())` ;
    - les champs sont égaux à `fields($variant)`.
- [ ] **Step 2 : lancer les tests.** Résultat attendu : ÉCHEC, classe absente.
- [ ] **Step 3 : implémenter `FormCopier::copy()`.**
- [ ] **Step 4 : lancer les tests.** Résultat attendu : SUCCÈS.
- [ ] **Step 5 : commit.** Message : « Formulaires : copieur de formulaire à plat ».

### Task 3 : Copie des formulaires d'une version

**Files :**
- Modify : `src/Diplome/Spec/VersionConfig.php`. Ajouter
  `public array $elementForms = []` (`array<string, string>`, clé de type vers clé de
  formulaire), le lire et l'écrire dans `fromArray` et `toArray`.
- Create : `src/Formulaire/Copy/VersionFormsCopier.php`
- Modify : `src/Diplome/Wizard/DraftPublisher.php` et `src/Diplome/NextVersionCreator.php`
- Modify : `src/DataFixtures/TypeDiplomeFixtures.php` (appel du copieur après la création
  de chaque version)
- Modify : `src/Diplome/Wizard/CanvasStep.php` et `templates/diplome/wizard/forms.html.twig`
  (l'étape de l'assistant passe en lecture seule, voir le Step 5)
- Test : `tests/Formulaire/VersionFormsCopierTest.php` et
  `tests/Controller/DiplomeWizardCopyTest.php`

**Interfaces :**
- Consomme `FormCopier::copy()` et `CanvasResolver::forConfig()`.
- Produit `VersionFormsCopier::copyVersion(TypeDiplomeVersion $version): void`. Il fait
  cinq choses, puis enregistre :
  - il recopie le formulaire de chaque entrée non intégrée des fiches `formation` et
    `parcours` du canevas effectif ;
  - il recopie le formulaire de chaque type de niveau de `structure->levels` : la source
    est `elementForms[typeKey]` s'il existe, sinon le `NodeType` du type lui-même ;
  - le suffixe vaut `strtolower(sigle).'_'.startYear` ;
  - il écrit dans la version le canevas réécrit et `elementForms` ;
  - il ne recopie pas un formulaire qui appartient déjà à cette version (l'opération est
    idempotente).
- Ajoute `VersionConfig::elementFormFor(string $typeKey): ?string`.

- [ ] **Step 1 : écrire les tests qui échouent.**
  - `testCanvasAndElementFormsPointToOwnCopies()` :
    - toute entrée à formulaire de la version désigne un `NodeType` avec
      `getOwnerVersion() === $version` ;
    - `elementForms` a une entrée par type de niveau, chacune vers une copie de cette
      version.
  - `testRunningTwiceCopiesOnce()` : le nombre de copies de la version est stable.
  - `testNextVersionCopiesPreviousCopies()` :
    - `NextVersionCreator::create()` donne des copies distinctes ;
    - leur `origin` est la copie correspondante de la version précédente.
  - `DiplomeWizardCopyTest::testPublishedTypeOwnsItsForms()` passe par HTTP les étapes de
    l'assistant, sur le modèle de `tests/Controller/DiplomeWizard*Test.php`. Après la
    publication, chaque formulaire du canevas de la version est une copie de cette
    version.
- [ ] **Step 2 : lancer les tests.** Résultat attendu : ÉCHEC.
- [ ] **Step 3 : implémenter.**
  - Ajouter `elementForms` à `VersionConfig`.
  - Écrire `VersionFormsCopier`.
  - Appeler `copyVersion()` :
    - dans `DraftPublisher::publish()`, après le premier flush ;
    - dans `NextVersionCreator::create()`, après le flush ;
    - dans les fixtures.
- [ ] **Step 4 : lancer les tests.** Résultat attendu : SUCCÈS.
- [ ] **Step 5 : passer l'étape « Formulaires » de l'assistant en lecture seule.**
  - `CanvasStep::editable()` renvoie false quand le brouillon n'a pas de version, ce qui
    est le cas pendant la création.
  - `forms.html.twig` montre alors les entrées et les champs avec une note : « Les
    formulaires seront recopiés à la création du type ; vous les adapterez ensuite dans
    son onglet Formulaires. »
  - Test `testWizardFormsStepIsReadOnly()` :
    - aucun `form[action*="adapter"]` ;
    - la note est présente.
- [ ] **Step 6 : lancer la suite complète, puis commit.** Message : « Diplômes : chaque
  version recopie ses formulaires ».

### Task 4 : Les nœuds lisent le formulaire recopié de leur version

**Files :**
- Modify : `src/Maquette/Doc/TreeNode.php` :
  - ajouter `private ?NodeType $form = null`, `bindForm(NodeType): void` et
    `getForm(): NodeType` (`$this->form ?? $this->getType()`) ;
  - `effectiveCapabilities()` lit `getForm()->getCapabilities()` et
    `getForm()->isCapabilityLocked()`.
- Modify : `src/Maquette/Doc/MaquetteDoc.php`. Le constructeur gagne
  `public array $forms = []` (`array<string, NodeType>`, clé de type vers formulaire).
  `addNode()` et la copie de nœud (l. 371) appellent `bindForm($this->forms[$typeKey] ?? $type)`.
- Modify : `src/Maquette/Maquette.php` (`hydrateRaw`, `buildNode`). Les formulaires sont
  résolus par `TypeDiplomeResolver::configFor($formation)?->elementForms` puis
  `NodeTypeRepository::findOneByKey()`.
- Test : `tests/Maquette/NodeFormBindingTest.php`

**Interfaces :**
- Consomme `VersionConfig::$elementForms` (tâche 3).
- Produit `TreeNode::getForm(): NodeType`. Les tâches suivantes l'utilisent dans
  l'éditeur pour savoir quel formulaire suit un nœud.

- [ ] **Step 1 : écrire les tests qui échouent.**
  - `testUeCapabilitiesComeFromVersionCopy()` :
    - on retire la capacité `hours` de la copie d'UE de la version Licence ;
    - une UE d'une formation Licence : `assertFalse($ue->can('hours'))` ;
    - une UE d'une formation Master : `assertTrue($ue->can('hours'))`.
  - `testNodeWithoutElementFormsUsesItsType()` (Review Focus 1) :
    - on vide `elementForms` de la version ;
    - `assertSame($ue->getType(), $ue->getForm())` ;
    - les capacités sont inchangées.
  - `testAddedNodeIsBoundToCopy()` : `MaquetteDoc::addNode(…, 'ue')` lie la copie de la
    version.
- [ ] **Step 2 : lancer les tests.** Résultat attendu : ÉCHEC.
- [ ] **Step 3 : implémenter.**
- [ ] **Step 4 : lancer les tests puis la suite complète.** Les exports MCCC, l'offre et la
  complétude passent sans modification, car les clés de type sont inchangées.
- [ ] **Step 5 : commit.** Message : « Maquette : capacités des nœuds lues dans le
  formulaire de leur version ».

### Task 5 : Socle figé et tag « ajouté » dans une copie

**Files :**
- Modify : `src/Controller/NodeTypeController.php`. Ajouter
  `private function assertNotSocle(NodeType $form, FieldDef $field, string $action): ?Response`.
  Elle s'applique quand `$form->isCopy()` et que le champ est dans
  `lockedCapabilities` :
  - `fieldRemove` et `fieldVisibility` (masquage) refusent ;
  - `fieldEdit` refuse `required=0` ;
  - `fieldLock` refuse toujours sur une copie.
  - Le flash vaut : « « %s » fait partie du socle : il ne peut pas être retiré, masqué ni
    rendu facultatif. »
- Modify : `fieldAdd` et `separatorAdd`. Sur une copie, ils posent
  `setFieldSetting($key, ['addedAt' => (new \DateTimeImmutable())->format('Y-m-d')])`.
- Modify : `src/Formulaire/FormResolver.php`. L'origine `ResolvedField::ADDED` est posée
  quand `addedAt` est présent dans les réglages (en plus de la règle actuelle tant que
  `parent` existe).
- Create : `src/Formulaire/Copy/MissingOriginFields.php`, avec
  `missing(NodeType $copy): list<ResolvedField>`. Il renvoie les champs visibles de
  `origin` dont la clé n'est pas une capacité vraie de la copie, ou `[]` si `origin` est
  null.
- Route : `POST /administration/node-types/{id}/champs-du-modele/{key}`, nom
  `node_type_origin_field_add`. Elle ajoute le champ de l'origine à la copie, avec ses
  réglages résolus, `addedAt` et le verrou s'il est dans le socle de l'origine.
- Modify : `templates/node_type/edit.html.twig`, dans la colonne de configuration :
  - section « Champs du modèle absents » quand `missing` n'est pas vide ;
  - cadenas masqué quand `nodeType.copy`.
- Test : `tests/Controller/FormCopySocleTest.php`

**Interfaces :**
- Consomme `isCopy()` (tâche 1) et une copie obtenue par `VersionFormsCopier` (tâche 3).
- Produit `MissingOriginFields::missing()` et la route `node_type_origin_field_add`
  (tâche 6).

- [ ] **Step 1 : écrire les tests qui échouent.**
  - `testSocleFieldCannotBeRemovedHiddenOrMadeOptionalInCopy()` :
    - trois POST sur `nom`, `required=0`, et masquage, depuis une copie de fiche
      formation ;
    - après chacun, le champ est toujours visible et obligatoire ;
    - un flash `warning` contient « fait partie du socle ».
  - `testLockToggleRefusedAndAbsentInCopy()` :
    - aucun `form[action$="/verrou"]` dans la page d'édition de la copie ;
    - un POST sur la route ne change pas `lockedCapabilities`.
  - `testFieldAddedInCopyIsTaggedAdded()` : après `fieldAdd` sur la copie, le champ a
    l'origine `added` et la page affiche le tag `ajouté`.
  - `testMissingOriginFieldCanBeAddedLater()` :
    - on retire un champ hors socle de la copie, puis on l'ajoute par
      `node_type_origin_field_add` ;
    - le champ est de nouveau présent, avec `addedAt`.
  - `testCopyWithDeletedOriginStillEditable()` (Review Focus 4) :
    - `origin` mis à null ;
    - la page d'édition répond 200 ;
    - pas de section « Champs du modèle absents ».
- [ ] **Step 2 : lancer les tests.** Résultat attendu : ÉCHEC.
- [ ] **Step 3 : implémenter.**
- [ ] **Step 4 : lancer les tests puis la suite complète.** Résultat attendu : SUCCÈS.
- [ ] **Step 5 : commit.** Message : « Formulaires : socle figé et champs ajoutés dans une
  copie ».

### Task 6 : Proposer un champ ajouté au modèle de base

**Files :**
- Create : `src/Formulaire/Copy/FieldProposer.php`, avec deux méthodes :
  - `candidates(NodeType $base, string $key): list<NodeType>` : copies descendantes
    (`findDescendantCopies`) qui n'ont pas la capacité `$key` ;
  - `apply(NodeType $base, string $key, list<NodeType> $targets): void` : il ajoute la
    capacité, les réglages résolus du champ dans `$base`, `addedAt` et le verrou si
    `$base->isCapabilityLocked($key)`.
- Modify : `NodeTypeController::fieldAdd()`. Sur un formulaire du modèle de base qui a des
  candidats, il redirige vers `node_type_edit` avec `propose=<clé>`.
- Route : `POST /administration/node-types/{id}/champs/{key}/proposer`, nom
  `node_type_field_propose`. Elle lit `targets[]` (ids de `NodeType`) et n'accepte que des
  candidats.
- Create : `templates/node_type/_propose_modal.html.twig`. C'est une `<dialog>` ouverte
  d'office quand `propose` est présent. Elle liste les candidats « Type de diplôme ·
  année » avec des cases cochées par défaut, et les boutons « Plus tard » et « Ajouter aux
  types cochés ».
- Translations : `translations/node_type.fr.yaml`, bloc `propose.*`.
- Test : `tests/Controller/FieldProposalTest.php`

**Interfaces :**
- Consomme `findDescendantCopies` (tâche 1) et le réglage `addedAt` (tâche 5).

- [ ] **Step 1 : écrire les tests qui échouent.**
  - `testAddingFieldToBaseOpensProposalWithDescendantCopies()` :
    - après un POST `fieldAdd` sur la fiche formation de base, la redirection contient
      `propose=` ;
    - la page contient `dialog` avec une case par copie descendante (copies de copies
      comprises, Review Focus 3) ;
    - elle ne propose aucune copie d'un autre formulaire.
  - `testProposalAddsFieldOnlyToCheckedCopies()` :
    - on coche une copie sur deux ;
    - la copie cochée a le champ avec `addedAt` ;
    - l'autre ne l'a pas.
  - `testProposedSocleFieldArrivesLocked()` (Review Focus 2) :
    - on verrouille le champ sur la base, puis on le propose ;
    - `assertTrue($copy->isCapabilityLocked($key))`.
  - `testProposalRejectsNonCandidate()` : un id d'un formulaire hors candidats est ignoré.
- [ ] **Step 2 : lancer les tests.** Résultat attendu : ÉCHEC.
- [ ] **Step 3 : implémenter.**
- [ ] **Step 4 : lancer les tests puis la suite complète.** Résultat attendu : SUCCÈS.
- [ ] **Step 5 : commit.** Message : « Formulaires : proposer aux types un champ ajouté au
  modèle de base ».

### Task 7 : Retrait dans le modèle de base, avec avertissement

**Files :**
- Modify : `NodeTypeController::fieldRemove()`. Sur un formulaire du modèle de base dont
  des copies descendantes ont la capacité, sans `confirmRemove=1`, il redirige vers
  `node_type_edit` avec `retrait=<fieldId>`.
- Create : `templates/node_type/_remove_warning.html.twig`. C'est une `<dialog>` qui liste
  les types concernés, avec le texte : « Ces types de diplôme gardent ce champ. Seul le
  modèle de base change, et les prochains types créés ne l'auront pas. » Elle a les
  boutons « Annuler » et « Retirer du modèle de base » (`confirmRemove=1`).
- Test : `tests/Controller/BaseFieldRemovalTest.php`

**Interfaces :**
- Consomme `findDescendantCopies` (tâche 1).

- [ ] **Step 1 : écrire les tests qui échouent.**
  - `testRemovalAsksConfirmationListingTypes()` : la page contient le libellé de chaque
    type concerné, et le champ est encore dans la base.
  - `testConfirmedRemovalKeepsCopies()` :
    - après `confirmRemove=1`, la base n'a plus le champ ;
    - chaque copie l'a encore ;
    - la `FieldDef` existe toujours.
  - `testSavedValuesSurviveCopy()` (Review Focus 5) :
    - on écrit une valeur dans un champ de fiche formation d'une formation ;
    - on lance `VersionFormsCopier::copyVersion()` sur sa version ;
    - la page de l'entrée affiche toujours la valeur.
- [ ] **Step 2 : lancer les tests.** Résultat attendu : ÉCHEC.
- [ ] **Step 3 : implémenter.**
- [ ] **Step 4 : lancer les tests puis la suite complète.** Résultat attendu : SUCCÈS.
- [ ] **Step 5 : commit.** Message : « Formulaires : retrait du modèle de base sans effet
  sur les types ».

### Task 8 : Fin des variantes et recopie des versions existantes

**Files :**
- Create : `src/Command/RecopierFormulairesCommand.php`, avec
  `#[AsCommand('app:formulaires:recopier')]`. Pour chaque `TypeDiplomeVersion`, il appelle
  `VersionFormsCopier::copyVersion()`. Il aplatit ensuite toute variante restante :
  - ses capacités et réglages résolus sont écrits sur elle-même ;
  - `origin` = `parent` ;
  - `parent` = null.
  - Il affiche le nombre de copies et de variantes aplaties.
- Supprimer :
  - `CanvasController::adapt()`, `adaptInWizard()` et `adaptEntry()` ;
  - `NodeTypeController::variantNew()` et `variantAcknowledge()` ;
  - `src/Formulaire/VariantFactory.php` ;
  - le choix formulaire / variante de `CanvasStep::formTree()` et de `CanvasType`. Une
    entrée choisit seulement un formulaire de sa portée.
- Modify : `FormResolver`. Il n'y a plus de lignée : `lineage()` renvoie `[$form]`, et
  `newParentFields` et `acknowledgeParentFields` sont supprimés. Ensuite :
  - retirer `parent` et `knownParentFields` de `NodeType` ;
  - générer la migration ;
  - mettre à jour `NodeTypeFixtures` (aucune variante n'y est créée ; les anciennes
    variantes des fixtures deviennent des formulaires du modèle de base indépendants).
- Modify :
  - `tests/Controller/DiplomeCanvasStepTest.php` et
    `tests/FicheMatiere/FicheMatiereFormsTest.php` : supprimer les tests d'« Adapter » et
    de variante ;
  - tout test qui appelle `VariantFactory`.
- Test : `tests/Command/RecopierFormulairesCommandTest.php`

- [ ] **Step 1 : écrire les tests qui échouent.**
  - `testCommandMaterializesExistingVersions()` :
    - on vide `elementForms` d'une version et on fait pointer son canevas sur des
      formulaires du modèle de base ;
    - on lance la commande (`CommandTester`) ;
    - la version pointe sur ses propres copies.
  - `testCommandFlattensVariantKeepingFields()` : les champs résolus avant et après sont
    égaux, et `getOrigin()` vaut l'ancien parent.
  - `testAdaptRouteIsGone()` : un POST sur `/diplomes/1/versions/1/formulaires/adapter`
    renvoie 404 ou 405.
- [ ] **Step 2 : lancer les tests.** Résultat attendu : ÉCHEC.
- [ ] **Step 3 : implémenter la commande.** Lancer les tests de la commande : SUCCÈS.
- [ ] **Step 4 : supprimer les variantes.**
  - Retirer ce qui est listé.
  - Migration : `make:migration`, puis `migrate`.
  - Lancer `bin/console lint:container`, `lint:twig templates/` et
    `debug:router | grep -i variant` (sortie vide attendue).
- [ ] **Step 5 : lancer la suite complète.** Résultat attendu : SUCCÈS.
- [ ] **Step 6 : commit.** Message : « Formulaires : fin des variantes, recopie des
  versions existantes ».

### Task 9 : Éditeur unique (catégories, onglets, bandeau de configuration)

**Files :**
- Create : `src/Formulaire/FormsEditorNav.php`. Elle remplace `DiplomeFormsNav` ;
  supprimer ce dernier.
  - `forBase(): list<array{key: string, label: string, items: list<NavRow>}>` utilise le
    canevas par défaut (`CanvasDefaults`) et tous les types d'élément.
  - `forVersion(TypeDiplomeVersion|VersionConfig $config): …` utilise le canevas de la
    version et les `elementForms`.
  - Les catégories sont `formation` (« Fiche formation »), `parcours` (« Parcours ») et
    `structure` (« Structure »).
  - `NavRow` est un `array{vue: ?string, label: string, form: ?NodeType, builtin: bool, added: bool}`,
    où `added` vaut vrai si la copie n'a pas d'`origin` (formulaire créé dans le type).
- Create :
  - `templates/formulaire/_editor_layout.html.twig` : grille à trois colonnes (nav
    `14rem`, centre, bandeau `18rem`), qui se replie sous 980 px ;
  - `templates/formulaire/_editor_nav.html.twig` : catégories, formulaires et
    « + Formulaire » ;
  - `templates/formulaire/_field_config.html.twig` : bandeau de droite avec le libellé,
    le type (lecture seule si la `FieldDef` est partagée), l'aide, « Saisie obligatoire »
    et « Socle » (case active sur le modèle de base, figée sur une copie), puis « Retirer
    le champ ».
- Modify :
  - `templates/node_type/edit.html.twig` : les onglets du formulaire en haut avec
    « + Onglet », la liste des champs au centre (tags `socle`, `ajouté` et `*`), le clic
    sur un champ qui ouvre sa config à droite (Turbo frame `field-config`, nouvelle route
    GET `node_type_field_config` `/administration/node-types/{id}/champs/{fieldId}/config`) ;
  - `templates/node_type/index.html.twig` : il devient la page « Modèle de base », avec le
    layout et `forBase()`, et la vue choisie par `?vue=` comme dans l'étape diplôme ;
  - `templates/diplome/wizard/forms.html.twig` (édition d'une version) : même layout avec
    `forVersion()`.
  - Les actions « + Formulaire » réutilisent `node_type_new`. Pour une version, elles
    ajoutent l'entrée au canevas (le POST existant de `CanvasStep`), puis créent une copie
    sans origine avec `ownerVersion`.
- Create : `assets/controllers/forms_editor_controller.js`, qui sélectionne le champ
  (`aria-selected`) et charge le frame de config.
- Style : partials Twig et thème `_tailwind.css` de la v2 (mémoire « Style UI = ORéOF v2 »).
- Test : `tests/Controller/FormsEditorLayoutTest.php`

- [ ] **Step 1 : écrire les tests qui échouent.**
  - `testBaseAndVersionEditorsShareLayout()` : la page du modèle de base et l'onglet
    Formulaires d'une version contiennent toutes deux :
    - `[data-editor-nav]`, avec exactement les groupes `formation`, `parcours` et
      `structure` ;
    - `[role=tablist]` ;
    - `[data-editor-config]`.
  - `testFieldConfigFrameShowsSocleStateFrozenInCopy()` :
    - sur une copie, la config de `nom` a la case socle `disabled checked` et pas de
      bouton actif « Retirer le champ » ;
    - sur la base, la case est active.
  - `testStructureCategoryListsVersionLevelForms()` : la catégorie Structure d'une version
    Licence liste ses types de niveau, et chaque lien ouvre la copie de la version.
- [ ] **Step 2 : lancer les tests.** Résultat attendu : ÉCHEC.
- [ ] **Step 3 : implémenter les templates, le service et le contrôleur Stimulus.**
- [ ] **Step 4 : lancer les tests, la suite complète et `lint:twig templates/`.**
  Résultat attendu : SUCCÈS.
- [ ] **Step 5 : vérifier dans le navigateur** (`symfony serve -d`, port 8830). Contrôler :
  - le modèle de base ;
  - un type Licence ;
  - ajout et retrait d'un champ ;
  - la proposition ;
  - le socle refusé ;
  - le repli à 980 px et 375 px ;
  - le mode sombre.

  Remettre le viewport sur desktop et nettoyer les données de démo modifiées.
- [ ] **Step 6 : commit.** Message : « Formulaires : un seul éditeur pour le modèle de base
  et les types de diplôme ».
