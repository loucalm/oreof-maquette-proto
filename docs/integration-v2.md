# Intégration dans le vrai ORéOF (v2)

Ce dépôt est un **prototype**. Il sert à valider des écrans et des comportements, pas à fournir du code à recopier tel quel.

## Règle : réutiliser les composants existants

Lors de l'intégration dans ORéOF v2, **réutiliser les composants, templates et services v2 existants chaque fois que c'est possible**, plutôt que de reporter le code du prototype.

- Le prototype imite souvent un écran v2 avec ses propres classes (`.ss-*`, `.xl-*`, `.cpl-*`…). Côté v2, il faut repartir du composant d'origine et seulement lui ajouter ce qui manque.
- Un nouveau composant ne se crée que si rien d'équivalent n'existe dans v2 ; dans ce cas, il suit le style v2 (`templates/components/_ui`, thème Tailwind v2).
- Ce qui reste valable du prototype : le comportement attendu, le découpage des écrans, les libellés, et le principe « tout modulable » (aucune logique propre à un diplôme : tout se configure par type).

## Correspondances connues prototype → v2

Chemins v2 relatifs à `oreof-stack/oreofv2`.

| Prototype | À réutiliser dans v2 |
| --- | --- |
| Bandeaux « Total S1 » et « Bilan Année 1 » du résumé des ELP temporels (`templates/node/_structure_summary.html.twig`, macro `totals`) | `templates/typeDiplome/default/structure/v2/_structure_semestre.html.twig` et `_structure_annee.html.twig` (bilans existants) |
| Résumé « structure et maquette » (cartes UE, tableau des EC, badges de complétude) | `templates/typeDiplome/default/structure/v2/_structure_ue.html.twig` ; composants `BadgeEcts*`, `BadgeHeures`, `BadgeMccc`, `RemplissageProgress` |
| Modale de détail des MCCC (`mccc_detail_controller.js`) | `templates/element_constitutif/_mcccEcModal.html.twig` et `_mcccEcModalBut.html.twig` |
| Configuration des exports Excel (`excel_layout_controller.js`, `src/Export/Layout/`) | Exports existants `LicenceMccc`, `ButMccc` (`src/TypeDiplome/Diplomes/*/Services/`), `src/Classes/Excel/ExcelWriter.php`, modèles `public/modeles/Annexe_MCCC*.xlsx` ; la configuration doit piloter ces exports, pas les remplacer |
| Boutons, badges, cartes, alertes, en-têtes de page, KPI | `templates/components/_ui/*` (button, badge, card, alerte, page_header, kpi, iconBox, dropdown_actions…) |
| Page Complétude / vérification de l'éditeur de formulaires | Composants `_ui` (card, badge, kpi) |

Cette table se complète à chaque nouvel écran du prototype qui imite un écran v2.

## Synchronisation des formulaires avec le parent (« fork »)

Sans équivalent v2 : à porter tel quel. Spec : `docs/superpowers/specs/2026-12-10-synchro-formulaires-design.md`.

- Données : `node_type.sync_base` / `synced_at` (instantané du parent d'une copie), `type_diplome_version.parent_version_id`, `canvas_sync_base`, `canvas_synced_at` (instantané des fiches du parent).
- Services : `src/Formulaire/Sync/` (`FormDiff`, `FormSync`, `CanvasDiff`, `CanvasSync`, `VersionSync`).
- Écran : route `diplome_forms_sync` (`templates/form_sync/version.html.twig`), badge dans l'onglet Formulaires, bandeau des enfants en attente (`templates/form_sync/_children_banner.html.twig`) sur `/node-types` et sur un diplôme parent ; composants `_ui` (card, alerte, button, badge).
- Reprise des données : `bin/console app:formulaires:init-synchro` une fois après migration (les copies existantes démarrent « à jour »).
