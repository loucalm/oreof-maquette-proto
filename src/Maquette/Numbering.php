<?php

declare(strict_types=1);

namespace App\Maquette;

/**
 * Numérotation hiérarchique calculée des nœuds (« Année 1 », « UE 1.1 »,
 * « EC 1.1.a »…). Référence recalculée à chaque rendu, jamais stockée.
 *
 * Règle : la référence d'un nœud numéroté = référence du plus proche ANCÊTRE
 * numéroté + « . » + indice 1-based parmi les nœuds de même type de ce même
 * contexte (dans l'ordre de l'arbre). Les types non numérotés sont transparents :
 * leurs enfants héritent du contexte du parent numéroté. Un type numéroté peut
 * aussi être en comptage global (NodeType::globalNumbering) : son indice est
 * alors un compteur continu sur tout l'arbre, sans préfixe du parent (ex.
 * Semestre 1, 2, 3, 4… même réparti sur plusieurs années) — ses propres enfants
 * se préfixent malgré tout de sa référence, comme pour un nœud contextuel.
 * Le style de l'indice (décimal / alpha / romain) vient de NodeType::numberStyle, sauf si la version du
 * diplôme en fixe un autre pour ce niveau (`$styles`, cf. LevelSpec::numberStyle).
 */
final class Numbering
{
    /** @var array<string, string> formats propres au diplôme pendant apply() */
    private array $styles = [];

    /**
     * Renseigne NodeView::ref pour tout l'arbre.
     *
     * Chaque parcours numérote son contenu pour lui-même, à partir de sa période de début : un parcours qui commence
     * en 2e année (`periodeDebut` = 2) a une « Année 2 » et, avec 2 semestres par année, des semestres 3, 4…
     *
     * @param list<NodeView>     $roots
     * @param array<string, int> $startAt   typeKey → premier indice (défaut 1 ; LP : semestre à 5)
     * @param array<string, int> $perPeriod typeKey → nombre de nœuds de ce type par période (1 pour le premier niveau,
     *                                      2 pour les semestres d'une année…), pour décaler un parcours qui commence plus tard
     * @param array<string, string> $styles typeKey → format des numéros propre au diplôme (sinon celui du type)
     */
    public function apply(array $roots, array $startAt = [], array $perPeriod = [], array $styles = []): void
    {
        /** @var array<string, int> $counters clé "refParent|typeKey" → compteur */
        $counters = [];
        $this->styles = $styles;
        $this->walk($roots, '', $counters, $startAt, $perPeriod);
    }

    /**
     * @param list<NodeView>       $views
     * @param array<string, int>   $counters
     * @param array<string, int>   $startAt
     * @param array<string, int>   $perPeriod
     */
    private function walk(array $views, string $parentRef, array &$counters, array $startAt, array $perPeriod): void
    {
        foreach ($views as $view) {
            if ($view->node->isParcours()) {
                // compteurs propres au parcours, décalés de sa période de début
                $offset = $view->node->getPeriodeDebut() - 1;
                $shifted = $startAt;
                foreach ($perPeriod as $key => $count) {
                    $shifted[$key] = ($startAt[$key] ?? 1) + $offset * $count;
                }
                $own = [];
                $this->walk($view->children, $parentRef, $own, $shifted, $perPeriod);
                continue;
            }
            $type = $view->node->getType();
            if ($type->isNumbered() && $type->isGlobalNumbering()) {
                $key = '__global__|'.$type->getKey();
                $n = ($counters[$key] = ($counters[$key] ?? 0) + 1) + ($startAt[$type->getKey()] ?? 1) - 1;
                $view->ref = $this->format($n, $this->styles[$type->getKey()] ?? $type->getNumberStyle());
                $childRef = $view->ref;
            } elseif ($type->isNumbered()) {
                $key = $parentRef.'|'.$type->getKey();
                $n = ($counters[$key] = ($counters[$key] ?? 0) + 1) + ($startAt[$type->getKey()] ?? 1) - 1;
                $idx = $this->format($n, $this->styles[$type->getKey()] ?? $type->getNumberStyle());
                $view->ref = $parentRef === '' ? $idx : $parentRef.'.'.$idx;
                $childRef = $view->ref;
            } else {
                $childRef = $parentRef;
            }
            $this->walk($view->children, $childRef, $counters, $startAt, $perPeriod);
        }
    }

    public function format(int $n, string $style): string
    {
        return match ($style) {
            'alpha' => $this->alpha($n),
            'alpha_upper' => strtoupper($this->alpha($n)),
            'roman' => $this->roman($n),
            default => (string) $n,
        };
    }

    /** 1 → a, 26 → z, 27 → aa (base 26 bijective). */
    private function alpha(int $n): string
    {
        $s = '';
        while ($n > 0) {
            $n--;
            $s = chr(97 + $n % 26).$s;
            $n = intdiv($n, 26);
        }

        return $s !== '' ? $s : 'a';
    }

    private function roman(int $n): string
    {
        if ($n <= 0) {
            return (string) $n;
        }
        $map = [1000 => 'm', 900 => 'cm', 500 => 'd', 400 => 'cd', 100 => 'c', 90 => 'xc', 50 => 'l', 40 => 'xl', 10 => 'x', 9 => 'ix', 5 => 'v', 4 => 'iv', 1 => 'i'];
        $out = '';
        foreach ($map as $v => $sym) {
            while ($n >= $v) {
                $out .= $sym;
                $n -= $v;
            }
        }

        return $out;
    }
}
