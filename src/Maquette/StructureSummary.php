<?php

declare(strict_types=1);

namespace App\Maquette;

use App\FicheMatiere\EcValueResolver;
use App\Maquette\Doc\TreeNode;

/**
 * Résumé « structure et maquette » d'un ELP temporel (Année, Semestre, Semaine…),
 * à la manière de la v2 : ses enfants temporels deviennent des sections, ses enfants
 * structurels des cartes (UE…) dont les descendants forment les lignes d'un tableau
 * (MCCC, ECTS, heures par modalité, total, TE).
 *
 * Rien n'est propre à un diplôme : seuls le genre du type (temporel / structurel),
 * les capacités des nœuds (ects, mccc, hours) et les valeurs saisies décident de ce
 * qui est affiché. Un sous-niveau intermédiaire (sous-UE, bloc de choix) devient une
 * ligne de regroupement, ses enfants sont indentés dessous.
 */
final class StructureSummary
{
    public function __construct(
        private readonly EcValueResolver $values,
        private readonly McccValidator $mccc,
    ) {
    }

    /**
     * @return array{
     *     columns: array{ects: bool, mccc: bool, hours: bool, dist: bool, te: bool},
     *     blocks: list<array<string, mixed>>,
     *     hours: array<string, mixed>,
     * }
     */
    public function build(NodeView $view): array
    {
        $columns = ['ects' => false, 'mccc' => false, 'hours' => false, 'dist' => false, 'te' => false];
        $blocks = $this->blocks($view->children, $columns);

        return ['columns' => $columns, 'blocks' => $blocks, 'hours' => $this->hours($view)];
    }

    /**
     * @param list<NodeView>                                                        $children
     * @param array{ects: bool, mccc: bool, hours: bool, dist: bool, te: bool} $columns
     *
     * @return list<array<string, mixed>>
     */
    private function blocks(array $children, array &$columns): array
    {
        $blocks = [];
        foreach ($children as $child) {
            if ($child->node->getType()->isTemporel()) {
                $blocks[] = [
                    'kind' => 'section',
                    'view' => $child,
                    'hours' => $this->hours($child),
                    'blocks' => $this->blocks($child->children, $columns),
                ];
                continue;
            }

            $rows = [];
            if ($child->children === []) {
                // carte sans descendant : elle est sa propre ligne
                $rows[] = $this->row($child, 0, false, $columns);
            } else {
                $this->rows($child->children, 0, $rows, $columns);
            }
            $this->scan($child, $columns);
            $blocks[] = [
                'kind' => 'card',
                'view' => $child,
                'hours' => $this->hours($child),
                'rows' => $rows,
            ];
        }

        return $blocks;
    }

    /**
     * @param list<NodeView>             $views
     * @param list<array<string, mixed>> $rows
     */
    private function rows(array $views, int $depth, array &$rows, array &$columns): void
    {
        foreach ($views as $v) {
            $group = $v->children !== [];
            $rows[] = $this->row($v, $depth, $group, $columns);
            if ($group) {
                $this->rows($v->children, $depth + 1, $rows, $columns);
            }
        }
    }

    /** @return array<string, mixed> */
    private function row(NodeView $v, int $depth, bool $group, array &$columns): array
    {
        $this->scan($v, $columns);

        return [
            'view' => $v,
            'depth' => $depth,
            'group' => $group,
            'hours' => $this->hours($v),
            'mccc' => $this->mcccStatus($v->node),
        ];
    }

    /** Colonnes à afficher : celles qu'au moins un nœud porte (ou renseigne, pour le distanciel et le TE). */
    private function scan(NodeView $v, array &$columns): void
    {
        $caps = $v->node->effectiveCapabilities();
        $columns['ects'] = $columns['ects'] || ($caps['ects'] ?? false);
        $columns['mccc'] = $columns['mccc'] || ($caps['mccc'] ?? false);
        $columns['hours'] = $columns['hours'] || ($caps['hours'] ?? false);
        $h = $this->hours($v);
        $columns['dist'] = $columns['dist'] || $h['dist']['total'] > 0;
        $columns['te'] = $columns['te'] || $h['te'] > 0;
    }

    /** null : le nœud ne porte pas de MCCC ; sinon empty | ok | invalid. */
    private function mcccStatus(TreeNode $node): ?string
    {
        if (!($node->effectiveCapabilities()['mccc'] ?? false)) {
            return null;
        }
        if (empty($this->values->value($node, 'mccc'))) {
            return 'empty';
        }
        foreach ($this->mccc->forNode($node) as $r) {
            if (!$r->valid) {
                return 'invalid';
            }
        }

        return 'ok';
    }

    /** @var array<string, array<string, mixed>> */
    private array $hoursCache = [];

    /**
     * Heures par lieu et modalité, remontées des descendants comme les agrégats de
     * MaquetteBuilder : somme des enfants, l'alternative la plus lourde pour un bloc de choix.
     *
     * @return array{pres: array<string, float>, dist: array<string, float>, te: float}
     */
    private function hours(NodeView $v): array
    {
        $id = $v->node->getId();
        if (isset($this->hoursCache[$id])) {
            return $this->hoursCache[$id];
        }

        $own = $this->own($v->node);
        if ($v->children === []) {
            return $this->hoursCache[$id] = $own;
        }

        $childHours = array_map(fn (NodeView $c) => $this->hours($c), $v->children);
        if ($v->node->isChoiceBloc()) {
            $heaviest = $childHours[0];
            foreach ($childHours as $h) {
                if ($h['pres']['total'] + $h['dist']['total'] > $heaviest['pres']['total'] + $heaviest['dist']['total']) {
                    $heaviest = $h;
                }
            }
            $sum = $own['pres']['total'] + $own['dist']['total'] > 0 ? $own : $heaviest;
        } else {
            $sum = $own;
            foreach ($childHours as $h) {
                foreach (array_keys(AttributeCatalog::HOUR_PLACES) as $p) {
                    foreach ($sum[$p] as $k => $_) {
                        $sum[$p][$k] += $h[$p][$k];
                    }
                }
                $sum['te'] += $h['te'];
            }
        }

        return $this->hoursCache[$id] = $sum;
    }

    /** @return array{pres: array<string, float>, dist: array<string, float>, te: float} */
    private function own(TreeNode $node): array
    {
        $raw = $this->values->value($node, 'hours');
        $raw = \is_array($raw) && !($raw['none'] ?? false) ? $raw : [];
        $out = ['te' => (float) ($raw['te'] ?? 0)];
        foreach (array_keys(AttributeCatalog::HOUR_PLACES) as $p) {
            $out[$p] = ['total' => 0.0];
            foreach (array_keys(AttributeCatalog::HOUR_MODALITIES) as $m) {
                $out[$p][$m] = (float) ($raw[$p][$m] ?? 0);
                $out[$p]['total'] += $out[$p][$m];
            }
        }

        return $out;
    }
}
