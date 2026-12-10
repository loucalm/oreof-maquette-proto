# Écarts avec le parent — design court

Suite de [la synchro des formulaires](2026-12-10-synchro-formulaires-design.md).

## Intention

Chaque diplôme est une branche de son parent (formulaires type ou autre diplôme). On doit voir d'un coup d'œil
**ce qui manque au diplôme par rapport à son parent**, même si c'est ancien, et pouvoir le reprendre.
Ce que le diplôme ajoute en plus n'est pas un écart : si tout le contenu du parent est présent, il n'y a aucun écart.

## Règle (décidée)

Un **écart** est, pour un formulaire copié et son parent :

1. un champ actif chez le parent, absent chez l'enfant ;
2. un champ obligatoire chez le parent, présent mais facultatif chez l'enfant ;
3. une entrée d'une fiche du parent (formulaire de la fiche formation, parcours…) absente du canevas de l'enfant.

Ne sont **pas** des écarts : un libellé, une aide, un onglet ou un rang différents ; un champ, un onglet
ou une entrée que l'enfant a en plus. Ces adaptations restent consultables à part (« Adaptations du diplôme »,
repliées), sans compter nulle part.

## Approches envisagées

- **A. Écarts = état (retenue).** On compare l'état actuel du parent et de l'enfant, sans regarder l'historique
  de synchro. Un retrait ancien reste un écart pour toujours, tant qu'il n'est pas repris.
- B. Écarts = changements du parent non repris (le « à examiner » actuel). Écartée : un champ retiré
  volontairement par l'enfant avant la dernière synchro n'y apparaît pas, c'était le bug signalé.
- C. Tout compter (réglages compris). Écartée par décision : chaque adaptation volontaire gonflerait le compteur.

## Affichage

- **Écran de synchro**, par formulaire : bloc « Écarts avec le parent (N) », du plus récent au plus ancien
  (date d'ajout chez le parent), cases à cocher, « Tout sélectionner », « Reprendre la sélection »
  (ajoute le champ / rend obligatoire / ajoute l'entrée à la fiche). Au-delà de 10 lignes : « Voir les N autres ».
  Un élément déjà listé dans « à examiner » (nouveauté pas encore reprise) n'est pas répété dans les écarts.
- **Bandeau de la copie** dans l'éditeur, **liste « Parent de »** du formulaire type, **badge** de l'étape
  Formulaires d'un diplôme : « N écarts avec le parent » à côté de « N changements à examiner ».
  La mention « N différences propres au diplôme » disparaît (remplacée par les écarts).
- Le bloc « Champs du modèle absents » de l'éditeur devient « Écarts avec le parent » et liste aussi les
  champs rendus facultatifs.

## Dates d'ajout

Désormais, chaque champ ajouté à un formulaire (modèle de base compris) garde sa date d'ajout.
Les champs existants sans date passent après les datés, dans l'ordre du formulaire.

## Laissé au constructeur

- Le nom de la clé de date sur le modèle de base (`addedAt` déclenche aujourd'hui le tag « ajouté » sur une copie :
  ne pas le déclencher sur un formulaire du modèle de base).
- La date d'une entrée de fiche (date de création du formulaire, à défaut l'ordre du canevas).
