# Synchronisation des formulaires avec leur parent (logique « fork »)

Date : 2026-12-10 — statut : design validé en conversation, à relire.

## Intention

Les formulaires du modèle de base (`/node-types`) sont le « main ». Chaque version de type de diplôme
en possède des copies (une « branche ») qu'elle adapte librement. Aujourd'hui, une fois la copie faite,
seul un **champ ajouté** au modèle peut lui être proposé (`FieldProposer`, `MissingOriginFields`) :
libellés, aides, obligatoire, onglet, ordre, retraits, socle et règles ne remontent jamais.

On veut, comme un fork GitHub : quand le parent évolue, voir **ce qui diffère**, et **choisir** champ par
champ ou onglet par onglet ce qu'on reporte dans le diplôme — sans jamais écraser une adaptation propre au
diplôme sans le dire. On veut aussi qu'un diplôme créé à partir d'un autre diplôme ait celui-ci pour parent.

## Objectifs

- Chaque formulaire copié connaît son parent (déjà : `NodeType::origin`) **et l'état du parent au moment
  de la copie ou de la dernière synchro** (nouveau : l'instantané, équivalent du merge-base git).
- Comparaison à trois états par réglage : parent actuel / instantané / copie actuelle.
- Un écran par version de diplôme qui montre le parent, les écarts, les conflits, et applique la sélection.
- Cascade : le parent d'une copie est sa source directe (modèle de base **ou** copie d'une autre version).
  Une mise à jour du main descend étage par étage : la branche intermédiaire l'applique, puis ses enfants
  la voient comme un changement de leur propre parent.
- Côté main, savoir quels diplômes ont des changements à recevoir.

## Non-objectifs

- Pas de lien vivant : rien ne s'applique sans action explicite dans l'écran (décision du 2026-12-01,
  conservée).
- Pas d'envoi en masse depuis le main : le choix se fait diplôme par diplôme.
- Pas d'historique daté des modifications (pas de « journal de commits ») dans cette version.
- Pas de synchro de la structure ni des formulaires d'éléments ajoutés (`elementForms`) : un niveau de
  structure reste une décision du diplôme. Le contenu des formulaires d'éléments déjà appariés, lui, se
  synchronise.
- La fiche matière, unique, n'est pas concernée.
- Pas de « pousser vers le parent » (pull request inverse).

## Anti-objectifs

- Un écart propre au diplôme présenté comme « à mettre à jour » à chaque visite (bruit qui pousse à tout
  écraser) : c'est ce que l'instantané évite.
- Un conflit appliqué en silence : un réglage changé des deux côtés n'est jamais tranché sans choix.
- Un champ du socle (verrouillé) retiré d'une copie par la synchro.
- Toute logique propre à un diplôme (cf. principe « tout modulable »).

## Approches considérées

- **A. Instantané + comparaison à trois (retenue).** Chaque copie stocke en JSON l'état de son parent à la
  dernière synchro. On compare à la demande. Ne touche pas aux éditeurs existants. Limite : pas de « qui /
  quand ».
- **B. Journal d'opérations.** Chaque action d'éditeur du main est enregistrée et rejouée. Historique lisible,
  mais il faut instrumenter tous les éditeurs ; une action oubliée fausse la synchro en silence. Écartée.
- **C. Comparaison parent / copie sans instantané.** La moins chère, mais ne distingue pas « le parent a
  changé » de « le diplôme a choisi autrement » : bruit permanent. Écartée.

## Modèle de données

Nouvelle colonne sur `NodeType` (migration Doctrine) :

- `syncBase` (JSON, nullable) : instantané du parent, au format déjà produit par `FormCopier::snapshot()` :
  `capabilities`, `settings` (par clé : `label`, `help`, `required`, `tab`, `position`), `locked`, `rules`.
- `syncedAt` (datetime immutable, nullable) : date de la dernière synchro (= `copiedAt` à la création).

`FormCopier::copy()` remplit `syncBase` avec l'instantané de la source et `syncedAt`. La méthode
`snapshot()` devient publique (ou extraite dans un service `FormSnapshot`) car la comparaison s'en sert
sur le parent **et** sur la copie.

**Copies existantes** : une commande / migration de données initialise `syncBase` avec l'instantané actuel
de l'origine. Elles démarrent « à jour » ; les écarts déjà présents comptent comme des choix du diplôme.

Nouvelles colonnes sur `TypeDiplomeVersion`, pour les **fiches** (canevas) :

