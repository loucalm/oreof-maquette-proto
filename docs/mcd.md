# MCD de la base du proto

Modèle conceptuel des 12 entités Doctrine de `src/Entity`.

- Trait plein : vraie clé étrangère en base.
- Pointillé : lien logique par clé texte rangée dans du JSON, sans contrainte en base. La cohérence dépend du code.

```mermaid
erDiagram
  TYPE_DIPLOME ||--o{ TYPE_DIPLOME_VERSION : "a pour versions"
  TYPE_DIPLOME_VERSION |o--o{ NODE_TYPE : "possede ses copies"
  NODE_TYPE |o--o{ NODE_TYPE : "origine de"
  TYPE_DIPLOME |o--o{ FORMATION : "type de"
  FORMATION ||--o{ FORMATION_REVISION : "historise"
  FORMATION_REVISION |o--o{ FORMATION_REVISION : "restauree depuis"
  FORMATION ||--o{ DEROGATION_REQUEST : "fait l'objet de"
  FORMATION |o--o{ FICHE_MATIERE : "porte"
  TYPE_DIPLOME |o--o{ FICHE_MATIERE : "hors diplome"
  FICHE_MATIERE ||--o{ FICHE_MATIERE_MUTUALISATION : "partagee via"
  FORMATION ||--o{ FICHE_MATIERE_MUTUALISATION : "recoit"
  FORMATION }o..o{ NODE_TYPE : "arbre, par cle"
  NODE_TYPE }o..o{ FIELD_DEF : "fieldSettings, par cle"
  FIELD_DEF }o..o| REFERENTIEL : "referentielKey"
  TYPE_DIPLOME {
    int id PK
    string key UK
    string label
    string sigle
    string codeApogee
    bool accredite
    bool passageCfvu
    bool archived
  }
  TYPE_DIPLOME_VERSION {
    int id PK
    int type_diplome_id FK
    string anneeUniversitaire "unique avec type"
    json config
    string basedOn
  }
  NODE_TYPE {
    int id PK
    string key UK
    string label
    enum family
    enum kind
    enum scope "formation parcours element"
    json capabilities
    json validationRules
    json fieldSettings
    int origin_id FK "copie de"
    int owner_version_id FK "null = modele de base"
  }
  FIELD_DEF {
    int id PK
    string key UK
    string label
    string type
    string tab
    json options
    string referentielKey
    bool required
  }
  REFERENTIEL {
    int id PK
    string key UK
    string label
    enum category
    json valeurs
  }
  MCC_TYPE {
    int id PK
    string key UK
    string label
    json schema
    json profiles
  }
  BASE_CANVAS {
    int id PK
    json canvas "une seule ligne"
  }
  FORMATION {
    int id PK
    string name
    int type_diplome_id FK
    enum phase
    string anneeUniversitaire
    bool avecParcours
    json structure "cles de types"
    json arbre "noeuds imbriques"
    json parametres
    json dataParcours
    json stats "cache"
    json redoSnapshot
  }
  FORMATION_REVISION {
    int id PK
    int formation_id FK
    string label
    json snapshot
    int restored_from_id FK
  }
  DEROGATION_REQUEST {
    int id PK
    int formation_id FK
    string nodeId "nid dans arbre"
    string ruleKey
    float allowedValue
    enum status
  }
  FICHE_MATIERE {
    int id PK
    string libelle
    int formation_id FK
    string parcoursNid
    bool horsDiplome
    int type_diplome_id FK
    json data
    json defaults
    json imposed
  }
  FICHE_MATIERE_MUTUALISATION {
    int id PK
    int fiche_id FK
    int formation_id FK
    string parcoursNid
  }
```

## Lecture

### Couche configuration (administration)

- `TypeDiplome` a plusieurs `TypeDiplomeVersion`, une par année universitaire (contrainte unique `type + année`).
- `NodeType` porte les formulaires :
  - `ownerVersion` vide : formulaire du modèle de base ; rempli : copie propre à une version de diplôme.
  - `origin` : formulaire dont il est la copie.
- `FieldDef`, `Referentiel`, `MccType` et `BaseCanvas` sont des catalogues sans clé étrangère. `BaseCanvas` n'a qu'une seule ligne.

### Couche formation (contenu)

- `Formation` est liée à un `TypeDiplome`. Toute la maquette est dans le JSON `arbre` (nœuds imbriqués, compétences BCC, attributs). `structure` donne la suite des clés de types, par exemple `['annee','semestre','ue','ec']`.
- Rattachées à une formation :
  - `FormationRevision` : instantanés pour l'historique et la restauration.
  - `DerogationRequest` : demandes de dérogation.
  - `FicheMatiere` : fiches matière, liées à une formation ou hors diplôme.
  - `FicheMatiereMutualisation` : partage d'une fiche avec d'autres formations (unique `fiche + formation + parcoursNid`).
- `DerogationRequest.nodeId` et `FicheMatiere.parcoursNid` désignent un nœud à l'intérieur du JSON `arbre`, pas une clé étrangère.

### Suppressions en cascade

- Supprimer un `TypeDiplome` supprime ses versions, donc les `NodeType` copiés de ces versions. Les formations et fiches gardent leurs lignes, avec `type_diplome_id` remis à `NULL`.
- Supprimer une `Formation` supprime ses révisions, dérogations et mutualisations. Elle est refusée tant qu'une `FicheMatiere` y est rattachée (`RESTRICT`).

### Non couvert

- Le lien entre les MCCC de l'arbre et `MccType` n'a pas été vérifié ; il n'est pas dessiné.
