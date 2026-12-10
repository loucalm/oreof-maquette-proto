<?php

declare(strict_types=1);

namespace App\Formulaire\Sync;

use App\Diplome\Spec\CanvasEntry;
use App\Diplome\Spec\CanvasSpec;
use App\Entity\TypeDiplomeVersion;
use App\Formulaire\CanvasResolver;
use App\Formulaire\Copy\VersionFormsCopier;

/**
 * Compare les fiches Formation et Parcours d'une version à celles de son parent, avec les trois états
 * de `FormDiff` : présence d'une entrée, son libellé et son masquage, ordre des entrées communes.
 * Les entrées sont appariées par leur clé, que la recopie conserve.
 */
final class CanvasDiff
{
    public function __construct(
        private readonly CanvasResolver $canvas,
        private readonly VersionFormsCopier $versions,
    ) {
    }

    /** @return list<SyncItem> */
    public function diff(TypeDiplomeVersion $version): array
    {
        $out = [];
        foreach ($this->states($version) ?? [] as $fiche => [$p, $b, $c, $parent, $here]) {
            foreach (FormDiff::ids($p, $b, $c) as $id) {
                $status = FormDiff::status($id, $p, $b, $c);
                if (null === $status) {
                    continue;
                }
                $parts = explode(':', $id);
                // une entrée ajoutée ou retirée emporte ses réglages : un seul élément
                if (\count($parts) > 3 && null !== FormDiff::status($parts[0].':'.$parts[1].':'.$parts[2], $p, $b, $c)) {
                    continue;
                }
                $out[] = new SyncItem(
                    $id,
                    $status,
                    $fiche,
                    'order' === $parts[0] ? 'order' : $this->label($fiche, $parts[2], $parent, $here),
                    $p[$id] ?? null,
                    $b[$id] ?? null,
                    $c[$id] ?? null,
                    SyncStatus::Local !== $status,
                );
            }
        }

        return $out;
    }

    /** @return list<string> éléments que le parent a changés et que la version a déjà alignés */
    public function aligned(TypeDiplomeVersion $version): array
    {
        $out = [];
        foreach ($this->states($version) ?? [] as [$p, $b, $c]) {
            foreach (FormDiff::ids($p, $b, $c) as $id) {
                if (!FormDiff::same($id, $p, $b) && FormDiff::same($id, $c, $p)) {
                    $out[] = $id;
                }
            }
        }

        return $out;
    }

    /**
     * Par fiche : éléments aplatis du parent, de l'instantané, de la version, puis entrées du parent et de la version.
     *
     * @return array<string, array{array<string, mixed>, array<string, mixed>, array<string, mixed>, list<CanvasEntry>, list<CanvasEntry>}>|null
     */
    public function states(TypeDiplomeVersion $version): ?array
    {
        $base = $version->getCanvasSyncBase();
        if (null === $base) {
            return null;
        }
        $parentCanvas = $this->versions->parentCanvas($version);
        $canvas = $this->canvas->forConfig($version->config());
        $out = [];
        foreach (CanvasSpec::FORMATION_FICHES as $fiche) {
            $parent = $parentCanvas->entries($fiche);
            $here = $canvas->entries($fiche);
            $baseEntries = array_map(CanvasEntry::fromArray(...), $base[$fiche] ?? []);
            [$p, $b, $c] = self::flatten($fiche, $parent, $baseEntries, $here);
            $out[$fiche] = [$p, $b, $c, $parent, $here];
        }

        return $out;
    }

    /**
     * @param list<CanvasEntry> $parent
     * @param list<CanvasEntry> $base
     * @param list<CanvasEntry> $here
     *
     * @return array{array<string, mixed>, array<string, mixed>, array<string, mixed>}
     */
    public static function flatten(string $fiche, array $parent, array $base, array $here): array
    {
        $keys = static fn (array $entries) => array_map(static fn (CanvasEntry $e) => $e->key, $entries);
        $common = array_intersect($keys($parent), $keys($base), $keys($here));
        $one = static function (array $entries) use ($fiche, $common, $keys): array {
            $flat = [];
            foreach ($entries as $e) {
                $flat['entry:'.$fiche.':'.$e->key] = true;
                $flat['entry:'.$fiche.':'.$e->key.':label'] = $e->label;
                $flat['entry:'.$fiche.':'.$e->key.':hidden'] = $e->hidden;
            }
            $flat['order:'.$fiche] = array_values(array_intersect($keys($entries), $common));

            return $flat;
        };

        return [$one($parent), $one($base), $one($here)];
    }

    /**
     * @param list<CanvasEntry> $parent
     * @param list<CanvasEntry> $here
     */
    private function label(string $fiche, string $key, array $parent, array $here): string
    {
        foreach ([...$parent, ...$here] as $e) {
            if ($e->key === $key) {
                return $this->canvas->label($fiche, $e);
            }
        }

        return $key;
    }
}
