# Éditeur de formulaires en trois niveaux

Date : 2026-12-02. Retours de David Annebicque sur l'éditeur unique (cf.
`2026-12-01-formulaires-copie-design.md`).

## Intention

Ne plus mélanger les trois niveaux de fiche dans une même colonne. Chaque niveau
(Formation, Parcours, Fiche matière) a son propre écran, avec la même logique de menu.

## Décisions

- **Barre des niveaux** en haut de l'étape « Formulaires » (type de diplôme) et de l'écran
  « Formulaires » de l'administration (modèle de base) : Formation, Parcours, Fiche matière.
  Paramètre d'URL `niveau`.
- **Colonne de gauche, pour le niveau choisi :**
  1. Organisation de la fiche : le canevas de ce niveau seulement (vue `canevas`).
  2. Formulaires : chaque formulaire du niveau, ses onglets en sous-lignes (lien direct vers
     l'onglet, paramètre `onglet`), puis « + Formulaire » (formation et parcours).
  3. Structure : types d'élément (Semestre, UE, EC…), **sous Parcours seulement** (la
     structure vit dans le parcours ; choix du concepteur, délégué par l'utilisateur).
  4. Complétude / vérification (vue `completude`) : pour chaque formulaire du niveau, les
     champs obligatoires, les règles de validation et les bornes. Lecture seule.
  5. PDF / Affichage (vue `affichage`) : **maquette fictive**, marquée « non fonctionnel »,
     qui montre la page « show » et le PDF par défaut du niveau, réglés par le SES. Distinct
     des exports globaux choisis par l'utilisateur. À remplacer plus tard.
- **Écrans intégrés** (lignes grises non cliquables) : retirés de la colonne. Ils restent
  visibles et ordonnables dans « Organisation de la fiche ».
- **Éditeur d'un formulaire :** l'encadré « Utilisé par », avec la confirmation d'impact, passe sous le
  constructeur, sur fond rouge. Les propriétés du formulaire restent au-dessus.
- La page des règles de validation et la vue Complétude partagent un même service de
  description (`ValidationOverview`).

## Non-objectifs

- Le PDF et la page « show » réels.
- Le jargon (« Formulaires » à renommer), revu avec Emeline.
- Le formulaire de fiche matière reste unique (pas de « + Formulaire »).

## Tests attendus

- Barre des trois niveaux sur les deux écrans ; la colonne ne montre que le niveau choisi.
- Structure présente sous Parcours seulement.
- Sous-lignes d'onglets : le lien ouvre l'éditeur sur l'onglet.
- Vues Complétude (règles du formulaire) et Affichage (mention « non fonctionnel »).
- Éditeur : encadré « Utilisé par » (et sa confirmation) après le constructeur, propriétés avant.

## Révision du 2026-12-02 (après retours)

- **Plus d'écran « Organisation de la fiche ».** La colonne liste toutes les entrées de la fiche
  dans l'ordre (formulaires et écrans intégrés 🧩), avec monter, descendre, masquer/afficher
  (écrans masquables) et retirer (formulaires seulement), enregistrés aussitôt
  (`CanvasEditor`, routes `forms_editor_entry` / `diplome_forms_entry`).
- **« + Nouveau »** ouvre une fenêtre : recopier un formulaire (modèle de base ou autre type de
  diplôme ; la copie garde son origine), formulaire vide, ou réafficher un écran intégré masqué.
  Dans le modèle de base, la copie est un doublon sans origine.
- **Organisation du modèle de base** enregistrée (`BaseCanvas`) : c'est ce que recopie un nouveau
  type. Retirer un formulaire du modèle de base efface son entrée par défaut.
- **Variante :** une copie modifiée après sa recopie (`NodeType::modifiedAt`, posé par la garde
  d'impact de l'éditeur) porte le tag « variante ». Simple marqueur : aucun nouvel objet.
- **Encadré du bas d'une copie :** « les modifications ne s'appliquent qu'à <diplôme> », avec le
  nombre de formations et la confirmation. La suppression d'un type du modèle de base y est
  aussi (elle n'était accessible que depuis les tableaux retirés).
