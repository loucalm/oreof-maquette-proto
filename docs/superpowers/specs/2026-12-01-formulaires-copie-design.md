# Formulaires recopiés à la création d'un type de diplôme

Date : 2026-12-01. Maquette validée avec David Annebicque :
https://claude.ai/artifact/1B5mbtPagaFuPdorrZifyA (version 4).

## Intention

Le SES crée un type de diplôme en recopiant un modèle, puis l'adapte. La copie vit ensuite
sa vie : un changement fait dans l'administration ne touche jamais un type existant sans que
quelqu'un le choisisse (« sinon on va changer quelque part sans penser à l'impact »). Le
lien avec l'origine sert seulement à savoir à qui proposer un changement.

## Objectifs

- L'administration tient un **modèle de base**. Il réunit :
  - les formulaires des fiches formation et parcours ;
  - les formulaires des éléments de structure (semestre, UE, EC…).
- Chaque formulaire du modèle de base a un **socle** : des champs non retirables et toujours
  obligatoires (le cadenas actuel, `NodeType::lockedCapabilities`).
- **Créer une version de type de diplôme recopie** les formulaires de son modèle. Ce modèle
  est le modèle de base, ou la version d'un autre type, choisie à l'étape « Départ ». Une
  nouvelle version d'un type recopie les formulaires de sa version précédente.
- Le SES **adapte la copie** : il ajoute des formulaires, des onglets et des champs. Il
  modifie ou retire tout ce qui est hors socle. Le socle reste figé.
- **Proposition côté administration :**
  - Un champ ajouté au modèle de base peut être proposé aux types dont le formulaire en
    descend.
  - L'administration coche les types.
  - Le champ ajouté porte le tag « ajouté » chez eux.
  - Le même ajout reste possible plus tard, depuis la copie.
- **Retrait côté administration :** retirer un champ du modèle de base affiche un
  avertissement qui liste les types qui l'utilisent encore. Ces types le gardent.
- **Un seul éditeur**, utilisé par l'administration (modèle de base) et par le diplôme
  (copie) :
  - à gauche, les catégories (Fiche formation, Parcours, Structure), chacune avec ses
    formulaires ;
  - en haut, les onglets du formulaire choisi ;
  - à droite, un bandeau de configuration du champ ou de l'onglet choisi.

## Non-objectifs

- Les règles de validation d'une saisie complète, par type de diplôme.
- La maquette et les MCCC propres à chaque type.
- Le jargon de l'interface, qui sera revu avec Emeline.
- La réorganisation fine des onglets par glisser-déposer. Le déplacement actuel par
  boutons suffit.

## Anti-objectifs

À éviter même si tout « marche » :

- Un lien vivant caché : la copie ne doit jamais relire son origine pour afficher ou valider
  une saisie.
- Des clés de type de nœud qui changent : `ec`, `competence`, `bloc_choix` et les clés de
  niveau des exports MCCC sont en dur à plusieurs endroits. Les maquettes existantes
  référencent leurs nœuds par clé de type.
- Une logique propre à un diplôme : tout reste configurable
  (cf. principe « tout modulable »).

## Approches étudiées

- **A, retenue : la copie est un vrai formulaire qui ne garde que son origine.**
  - Le formulaire est un `NodeType` recopié à plat : capacités, réglages de champ, socle et
    règles.
  - Il pointe sur son `origin`.
  - Il appartient à une version de type de diplôme.
  - Elle réutilise l'éditeur, la résolution des champs et le calcul de complétude existants.
- **B : garder l'héritage (variantes) et figer une photo.**
  - Elle touche moins de code.
  - Mais le lien vivant reste en dessous, et c'est le risque que David veut éviter.
- **C : stocker les formulaires dans le JSON de configuration de la version.**
  - C'est l'isolation maximale.
  - Mais il faudrait réécrire l'affichage des saisies, la complétude et les aperçus. Trop
    lourd.

Choix de l'utilisateur : A, **Structure comprise**.

## Conception

### Modèle

`NodeType` gagne trois propriétés :