- `parentVersion` (ManyToOne vers `TypeDiplomeVersion`, nullable, `SET NULL`) : version dont celle-ci a été
  recopiée ; null = modèle de base (`BaseCanvas`). `basedOn` (texte de référence) reste tel quel.
- `canvasSyncBase` (JSON, nullable) : entrées des fiches Formation et Parcours du parent à la dernière synchro
  (`CanvasSpec::FORMATION_FICHES`, au format `CanvasEntry::toArray()`), avec, pour chaque entrée de
  formulaire, la clé du formulaire **du parent**.

Les entrées sont appariées par `CanvasEntry::key`, que la recopie conserve déjà (`VersionFormsCopier`).

## Synchro des fiches (service `CanvasDiff`)

Même logique à trois états (parent actuel / `canvasSyncBase` / canevas de la version), par fiche :

| Élément | Clé | Valeur comparée |
|---|---|---|
| présence d'une entrée | `entry:<fiche>:<clé>` | présente / absente |
| réglage d'une entrée | `entry:<fiche>:<clé>:<réglage>` | `label`, `hidden` |
| ordre de la fiche | `order:<fiche>` | suite des clés d'entrées communes |

Application :

- **Entrée ajoutée au parent** (ex. « Insertion pro ») → le formulaire du parent est recopié pour la version
  (`FormCopier::copy`, donc avec son propre `syncBase`) et l'entrée insérée après sa voisine précédente dans
  le parent (en fin de fiche si elle n'existe pas chez l'enfant). Écran intégré : l'entrée est ajoutée telle
  quelle.
- **Entrée retirée du parent** → proposée au retrait ; la copie du formulaire n'est plus désignée par le
  canevas (pas supprimée : les données saisies restent).
- **Ordre** → un seul élément par fiche, montré avant/après ; appliqué, l'enfant prend l'ordre du parent
  pour les entrées communes, ses entrées propres restent après leur voisine précédente. Ordre changé des
  deux côtés → conflit (garder ici / prendre le parent).
- Si une entrée ajoutée est cochée sans l'ordre, elle est placée comme ci-dessus et l'ordre reste proposé.

Un formulaire ajouté au parent apparaît une fois appliqué chez l'enfant, puis ses petits-enfants le voient
comme une entrée ajoutée par leur parent (cascade).

## Comparaison des formulaires (service `FormDiff`)

Entrée : une copie avec origine. Calcule `P` = snapshot(parent actuel), `B` = `syncBase`, `C` = snapshot(copie).

Unité de comparaison = un **élément** :

| Élément | Clé | Valeur comparée |
|---|---|---|
| présence d'un champ | `field:<clé>` | présent / absent |
| réglage d'un champ | `field:<clé>:<réglage>` | `label`, `help`, `required`, `tab`, `position` |
| socle | `locked:<clé>` | dans le socle ou non |
| règles de validation | `rule:<identifiant>` | règle présente / absente (comparée par sa sérialisation) |

Pour chaque élément : `P == B` → rien en amont ; `P != B` et `C == B` → **changement en amont**
(applicable) ; `P != B` et `C != B` et `C != P` → **conflit** ; `P != B` et `C == P` → déjà aligné
(l'instantané peut avancer sans rien proposer) ; `P == B` et `C != B` → **changé ici seulement** (affiché
pour information).

Regroupement pour l'écran : par formulaire (copie), puis par **onglet** (onglet du champ côté parent, ou
côté copie s'il a disparu du parent), puis par champ. Socle et règles : groupe « Règles et socle ».

`position` : on compare le rang au sein de l'onglet ; un changement d'ordre s'affiche « déplacé » plutôt
que comme une suite de positions brutes.

## Application (service `FormSync`)

