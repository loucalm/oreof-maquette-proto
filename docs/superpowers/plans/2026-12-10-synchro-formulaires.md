# Synchronisation des formulaires avec leur parent — plan de mise en œuvre

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** chaque version de diplôme voit ce que son parent (modèle de base ou autre version) a changé dans ses formulaires et ses fiches, et choisit élément par élément ce qu'elle reporte.

**Architecture:** un instantané du parent est stocké à la copie (`NodeType::syncBase` pour un formulaire, `TypeDiplomeVersion::canvasSyncBase` pour les fiches). Des services de comparaison à trois états (`FormDiff`, `CanvasDiff`) produisent des `SyncItem` ; des services d'application (`FormSync`, `CanvasSync`) écrivent la sélection et avancent l'instantané. Un agrégat `VersionSync` alimente l'écran de synchro et les bandeaux.

**Tech Stack:** Symfony, Doctrine ORM + migrations, Twig, Form, PHPUnit (`DatabaseTestCase`, `WebTestCase` + `ResetsDatabase`).

**Spec:** `docs/superpowers/specs/2026-12-10-synchro-formulaires-design.md`

## Global Constraints

- Aucun lien vivant : rien ne s'applique sans POST explicite de l'écran de synchro.
- Un conflit n'est jamais tranché sans choix `here` / `parent`.
- Un champ dans le socle (`locked`) du parent ou de la copie n'est jamais retiré par la synchro.
- Schéma : migrations Doctrine (`bin/console make:migration`), jamais `doctrine:schema:update`.
- Base de dev : `var/proto.db`.
- Code dans `src/Formulaire/Sync/` ; contrôleur mince ; attributs PHP (`#[Route]`, `#[AsCommand]`) ; textes en traductions (domaine `node_type`).
- UI : style ORéOF v2 (PageHeader, `templates/_layout/_tailwind.css`).
- Fiche matière exclue ; structure et `elementForms` ajoutés exclus.
- Tests : `php bin/phpunit` ; style : `@Symfony`.

## Review Focus