- **`origin` :** `ManyToOne self`, nullable, `onDelete: SET NULL`. C'est le formulaire
  recopié, et ce n'est pas un héritage.
- **`copiedAt` :** `datetime_immutable`, nullable.
- **`ownerVersion` :** `ManyToOne TypeDiplomeVersion`, nullable, `onDelete: CASCADE`.
  - Un formulaire sans `ownerVersion` appartient au modèle de base.
  - Un formulaire avec `ownerVersion` est la copie d'une version.

L'héritage des variantes (`parent`, `knownParentFields`) disparaît :

- Une migration de données aplatit chaque variante existante en copie :
  - capacités, réglages de champ et socle résolus le long de la lignée ;
  - `origin` = l'ancien parent ;
  - `parent` = null.
- `FormResolver` ne parcourt plus de lignée.
- Le marqueur `ResolvedField::ADDED` vient du réglage de champ `addedAt` (voir
  « Proposition »).

Dans une copie, le **socle** est la liste `lockedCapabilities` recopiée de l'origine. Elle est
immuable dans la copie : le cadenas n'est pas proposé, et un champ du socle ne peut être ni
retiré, ni masqué, ni rendu facultatif. Le modèle de base garde le cadenas modifiable.

La **définition** d'un champ (`FieldDef` : type de saisie, options) reste partagée. Une copie
ne modifie que ses réglages propres : libellé, aide, obligatoire, onglet, position. Un champ
créé dans une copie crée sa propre `FieldDef`, comme aujourd'hui.

### Formulaires de structure

L'identité d'un type d'élément ne bouge pas : sa clé, sa famille, sa numérotation et son rôle
d'EC restent sur le `NodeType` du modèle de base, celui que référencent les nœuds. Seul son
**formulaire** est recopié :

- La copie est un `NodeType` de famille `Parameter` et de portée `element`.
- Elle porte les capacités, le socle et les règles d'onglet.
- La configuration de version gagne `elementForms`, de la forme
  `{ clé de type : clé du formulaire recopié }`.
- `TreeNode` gagne `bindForm(NodeType)`. `Maquette` le pose à l'hydratation, d'après la
  version de la formation, sinon c'est le type lui-même.
- `effectiveCapabilities()` et les verrous lisent ce formulaire au lieu du type.

### Création par copie

Un service `FormCopier` fait deux choses :

- `copy(NodeType $source, TypeDiplomeVersion $owner)` recopie un formulaire. La clé est
  unique, dérivée de la source et du sigle et de l'année de la version.
- `copyVersion(TypeDiplomeVersion $version)` fait trois choses :
  - il recopie chaque formulaire désigné par le canevas (fiches formation et parcours) ;
  - il recopie le formulaire de chaque type de niveau de la structure ;
  - il réécrit le canevas et `elementForms` pour qu'ils pointent sur les copies.

Il est appelé par :

- `DraftPublisher`, à la création d'un type ;
- `NextVersionCreator`, pour une nouvelle version : il recopie les copies de la version
  précédente, et l'`origin` reste la source recopiée.

Une commande `app:formulaires:recopier` matérialise les copies des versions existantes. Les
fixtures passent par le copieur.

Avec l'assistant de création, l'étape « Formulaires » montre ce qui sera recopié, en
lecture seule. L'adaptation se fait après la création, dans l'onglet « Formulaires » du
type. Cela évite les copies orphelines d'un brouillon abandonné. C'est un choix du
concepteur.

### Proposition depuis l'administration