Entrée : copie + liste d'éléments sélectionnés + choix pour chaque conflit (`garder ici` / `prendre le
parent`).

- Changement en amont coché → on écrit la valeur `P` dans la copie (ajout : `FieldGrafter` existant ;
  retrait : désactive la capacité et retire le réglage ; réglage : `setFieldSetting`).
- Conflit → `prendre le parent` écrit `P` ; `garder ici` ne touche pas la copie. Dans les deux cas, le
  conflit est **résolu** : l'instantané prend `P` pour cet élément.
- Élément non coché → ni la copie ni l'instantané ne bougent : il reste proposé à la prochaine visite.
- Élément déjà aligné → l'instantané prend `P` sans rien demander.
- Garde-fou socle : un champ verrouillé dans `P` ne peut pas être retiré de la copie ; un retrait en amont
  d'un champ verrouillé dans la copie est affiché mais non cochable.
- Coché un onglet = cocher tous ses éléments non conflictuels ; les conflits de l'onglet doivent quand même
  être tranchés un par un.
- `syncedAt` mis à jour ; `modifiedAt` mis si la copie change (elle devient « variante », comportement
  actuel).
- Tout est appliqué dans une transaction : rien n'est enregistré si un élément échoue.

`FieldProposer` et `MissingOriginFields` deviennent des cas particuliers (champ ajouté en amont) : ils sont
remplacés par l'écran de synchro ; la modale actuelle « proposer le champ aux copies » renvoie vers le
bandeau côté main.

## Écrans

### Onglet Formulaires d'un diplôme → « Synchroniser avec le parent »

```
Licence — 2027-2028                         [Appliquer la sélection]
Parent : Modèle de base  ·  dernière synchro 12/11/2026
Enfants : Licence pro — 2027 (2)
─────────────────────────────────────────────────────────────
▸ Fiches
  ☑ + Fiche formation : formulaire « Insertion pro » ajouté
  ☑ ~ Fiche formation : ordre   Présentation, Admission, Contacts
                             →  Présentation, Contacts, Admission
▸ Fiche formation        3 changements en amont · 1 conflit
  ☑ Onglet Présentation   (tout l'onglet)
     ☑ + Champ « Objectifs » ajouté
     ☑ ~ « Résumé » : libellé  Résumé → Présentation courte
  ☐ Onglet Admission
     ⚠ « Prérequis » : obligatoire
        parent : oui   ·   ici : non (modifié par le diplôme)
        ( ) garder ici   ( ) prendre le parent
  ○ Changé ici seulement : 2 réglages      [voir]
▸ Fiche parcours         à jour
▸ UE                     1 changement en amont
```

- Parent affiché au niveau de la version : le parent commun des copies (modèle de base ou
  « Type — année » via `ownerVersion` de l'origine). Si les copies d'une version ont des parents
  différents, chaque formulaire affiche le sien.
- Enfants : versions dont des copies ont pour origine une copie de cette version (cascade à venir).
- Badge dans l'onglet Formulaires : « N mises à jour du parent ».
- Après application : message flash récapitulatif, retour sur l'écran (les éléments restants y sont).

### Côté main (`/node-types`) et côté diplôme parent

Bandeau : « N diplômes ont des changements à recevoir », liste des versions avec le nombre de changements,
chaque ligne mène à l'écran ci-dessus. Le même bandeau existe pour un diplôme qui a des enfants.

UI : composants et thème ORéOF v2 (PageHeader, `_tailwind.css`), comme le reste du proto.

## Création d'une branche depuis une autre branche

Déjà possible (« basé sur une version » dans l'assistant, `TypeDiplomeVersion::basedOn`) : `FormCopier`
recopie alors les copies de la version source, qui deviennent l'origine. Ajouts : `syncBase` est rempli à
chaque copie, `parentVersion` et `canvasSyncBase` sur la nouvelle version, ce qui suffit pour la cascade.
`NextVersionCreator` (version de l'année suivante) pose de même `parentVersion` sur la version recopiée.

**Versions existantes** : `parentVersion` déduit de l'origine de leurs copies (version propriétaire de
l'origine, sinon modèle de base) ; `canvasSyncBase` initialisé avec le canevas actuel du parent.

## Contraintes

- Symfony, Doctrine (migrations obligatoires), Twig, Form pour l'écran (cases + choix de conflit),
  contrôleur mince, logique dans `App\Formulaire\Sync\`.
- Tests : `KernelTestCase` pour `FormDiff` / `FormSync` (les cinq cas du tableau, cascade sur deux étages,
  garde-fou socle), `WebTestCase` pour l'écran (affichage + application d'une sélection).
- Textes en traductions (domaine existant des formulaires).

## Laissé au constructeur

- Nom exact des routes, des classes et des clés de traduction.
- Identifiant stable d'une règle de validation (sérialisation ou empreinte).
- Mise en page fine de l'écran dans le style v2.

## Choix faits par Claude (à vérifier)

- Fiches synchronisées (décidé le 2026-12-10) ; structure et formulaires d'éléments ajoutés exclus.
- Entrée retirée du parent : la copie n'est plus dans la fiche mais n'est pas supprimée.
- Ordre proposé comme un seul changement par fiche, pas entrée par entrée.
- `parentVersion` ajouté plutôt que de relire le texte `basedOn`.
- `FieldProposer` / `MissingOriginFields` remplacés par l'écran de synchro.
- Copies existantes initialisées « à jour ».
- Un conflit tranché « garder ici » ne revient plus tant que le parent ne change pas à nouveau cet élément.
