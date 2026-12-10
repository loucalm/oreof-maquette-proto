# Écarts avec le parent Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Montrer partout ce qui manque à un diplôme par rapport à son parent (les « écarts »), du plus récent au plus ancien, et permettre de les reprendre par sélection.

**Architecture:** Deux services d'état, sans historique : `FormGaps` (champs d'un formulaire copié) et `CanvasGaps` (entrées des fiches d'une version). Ils comparent l'état actuel du parent et de l'enfant, retirent ce que la synchro liste déjà « à examiner », et savent corriger une sélection. `VersionSync` les agrège pour les compteurs ; écran de synchro, éditeur, bandeau et liste « Parent de » les affichent.

**Tech Stack:** Symfony 7, Doctrine ORM (SQLite), Twig, Stimulus (`sync-tab` existant), PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-10-ecarts-parent-design.md`

## Global Constraints

- Écart = champ actif du parent absent de l'enfant ; champ obligatoire du parent facultatif chez l'enfant ; entrée d'une fiche du parent absente du canevas de l'enfant. Rien d'autre.
- Libellé, aide, onglet, rang différents et ajouts de l'enfant ne sont jamais comptés.
- Un écart déjà présent dans `FormDiff::diff` / `CanvasDiff::diff` avec le statut `Upstream` ou `Conflict` n'est pas répété.
- Tri : date d'ajout chez le parent décroissante ; sans date, après les datés, dans l'ordre du formulaire / du canevas parent.
- Textes nouveaux dans le domaine `sync` (`translations/sync.fr.yaml`). `templates/node_type/edit.html.twig`, `translations/node_type.fr.yaml`, `templates/mcctype/edit.html.twig`… portent des modifications non commitées de l'utilisateur : ne commiter que ses propres hunks (blob staging depuis `HEAD`, un seul `update-index` par fichier qui cumule tous les hunks).
- Tests lancés via `/private/tmp/claude-501/s/931749087151/scratchpad/t.sh` (chemin non ASCII).
- Toute écriture sur un formulaire copié passe par la garde d'impact existante (`confirmImpact`).

## Review Focus

- Formulaire copié dont l'origine a été supprimée : aucun écart, aucune erreur.
- Champ verrouillé (socle) absent chez l'enfant : écart listé, reprise le remet verrouillé (comme `MissingOriginFields::add`).
- Version sans parent ni `canvasSyncBase` (pas encore initialisée) : `CanvasGaps` renvoie `[]`.
- Champ du parent ajouté puis retiré chez l'enfant après une synchro : écart (c'est le bug d'origine, BUT / champ « test »).
- Sélection forgée (clé inconnue ou plus en écart) : ignorée, rien n'est écrit.

---

### Task 1: Date d'ajout sur les formulaires du modèle de base

**Files:**
- Modify: `src/Controller/NodeTypeController.php` (`fieldAdd`, et l'action qui réactive un champ du catalogue via `setCapability`)
- Test: `tests/Controller/FormSyncPageTest.php` (ou un nouveau `tests/Controller/FieldSinceTest.php`)

**Interfaces:**
- Produces: réglage `since` (`Y-m-d`, via `FieldGrafter::today()`) dans `NodeType::getFieldSettings()[key]` d'un formulaire **non copié**. `addedAt` reste réservé aux copies (il déclenche le tag « ajouté » dans `FormResolver`).

- [ ] **Step 1: Test** `testFieldAddedToBaseFormRecordsSince` : POST `/administration/node-types/{base}/champs` (`label=Nouveau`, `confirmImpact=1`) sur `param_organisation_formation` ; assert `getFieldSettings()['nouveau']['since'] === date('Y-m-d')` et que le champ résolu n'a pas l'origine `ResolvedField::ADDED`.
- [ ] **Step 2: Run** → FAIL (`since` absent).
- [ ] **Step 3:** dans `fieldAdd`, branche non-copie : `setFieldSetting($key, ['since' => FieldGrafter::today()])` (fusion, sans écraser `tab`/`position`). Idem quand un champ est réactivé sur un formulaire non copié.
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `Formulaires type : date d'ajout des champs`.

### Task 2: `FormGaps` — écarts de champs d'un formulaire copié

**Files:**
- Create: `src/Formulaire/Sync/Gap.php`, `src/Formulaire/Sync/FormGaps.php`
- Test: `tests/Formulaire/Sync/FormGapsTest.php` (style de `FormDiffTest` : `base()`, `copyFor()`, `absentKey()`)

**Interfaces:**
- Produces:
  - `final readonly class Gap(string $kind, string $key, string $label, ?string $group, ?string $date)` ; `$kind` ∈ `Gap::MISSING`, `Gap::REQUIRED`, `Gap::ENTRY` ; `$group` = onglet (champ) ou fiche (entrée) ; `id(): string` = `"$kind:$key"` (pour une entrée : `"entry:$fiche:$key"`).
  - `FormGaps::gaps(NodeType $copy): list<Gap>`
  - `FormGaps::fix(NodeType $copy, list<string> $ids): int` (nombre corrigé, sans flush)
- Consumes: `FormResolver::fields()`, `MissingOriginFields::add()`, `FormDiff::diff()`.

Règles :
- origine nulle ou formulaire non copié → `[]`.
- `MISSING` : champ résolu du parent (hors `separator`) non actif chez l'enfant, sauf si `field:<k>` est `Upstream`/`Conflict` dans `FormDiff::diff`.
- `REQUIRED` : champ présent des deux côtés, `required` chez le parent et pas chez l'enfant, sauf si `field:<k>:required` est en attente.
- date = réglage parent `since` ?? `addedAt` ; tri stable : datés décroissants puis non datés dans l'ordre de `fields($origin)`.
- `fix` : ids inconnus ou plus en écart ignorés ; `MISSING` → `MissingOriginFields::add` ; `REQUIRED` → `setFieldSetting($k, ['required' => true])`. Appelle `markModified()` si quelque chose change (comme `FormSync::apply`).

- [ ] **Step 1: Tests**
  - `testFieldRemovedInCopyLongAgoIsAGap` : retirer un champ de la copie puis `FormSync`/init de base au même état → `gaps()` contient `missing:<k>`.
  - `testFieldAddedOnlyInCopyIsNotAGap` : champ en plus dans la copie → `[]`.
  - `testRelabelledFieldIsNotAGap` : libellé changé chez l'enfant → `[]`.
  - `testRequiredLoosenedIsAGap` : parent `required`, copie `required=false` → `required:<k>`.
  - `testPendingUpstreamAdditionIsNotRepeated` : champ ajouté au parent après la base → absent de `gaps()` (il est dans `FormDiff::diff`).
  - `testGapsSortedMostRecentFirst` : deux champs parent `since` `2026-01-01` et `2026-06-01`, un sans date → ordre `06`, `01`, non daté.
  - `testFixAddsMissingAndRequiresLoosenedIgnoresForged` : `fix([missing:a, required:b, missing:inconnu])` → 2, `a` actif, `b` obligatoire.
  - `testCopyWithoutOriginHasNoGap`.
- [ ] **Step 2: Run** → FAIL (classe absente).
- [ ] **Step 3: Implémenter** `Gap` et `FormGaps`.
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `Synchro : écarts de champs avec le parent`.

### Task 3: `CanvasGaps` — entrées de fiches manquantes

**Files:**
- Create: `src/Formulaire/Sync/CanvasGaps.php`
- Test: `tests/Formulaire/Sync/CanvasGapsTest.php` (style de `CanvasSyncTest`)

**Interfaces:**
- Produces: `CanvasGaps::gaps(TypeDiplomeVersion $v): list<Gap>` (kind `ENTRY`, key = clé d'entrée, group = fiche, label = `CanvasResolver::label`), `CanvasGaps::fix(TypeDiplomeVersion $v, list<string> $ids): int`.
- Consumes: `CanvasDiff::states()` / `diff()`, `CanvasSync::apply()`.

Règles : `states()` nul → `[]` ; écart = clé d'entrée du canevas parent absente du canevas enfant, sauf si `entry:<fiche>:<key>` est `Upstream`/`Conflict`. Date = date de création du formulaire de l'entrée si disponible, sinon non datée (ordre du canevas parent). `fix` réutilise la logique d'insertion de `CanvasSync` (copie du formulaire, placement après le voisin précédent) ; si `CanvasSync::apply` n'accepte que des ids présents dans `diff()`, extraire sa méthode d'insertion en méthode publique `addEntry(TypeDiplomeVersion, string $fiche, CanvasEntry $parentEntry): void` et l'appeler des deux côtés.

- [ ] **Step 1: Tests** `testEntryRemovedFromChildIsAGap`, `testEntryOnlyInChildIsNotAGap`, `testPendingParentEntryIsNotRepeated`, `testFixAddsEntryWithItsCopiedForm`, `testVersionWithoutSyncBaseHasNoGap`.
- [ ] **Step 2: Run** → FAIL.
- [ ] **Step 3: Implémenter.**
- [ ] **Step 4: Run** → PASS, plus `tests/Formulaire/Sync` entier.
- [ ] **Step 5: Commit** `Synchro : entrées de fiches manquantes`.

### Task 4: Compteurs et fonctions Twig

**Files:**
- Modify: `src/Formulaire/Sync/VersionSync.php`, `src/Twig/SyncExtension.php`
- Test: `tests/Formulaire/Sync/VersionSyncTest.php` (ou le test existant le plus proche)

**Interfaces:**
- Produces:
  - `VersionSync::gaps(TypeDiplomeVersion $v): array{fiches: list<Gap>, forms: array<string, list<Gap>>}` (clé = clé du formulaire copié)
  - `VersionSync::gapCount(TypeDiplomeVersion $v): int`, `VersionSync::formGapCount(NodeType $form): int`
  - `VersionSync::fixGaps(TypeDiplomeVersion $v, list<string> $ids): int` — ids préfixés comme l'écran de synchro (`fiches|entry:…`, `<formKey>|missing:…`), dans une transaction, flush inclus.
  - `descendants()` : la clé `own` devient `gaps` (= `formGapCount`).
  - Twig : `sync_gaps(version)`, `sync_form_gaps(nodeType)` ; **supprimer** `sync_form_own` et `VersionSync::formOwnCount`.
- [ ] **Step 1: Test** `testGapCountsAggregateFormsAndFiches` + `testFixGapsRoutesPrefixedIds`.
- [ ] **Step 2: Run** → FAIL. **Step 3: Implémenter.** **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `Synchro : compteurs d'écarts`.

### Task 5: Écran de synchro — bloc « Écarts avec le parent »

**Files:**
- Modify: `src/Controller/FormSyncController.php`, `templates/form_sync/version.html.twig`, `translations/sync.fr.yaml`
- Test: `tests/Controller/FormSyncPageTest.php`

**Interfaces:**
- Produces: route `diplome_forms_gaps_apply` POST `/diplomes/{id}/versions/{versionId}/formulaires/ecarts` (CSRF et garde d'impact identiques à `diplome_forms_sync_apply`), champ `gaps[]`.
- Affichage par section (fiches, puis chaque formulaire) : `<fieldset data-sync-gaps data-controller="sync-tab">`, titre `gaps.title` « Écarts avec le parent (%count%) », case « Tout sélectionner », lignes `<li data-gap="{{ id }}">` (libellé, onglet/fiche, `kind` traduit : « absent », « facultatif ici », « absent de la fiche »), date « ajouté au parent le … » ; les 10 premières visibles, le reste dans `<details>` « Voir les %count% autres » ; bouton « Reprendre la sélection ».
- En-tête de section : « à jour · N écarts » remplace « N différences propres au diplôme » (supprimer la clé `own_differences`).
- Les items `Local` de `FormDiff` restent visibles dans un bloc replié `gaps.adaptations` « Adaptations du diplôme (%count%) », sans case.
- [ ] **Step 1: Tests** : `testGapsBlockListsFieldRemovedInCopy` (remplace `testFieldRemovedOnlyInCopyIsShownAsOwnDifference`), `testApplyingGapsAddsFieldBack`, `testGapsApplyRefusedWithoutImpactConfirmation`, `testMoreThanTenGapsFoldTheRest`.
- [ ] **Step 2: Run** → FAIL. **Step 3: Implémenter.** **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `Synchro : bloc des écarts avec le parent`.

### Task 6: Éditeur, bandeau, liste « Parent de », badge

**Files:**
- Modify: `templates/node_type/edit.html.twig` (bloc `data-missing-origin-fields`, lien `data-sync-form-link`, liste `data-form-descendants`), `src/Controller/NodeTypeController.php` (`originFieldsAdd` passe par `FormGaps::fix` avec ids `missing:`/`required:` ; `missingOriginFields` → `FormGaps::gaps`), `templates/diplome/edit.html.twig` (badge `data-sync-pending`), `translations/sync.fr.yaml`
- Test: `tests/Controller/FormCopySocleTest.php`, `tests/Controller/SyncBannerTest.php`

**Interfaces:**
- Consumes: `FormGaps::gaps/fix`, `sync_form_gaps`, `sync_gaps`, `descendants()[*].gaps`.
- Éditeur : titre « Écarts avec « %origin% » (parent) », cases `keys[]` = `Gap::id()`, lignes « facultatif ici » incluses. Garder la route unitaire `node_type_origin_field_add` (tests existants).
- Bandeau et « Parent de » : « · N écarts avec le parent » quand N > 0.
- Badge diplôme : affiché si changements à examiner **ou** écarts ; texte `gaps.badge`.
- [ ] **Step 1: Tests** : adapter `testSeveralMissingOriginFieldsAreAddedAtOnce` aux ids `missing:<k>` ; `testLoosenedRequiredFieldCanBeMadeRequiredAgain` ; `testCopyBannerShowsGapCount` ; `testDescendantsListShowsGapCount`.
- [ ] **Step 2: Run** → FAIL. **Step 3: Implémenter.** **Step 4: Run** → PASS + suite complète.
- [ ] **Step 5: Vérif navigateur** sur `http://localhost:8830` : BUT 2026-2027, formulaire « Organisation et localisation » → 1 écart « test » partout ; ne rien enregistrer dans la base de dev.
- [ ] **Step 6: Commit** (blob staging pour les fichiers sales) `Synchro : écarts visibles dans l'éditeur et les listes`.
