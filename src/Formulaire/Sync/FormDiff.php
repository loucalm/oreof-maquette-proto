<?php

declare(strict_types=1);

namespace App\Formulaire\Sync;

use App\Entity\NodeType;

/**
 * Compare une copie à son parent avec trois états : parent actuel (P), instantané de la dernière synchro
 * (B, `syncBase`) et copie actuelle (C). P≠B et C=B : changé en amont ; P≠B, C≠B et C≠P : conflit ;
 * P=B et C≠B : changé ici seulement ; P≠B et C=P : déjà aligné (non listé).
 */
final class FormDiff
{
    /** Groupe des éléments qui ne sont pas des champs (socle, règles). */
    public const RULES_GROUP = 'regles';

    public function __construct(private readonly FormSnapshot $snapshots)
    {
    }

    /** @return list<SyncItem> */
    public function diff(NodeType $copy): array
    {
        $states = $this->states($copy);
        if (null === $states) {
            return [];
        }
        [$p, $b, $c, $parentSnap, $copySnap] = $states;

        $items = [];
        $presence = [];
        foreach (self::ids($p, $b, $c) as $id) {
            $status = self::status($id, $p, $b, $c);
            if (null === $status) {
                continue;
            }
            $items[$id] = $status;
            if (1 === substr_count($id, ':') && str_starts_with($id, 'field:')) {
                $presence[substr($id, 6)] = true;
            }
        }

        $out = [];
        foreach ($items as $id => $status) {
            $parts = explode(':', $id);
            $key = $parts[1] ?? '';
            // un champ ajouté ou retiré emporte ses réglages et son verrou : un seul élément
            if (isset($presence[$key]) && ('locked' === $parts[0] || ('field' === $parts[0] && \count($parts) > 2))) {
                continue;
            }
            $selectable = SyncStatus::Local !== $status
                && !('field' === $parts[0] && 2 === \count($parts) && !\array_key_exists($id, $p) && \array_key_exists('locked:'.$key, $c));
            $out[] = new SyncItem(
                $id,
                $status,
                $this->group($parts, $parentSnap, $copySnap),
                $this->label($parts, $parentSnap, $copySnap),
                $p[$id] ?? null,
                $b[$id] ?? null,
                $c[$id] ?? null,
                $selectable,
            );
        }

        return $out;
    }

    /** @return list<string> éléments déjà alignés : le parent les a changés, la copie a fait pareil */
    public function aligned(NodeType $copy): array
    {
        $states = $this->states($copy);
        if (null === $states) {
            return [];
        }
        [$p, $b, $c] = $states;

        return array_values(array_filter(
            self::ids($p, $b, $c),
            static fn (string $id) => !self::same($id, $p, $b) && self::same($id, $c, $p),
        ));
    }

    /** @return array{array<string, mixed>, array<string, mixed>, array<string, mixed>, array<string, mixed>, array<string, mixed>}|null */
    public function states(NodeType $copy): ?array
    {
        $origin = $copy->getOrigin();
        $base = $copy->getSyncBase();
        if (null === $origin || null === $base) {
            return null;
        }
        $parentSnap = $this->snapshots->take($origin);
        $copySnap = $this->snapshots->take($copy);
        [$p, $b, $c] = [FormSnapshot::flatten($parentSnap), FormSnapshot::flatten($base), FormSnapshot::flatten($copySnap)];
        // un champ ajouté ou retiré d'un côté ne doit pas faire « bouger » ses voisins : les rangs ne se
        // comparent qu'entre les champs présents dans les trois états
        $common = array_keys(array_filter(
            $copySnap['settings'],
            static fn (array $x, string $k) => isset($p['field:'.$k], $b['field:'.$k], $c['field:'.$k]),
            \ARRAY_FILTER_USE_BOTH,
        ));

        return [self::rerank($p, $parentSnap, $common), self::rerank($b, $base, $common), self::rerank($c, $copySnap, $common), $parentSnap, $copySnap];
    }

    /**
     * @param array<string, mixed> $flat
     * @param array<string, mixed> $snapshot
     * @param list<string>         $common
     *
     * @return array<string, mixed>
     */
    private static function rerank(array $flat, array $snapshot, array $common): array
    {
        $byTab = [];
        foreach ($common as $key) {
            if (isset($snapshot['settings'][$key])) {
                $byTab[$snapshot['settings'][$key]['tab'] ?? ''][$key] = (int) ($snapshot['settings'][$key]['position'] ?? 0);
            }
        }
        foreach (array_keys($flat) as $id) {
            if (str_ends_with($id, ':rank')) {
                unset($flat[$id]);
            }
        }
        foreach ($byTab as $positions) {
            asort($positions);
            foreach (array_keys($positions) as $rank => $key) {
                $flat['field:'.$key.':rank'] = $rank;
            }
        }

        return $flat;
    }

    /**
     * @param array<string, mixed> $p
     * @param array<string, mixed> $b
     * @param array<string, mixed> $c
     */
    public static function status(string $id, array $p, array $b, array $c): ?SyncStatus
    {
        $upstream = !self::same($id, $p, $b);
        $local = !self::same($id, $c, $b);

        return match (true) {
            $upstream && !$local => SyncStatus::Upstream,
            $upstream && $local && !self::same($id, $c, $p) => SyncStatus::Conflict,
            !$upstream && $local => SyncStatus::Local,
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    public static function same(string $id, array $a, array $b): bool
    {
        $inA = \array_key_exists($id, $a);

        return $inA === \array_key_exists($id, $b) && (!$inA || $a[$id] === $b[$id]);
    }

    /**
     * @param array<string, mixed> ...$states
     *
     * @return list<string>
     */
    public static function ids(array ...$states): array
    {
        $ids = [];
        foreach ($states as $state) {
            foreach (array_keys($state) as $id) {
                $ids[$id] = true;
            }
        }

        return array_map('strval', array_keys($ids));
    }

    /**
     * @param list<string>         $parts
     * @param array<string, mixed> $parentSnap
     * @param array<string, mixed> $copySnap
     */
    private function group(array $parts, array $parentSnap, array $copySnap): string
    {
        if ('field' !== $parts[0]) {
            return self::RULES_GROUP;
        }

        return (string) ($parentSnap['settings'][$parts[1]]['tab'] ?? $copySnap['settings'][$parts[1]]['tab'] ?? self::RULES_GROUP);
    }

    /**
     * @param list<string>         $parts
     * @param array<string, mixed> $parentSnap
     * @param array<string, mixed> $copySnap
     */
    private function label(array $parts, array $parentSnap, array $copySnap): string
    {
        if ('rule' === $parts[0]) {
            return $parts[1];
        }

        return (string) ($parentSnap['settings'][$parts[1]]['label'] ?? $copySnap['settings'][$parts[1]]['label'] ?? $parts[1]);
    }
}