**Ajout.** Quand on ajoute un champ à un formulaire du modèle de base, l'éditeur ouvre une
modale « Proposer aux types de diplôme ». Elle liste les copies qui descendent de ce
formulaire (chaîne d'`origin`, donc aussi les copies de copies) et qui n'ont pas ce champ.
L'administration coche les types. La validation ajoute le champ à ces copies, avec deux
compléments :

- `addedAt` dans les réglages du champ, qui affiche le tag « ajouté » ;
- le verrou du socle, si le champ y est.

**Ajout a posteriori.** Dans l'éditeur d'une copie, une section « Champs du modèle absents »
liste les champs de l'origine qui manquent à la copie, avec « Ajouter ». Elle remplace
l'ancien acquittement des nouveautés du parent.

**Retrait.** Retirer un champ d'un formulaire du modèle de base demande une confirmation, qui
liste les types dont une copie l'utilise encore. Les copies ne changent pas.

### Éditeur unique

- L'écran de l'administration « Formulaires » devient le **Modèle de base**, et l'onglet
  « Formulaires » d'un type de diplôme devient sa copie. Les deux ont la même mise en page.
- **Colonne de gauche :** les catégories Fiche formation, Parcours et Structure.
  - Sous Fiche formation et Parcours, les entrées du canevas (canevas par défaut pour le
    modèle de base, canevas de la version pour un type), y compris les écrans intégrés
    listés pour information.
  - Sous Structure, les types de niveau. Pour le modèle de base, ce sont tous les types
    d'élément ; pour un type de diplôme, ceux de sa structure.
  - Chaque catégorie a « + Formulaire ».
- **Haut :** les onglets du formulaire choisi, avec « + Onglet ».
- **Bandeau de droite :** la configuration du champ choisi (libellé, type, aide,
  obligatoire, socle), ou de l'onglet quand aucun champ n'est choisi.
- **Tags :** « socle », « ajouté » et `*`.
- La page reprend le style ORéOF v2 (PageHeader, thème `_tailwind.css`).
- L'éditeur actuel (`node_type/edit.html.twig`) est réorganisé selon cette mise en page :
  ses actions et routes restent, à part celles des variantes.

Ce qui disparaît :

- « Adapter » (`diplome_canvas_adapt`, `diplome_wizard_canvas_adapt`) ;
- « Nouvelle variante » (`node_type_variant_new`) ;
- l'acquittement (`node_type_variant_ack`) ;
- le double choix formulaire / variante du canevas.

### Fiche matière

Son formulaire reste unique et tenu par l'administration. Il n'est pas recopié : l'expert
veut une fiche EC identique partout (réponse Q23), et une fiche matière se partage entre
formations de types différents. C'est un choix du concepteur.

### Droits

- Modèle de base : l'administration.
- Copie : le SES (l'admin), comme aujourd'hui pour un type de diplôme.
- La garde d'impact existante (`impactGuard`) s'applique à une copie déjà utilisée par des
  formations.

## Tests attendus

Le fonctionnement doit être couvert par des tests fonctionnels HTTP (`WebTestCase`) et des
tests de service (`KernelTestCase`). La liste ci-dessous les détaille.

- `FormCopier` :
  - la copie a les mêmes champs, réglages, socle et règles que la source ;
  - elle porte `origin`, `copiedAt` et `ownerVersion` ;
  - modifier la source ne change pas la copie.
- Création d'un type par l'assistant : le canevas et `elementForms` de la version pointent
  sur des copies.
- Nouvelle version : elle recopie les copies de la version précédente.
- Nœud d'une formation : ses capacités viennent du formulaire recopié de sa version. Un
  champ retiré de la copie d'UE disparaît du panneau des UE de ce type seulement.
- Copie :
  - retirer un champ du socle est refusé ;
  - le rendre facultatif est refusé ;
  - le cadenas est absent ;
  - un champ hors socle se retire ;
  - un nouveau champ porte « ajouté ».
- Proposition :
  - la modale liste seulement les copies descendantes sans le champ ;
  - valider ajoute le champ aux copies cochées, avec `addedAt`, et pas aux autres.
- Retrait côté administration : l'avertissement liste les types concernés, et leurs copies
  gardent le champ.
- Migration :
  - une variante existante devient une copie équivalente ;
  - aucune saisie existante n'est perdue.
- Éditeur : il a la même structure (catégories, onglets, bandeau) côté administration et
  côté type.

## Laissé au constructeur

- Le format exact de la clé d'une copie, tant qu'elle est unique et lisible.
- Le découpage des templates et contrôleurs Stimulus de l'éditeur.
- Le nettoyage des `FieldDef` devenues inutilisées après un retrait.