- Formulaire dont l'origine a été supprimée (`origin` à null) : l'écran l'affiche « sans parent », aucun élément, pas d'erreur. → test Task 3.
- Copie créée avant cette fonctionnalité (`syncBase` null) après la commande d'initialisation : zéro changement proposé. → test Task 2.
- Parent qui retire un champ verrouillé chez l'enfant : élément affiché mais non sélectionnable, et forcer l'id en POST ne retire rien. → test Task 4.
- Deux applications successives sans changement du parent : la seconde ne propose plus rien (l'instantané a bien avancé). → test Task 4.
- Entrée de fiche ajoutée au parent dont la voisine précédente n'existe pas chez l'enfant : insérée en fin de fiche. → test Task 6.

---

### Task 1: Instantané à la copie d'un formulaire

**Files:**
- Create: `src/Formulaire/Sync/FormSnapshot.php`
- Modify: `src/Formulaire/Copy/FormCopier.php` (déplacer `snapshot()` dans `FormSnapshot`, remplir `syncBase`)
- Modify: `src/Entity/NodeType.php` (colonnes `syncBase`, `syncedAt`)
- Create: `migrations/VersionYYYYMMDDHHMMSS.php` (générée)
- Test: `tests/Formulaire/FormSnapshotTest.php`, `tests/Formulaire/FormCopierTest.php`

**Interfaces:**
- Produces:
  - `FormSnapshot::take(NodeType $form): array` — format actuel de `FormCopier::snapshot()` mais `rules` en `list<array>` (`ValidationRule::toArray()`), sérialisable JSON.
  - `FormSnapshot::flatten(array $snapshot): array<string, mixed>` — éléments : `field:<k>` ⇒ `true` ; `field:<k>:label|help|required|tab` ⇒ valeur ; `field:<k>:rank` ⇒ rang (0-based) du champ dans son onglet, trié par `position` ; `locked:<k>` ⇒ `true` ; `rule:<id>` ⇒ `toArray()` de la règle. Les éléments absents ne figurent pas.
  - `NodeType::getSyncBase(): ?array`, `setSyncBase(?array): self`, `getSyncedAt(): ?\DateTimeImmutable`, `setSyncedAt(?\DateTimeImmutable): self`.

- [ ] **Step 1: Tests**

```php
// FormSnapshotTest
public function testFlattenListsFieldsSettingsRankSocleAndRules(): void
{
    $flat = FormSnapshot::flatten([
        'capabilities' => ['a' => true, 'b' => true],
        'settings' => ['a' => ['label' => 'A', 'help' => null, 'required' => true, 'tab' => 'props', 'position' => 20],
                       'b' => ['label' => 'B', 'help' => 'h', 'required' => false, 'tab' => 'props', 'position' => 10]],
        'locked' => ['a'],
        'rules' => [['id' => 'r1', 'type' => 'x']],
    ]);
    self::assertTrue($flat['field:a']);
    self::assertSame('A', $flat['field:a:label']);
    self::assertSame(1, $flat['field:a:rank']);
    self::assertSame(0, $flat['field:b:rank']);
    self::assertTrue($flat['locked:a']);
    self::assertArrayNotHasKey('locked:b', $flat);
    self::assertSame(['id' => 'r1', 'type' => 'x'], $flat['rule:r1']);
}

// FormCopierTest (ajout)
public function testCopyStoresParentSnapshotAsSyncBase(): void
{
    $src = $this->form('param_organisation_formation');
    $copy = $this->copier()->copy($src, $this->version('L'), 'essai');
    $this->em->flush();
    self::assertSame($this->snapshotService()->take($src), $copy->getSyncBase());
    self::assertEquals($copy->getCopiedAt(), $copy->getSyncedAt());
}
```

- [ ] **Step 2:** `php bin/phpunit tests/Formulaire/FormSnapshotTest.php tests/Formulaire/FormCopierTest.php` → FAIL (classe absente).
- [ ] **Step 3:** Implémenter `FormSnapshot` (service, `flatten` statique), colonnes JSON / datetime nullable sur `NodeType`, `FormCopier` utilise `FormSnapshot::take()` et pose `syncBase` + `syncedAt`. `FormCopier::write()` relit les règles via `ValidationRule::fromArray()`. `duplicate()` ne pose pas `syncBase` (formulaire du modèle de base).
- [ ] **Step 4:** `bin/console make:migration` puis `bin/console doctrine:migrations:migrate -n` ; relancer les tests → PASS, puis `php bin/phpunit tests/Formulaire` → PASS.
- [ ] **Step 5:** Commit `Synchro formulaires : instantané du parent à la copie`.

### Task 2: Parent de version, instantané des fiches, initialisation

**Files:**
- Modify: `src/Entity/TypeDiplomeVersion.php` (`parentVersion`, `canvasSyncBase`, `canvasSyncedAt`)
- Modify: `src/Formulaire/Copy/VersionFormsCopier.php` (remplit `canvasSyncBase`)
- Modify: `src/Diplome/NextVersionCreator.php`, `src/Diplome/Wizard/DraftPublisher.php` (posent `parentVersion`)
- Create: `src/Command/InitialiserSynchroCommand.php`
- Create: migration générée
- Test: `tests/Formulaire/VersionFormsCopierTest.php`, `tests/Command/InitialiserSynchroCommandTest.php`

**Interfaces:**
- Consumes: `FormSnapshot::take()`.
- Produces:
  - `TypeDiplomeVersion::getParentVersion(): ?self` / `setParentVersion(?self): self` (ManyToOne self, `onDelete: SET NULL`) ; null = modèle de base.
  - `getCanvasSyncBase(): ?array` / `setCanvasSyncBase(?array): self` — `array<fiche, list<array>>` pour `CanvasSpec::FORMATION_FICHES`, chaque entrée = `CanvasEntry::toArray()` du **parent** (clé `form` = clé du formulaire du parent).
  - `VersionFormsCopier::parentCanvas(TypeDiplomeVersion $version): CanvasSpec` — canevas du parent (`CanvasResolver::forConfig($parent?->config())`, `forConfig(null)` = modèle de base).
  - Commande `app:formulaires:init-synchro` : pour chaque copie sans `syncBase` ayant une origine, `syncBase = take(origin)` ; pour chaque version sans `canvasSyncBase`, déduit `parentVersion` (version propriétaire de l'origine de ses copies, sinon null) et `canvasSyncBase = parentCanvas`. Idempotente.

- [ ] **Step 1: Tests** — `VersionFormsCopierTest::testCopyVersionStoresParentCanvasAsSyncBase` (version recopiée du modèle de base : `canvasSyncBase[formation]` = entrées du canevas de base, `form` = clés du modèle de base) ; `testNextVersionHasPreviousAsParent` (via `NextVersionCreator::create`, `parentVersion` = version précédente) ; `InitialiserSynchroCommandTest::testCommandFillsMissingBases` (vider `syncBase`/`canvasSyncBase`, lancer la commande via `CommandTester` : chaque copie a `syncBase === FormSnapshot::take(origin)`, chaque version a son `parentVersion` déduit et un `canvasSyncBase` ; seconde exécution ne change rien). Le test « aucun changement proposé après init » s'ajoute à la Task 6.
- [ ] **Step 2:** lancer → FAIL.
- [ ] **Step 3:** implémenter ; `DraftPublisher` pose `parentVersion = $base`.
- [ ] **Step 4:** migration + tests → PASS.
- [ ] **Step 5:** lancer `bin/console app:formulaires:init-synchro` sur `var/proto.db` ; commit `Synchro formulaires : parent de version et instantané des fiches`.

### Task 3: Comparaison d'un formulaire (`FormDiff`)

**Files:**
- Create: `src/Formulaire/Sync/SyncStatus.php`, `src/Formulaire/Sync/SyncItem.php`, `src/Formulaire/Sync/FormDiff.php`
- Test: `tests/Formulaire/Sync/FormDiffTest.php`

**Interfaces:**
- Produces:
  - `enum SyncStatus: string { Upstream = 'upstream'; Conflict = 'conflict'; Local = 'local'; }`
  - `final readonly class SyncItem(string $id, SyncStatus $status, string $group, string $label, mixed $parent, mixed $base, mixed $here, bool $selectable)` — `group` = clé d'onglet (onglet côté parent, sinon côté copie) ou `regles` pour `locked:*`/`rule:*` ; `label` = libellé du champ (parent sinon copie) ; `parent`/`here` = `null` si absent.
  - `FormDiff::diff(NodeType $copy): list<SyncItem>` — `[]` si pas d'origine ou `syncBase` null. Pour chaque id de `P ∪ B ∪ C` (aplatis) : `P==B && C==B` ignoré ; `P!=B && C==B` Upstream ; `P!=B && C!=B && C!=P` Conflict ; `P!=B && C==P` ignoré (aligné) ; `P==B && C!=B` Local. Les sous-éléments `field:<k>:*` d'un champ dont la présence est elle-même un item ne sont pas émis séparément.
  - `selectable = false` pour un Upstream qui retire `field:<k>` alors que `locked:<k>` est dans C.
  - `FormDiff::aligned(NodeType $copy): list<string>` — ids `P!=B && C==P`.

- [ ] **Step 1: Tests** (`DatabaseTestCase`, copie de `param_organisation_formation` pour `L`, puis modifier origine et/ou copie) :
  - `testNoChangeGivesNothing` → `[]`
  - `testLabelChangedInParentIsUpstream` → un item `field:<k>:label`, Upstream, `parent` = nouveau, `here` = ancien
  - `testFieldAddedToParentIsOneUpstreamItem` → seul `field:<new>` émis
  - `testSameSettingChangedBothSidesIsConflict` → `required` modifié des deux côtés, valeurs différentes → Conflict
  - `testChangedOnlyInCopyIsLocal`
  - `testSameChangeBothSidesIsAlignedNotListed` → absent de `diff`, présent dans `aligned`
  - `testRemovalOfLockedFieldIsNotSelectable`
  - `testCopyWithoutOriginGivesNothing` (origine supprimée)
  - `testReorderInParentIsRankUpstream`
- [ ] **Step 2:** lancer → FAIL.
- [ ] **Step 3:** implémenter.
- [ ] **Step 4:** `php bin/phpunit tests/Formulaire/Sync/FormDiffTest.php` → PASS.
- [ ] **Step 5:** Commit `Synchro formulaires : comparaison à trois états`.

### Task 4: Application à un formulaire (`FormSync`)

**Files:**
- Create: `src/Formulaire/Sync/FormSync.php`
- Test: `tests/Formulaire/Sync/FormSyncTest.php`

**Interfaces:**
- Consumes: `FormDiff`, `FormSnapshot`, `FieldGrafter::graft()`.
- Produces: `FormSync::apply(NodeType $copy, list<string> $selected, array<string, 'here'|'parent'> $resolutions): bool` — `true` si la copie a changé. Pas de flush (l'appelant flush, en transaction).
  - Upstream sélectionné et `selectable` → écrit P dans la copie : `field:<k>` ajout = `FieldGrafter::graft` avec réglages de P ; retrait = capacité à false + réglage supprimé ; `field:<k>:<s>` → `setFieldSetting` (`rank` → `position` de P) ; `locked:<k>` → ajout/retrait du socle ; `rule:<id>` → `addValidationRule` / `removeValidationRule`. Puis B[id] = P[id].
  - Conflict : résolution `parent` → comme Upstream ; `here` → copie intacte ; dans les deux cas B[id] = P[id]. Conflit sans résolution → ignoré (reste proposé).
  - Ids de `FormDiff::aligned()` → B[id] = P[id] à chaque appel.
  - Non sélectionné / Local → rien.
  - B mis à jour est réécrit dans `syncBase` (reconstruit au format `take()`), `syncedAt = now`, `markModified()` si la copie a changé.

- [ ] **Step 1: Tests**
  - `testApplyingUpstreamLabelUpdatesCopyAndBase` → libellé copie = P, puis `FormDiff::diff()` = `[]`
  - `testUnselectedItemStaysProposed`
  - `testConflictKeepHereLeavesCopyAndIsNotProposedAgain`
  - `testConflictTakeParentWritesParentValue`
  - `testConflictWithoutResolutionStaysConflict`
  - `testForcedRemovalOfLockedFieldIsIgnored` → id forcé dans `$selected`, champ toujours actif
  - `testSecondApplyWithoutParentChangeProposesNothing`
  - `testCascadeTwoLevels` → L copie le modèle de base, LP copie L ; changer le libellé dans le modèle de base ; `diff(LP)` = `[]` ; `apply(L)` ; `diff(LP)` contient l'Upstream.
- [ ] **Step 2:** lancer → FAIL.
- [ ] **Step 3:** implémenter.
- [ ] **Step 4:** tests → PASS.
- [ ] **Step 5:** Commit `Synchro formulaires : application de la sélection`.

### Task 5: Comparaison des fiches (`CanvasDiff`)

**Files:**
- Create: `src/Formulaire/Sync/CanvasDiff.php`
- Test: `tests/Formulaire/Sync/CanvasDiffTest.php`

**Interfaces:**
- Consumes: `SyncItem`, `SyncStatus`, `VersionFormsCopier::parentCanvas()`, `CanvasResolver::forConfig()`.
- Produces: `CanvasDiff::diff(TypeDiplomeVersion $version): list<SyncItem>` et `aligned(TypeDiplomeVersion): list<string>` — même règle à trois états, sur, par fiche de `FORMATION_FICHES` : `entry:<fiche>:<clé>` (présence), `entry:<fiche>:<clé>:label|hidden`, `order:<fiche>` (liste des clés d'entrées présentes à la fois dans P et C, dans l'ordre de chacun ; B réduit aux mêmes clés). `group` = fiche. `[]` si `canvasSyncBase` null.

- [ ] **Step 1: Tests** — `testFormAddedToParentFicheIsUpstream` (« + Nouveau » dans le modèle de base via `NewFormCreator::create('formation', null)`), `testEntryHiddenInParentIsUpstream`, `testOrderChangedInParentIsOneItem`, `testOrderChangedBothSidesIsConflict`, `testEntryAddedOnlyInVersionIsLocal`.
- [ ] **Step 2:** FAIL. **Step 3:** implémenter. **Step 4:** PASS.
- [ ] **Step 5:** Commit `Synchro fiches : comparaison`.

### Task 6: Application aux fiches (`CanvasSync`)

**Files:**
- Create: `src/Formulaire/Sync/CanvasSync.php`
- Test: `tests/Formulaire/Sync/CanvasSyncTest.php`, `tests/Command/InitialiserSynchroCommandTest.php` (doit passer ici)

**Interfaces:**
- Consumes: `CanvasDiff`, `FormCopier::copy()`.
- Produces: `CanvasSync::apply(TypeDiplomeVersion $version, list<string> $selected, array<string, 'here'|'parent'> $resolutions): bool` — mêmes règles que `FormSync` ; pas de flush.
  - Entrée ajoutée : formulaire du parent recopié (`FormCopier::copy($form, $version, <suffixe de la version>)` ; même suffixe que `VersionFormsCopier`, l'extraire en `VersionFormsCopier::suffix(TypeDiplomeVersion): string`), entrée insérée juste après la voisine précédente dans P si elle existe dans C, sinon en fin de fiche ; écran intégré ajouté tel quel.
  - Entrée retirée : retirée du canevas de la version ; copie non supprimée.
  - `order:<fiche>` : entrées communes réordonnées selon P, entrées propres à C replacées après leur voisine précédente d'origine.
  - Écrit `VersionConfig` (canevas), `canvasSyncBase`, `canvasSyncedAt`.

- [ ] **Step 1: Tests** — `testAddedFormIsCopiedAndInsertedAfterPrevious`, `testAddedFormWithoutPreviousGoesLast`, `testRemovedEntryLeavesCopyInDatabase`, `testOrderAppliedKeepsOwnEntries`, `testCascadeNewFormReachesGrandChildAfterChildApplies` ; dans `InitialiserSynchroCommandTest`, `testExistingCopiesStartUpToDate` (vider les instantanés, lancer la commande : `FormDiff::diff()` = `[]` pour toutes les copies et `CanvasDiff::diff()` = `[]` pour toutes les versions).
- [ ] **Step 2:** FAIL. **Step 3:** implémenter. **Step 4:** PASS, y compris `InitialiserSynchroCommandTest`.
- [ ] **Step 5:** Commit `Synchro fiches : application`.

### Task 7: Écran « Synchroniser avec le parent »

**Files:**
- Create: `src/Formulaire/Sync/VersionSync.php`
- Create: `src/Form/Sync/SyncSelectionType.php`
- Create: `src/Controller/FormSyncController.php`
- Create: `templates/form_sync/version.html.twig`
- Modify: `templates/diplome/edit.html.twig` (badge + lien dans l'étape `formulaires`)
- Modify: `translations/node_type.fr.yaml`
- Test: `tests/Controller/FormSyncPageTest.php`

**Interfaces:**
- Consumes: `FormDiff`, `FormSync`, `CanvasDiff`, `CanvasSync`.
- Produces:
  - `VersionSync::forms(TypeDiplomeVersion $v): list<NodeType>` (copies désignées par le canevas et `elementForms`, sans doublon) ;
  - `VersionSync::items(TypeDiplomeVersion $v): array{fiches: list<SyncItem>, forms: array<string, list<SyncItem>>}` (clé = clé du formulaire) ;
  - `VersionSync::pendingCount(TypeDiplomeVersion $v): int` (Upstream + Conflict) ;
  - `VersionSync::children(TypeDiplomeVersion $v): list<TypeDiplomeVersion>` ;
  - `VersionSync::apply(TypeDiplomeVersion $v, list<string> $selected, array<string, string> $resolutions): void` — ids préfixés `fiches|` ou `<cléFormulaire>|`, une transaction (`EntityManager::wrapInTransaction`).
  - Route `diplome_forms_sync` : `GET|POST /diplomes/{id}/versions/{versionId}/formulaires/synchro`.
- Écran conforme au croquis de la spec : en-tête parent (« Modèle de base » ou « Type — année ») + date `syncedAt` + enfants ; section Fiches ; puis un bloc par formulaire → onglets (case « tout l'onglet », côté client) → items ; conflit = deux radios `here`/`parent` ; « Changé ici seulement » repliable sans case ; formulaire sans parent : « sans parent ». Avertissement si des formations utilisent la version (réutiliser `App\Formulaire\FormUsage::formationsConcerned(NodeType)` sur chaque formulaire touché). Après POST : flash récapitulatif (nombre d'éléments appliqués) et redirection sur l'écran.

- [ ] **Step 1: Tests** — `testPageShowsParentAndUpstreamItems` (changer un libellé du modèle de base, GET → libellé du parent + case), `testPostingSelectionAppliesAndRedirects` (POST avec l'id → libellé de la copie changé, item disparu), `testBadgeOnFormsStepShowsPendingCount`, `testConflictWithoutChoiceIsNotApplied`.
- [ ] **Step 2:** FAIL. **Step 3:** implémenter. **Step 4:** PASS ; `bin/console lint:twig templates/form_sync` OK.
- [ ] **Step 5:** vérifier dans le navigateur sur `http://localhost:8830` ; commit `Synchro : écran de synchronisation avec le parent`.

### Task 8: Bandeaux côté parent, fin de la modale de proposition

**Files:**
- Modify: `src/Controller/NodeTypeController.php` (retirer `FieldProposer`, `MissingOriginFields`, route `node_type_field_propose`, redirection `propose`)
- Modify: `templates/node_type/edit.html.twig`, `templates/node_type/index.html.twig` ; delete `templates/node_type/_propose_modal.html.twig`
- Delete: `src/Formulaire/Copy/FieldProposer.php`, `src/Formulaire/Copy/MissingOriginFields.php`, `tests/Controller/FieldProposalTest.php`
- Modify: `templates/diplome/edit.html.twig` (bandeau enfants)
- Modify: `docs/integration-v2.md`
- Test: `tests/Controller/SyncBannerTest.php`

**Interfaces:**
- Consumes: `VersionSync::pendingCount()`, `VersionSync::children()`.
- Produces: `VersionSync::pendingChildren(?TypeDiplomeVersion $parent): list<array{version: TypeDiplomeVersion, count: int}>` — `null` = enfants directs du modèle de base (`parentVersion` null) ; seulement `count > 0`.

- [ ] **Step 1: Tests** — `testBaseIndexShowsVersionsWithPendingChanges` (libellé changé dans le modèle de base → bandeau `/node-types` avec la Licence et un lien vers `diplome_forms_sync`), `testParentVersionShowsPendingChildren`, `testAddingFieldToBaseNoLongerRedirectsToProposal`.
- [ ] **Step 2:** FAIL. **Step 3:** implémenter ; vérifier `grep -rn "FieldProposer\|MissingOriginFields\|_propose_modal" src templates tests` → rien.
- [ ] **Step 4:** `php bin/phpunit` (suite complète) → PASS ; `bin/console lint:container` OK.
- [ ] **Step 5:** mettre à jour `docs/integration-v2.md` (section synchro : colonnes, commande d'init) ; commit `Synchro : bandeaux côté parent, fin de la modale de proposition`.
