<?php

declare(strict_types=1);

namespace App\Tests\Formulaire\Sync;

use App\Entity\NodeType;
use App\Formulaire\Copy\MissingOriginFields;
use App\Formulaire\Sync\FormGaps;
use App\Formulaire\Sync\Gap;

/** Écarts : ce que le parent a et que la copie n'a pas (état actuel, sans historique). */
final class FormGapsTest extends SyncTestCase
{
    public function testFieldRemovedInCopyIsAGap(): void
    {
        $copy = $this->copyFor($this->base(), 'L');
        $key = $this->fields($copy)[0]->getKey();
        $copy->setCapabilities(array_diff_key($copy->getCapabilities(), [$key => true]));

        self::assertSame(['missing:'.$key], $this->ids($copy));
        self::assertSame(Gap::MISSING, $this->gaps()->gaps($copy)[0]->kind);
    }

    public function testFieldAddedOnlyInCopyIsNotAGap(): void
    {
        $copy = $this->copyFor($this->base(), 'L');
        $copy->setCapabilities(array_merge($copy->getCapabilities(), [$this->absentKey($copy) => true]));

        self::assertSame([], $this->ids($copy));
    }

    public function testRelabelledFieldIsNotAGap(): void
    {
        $copy = $this->copyFor($this->base(), 'L');
        $copy->setFieldSetting($this->fields($copy)[0]->getKey(), ['label' => 'Autre libellé', 'tab' => 'Ailleurs']);

        self::assertSame([], $this->ids($copy));
    }

    public function testRequiredLoosenedIsAGap(): void
    {
        $base = $this->base();
        $key = $this->free($base)[0];
        $base->setFieldSetting($key, ['required' => true]);
        $copy = $this->copyFor($base, 'L');
        $copy->setFieldSetting($key, ['required' => false]);

        self::assertSame(['required:'.$key], $this->ids($copy));
    }

    public function testPendingUpstreamAdditionIsNotRepeated(): void
    {
        $base = $this->base();
        $copy = $this->copyFor($base, 'L');
        $base->setCapabilities(array_merge($base->getCapabilities(), [$this->absentKey($base) => true]));

        self::assertSame([], $this->ids($copy));
    }

    public function testGapsSortedMostRecentFirst(): void
    {
        $base = $this->base();
        [$a, $b, $c] = array_map(static fn ($f) => $f->getKey(), \array_slice($this->fields($base), 0, 3));
        $base->setFieldSetting($a, ['since' => '2026-01-01']);
        $base->setFieldSetting($c, ['since' => '2026-06-01']);
        $copy = $this->copyFor($base, 'L');
        $copy->setCapabilities(array_diff_key($copy->getCapabilities(), [$a => true, $b => true, $c => true]));

        self::assertSame(['missing:'.$c, 'missing:'.$a, 'missing:'.$b], $this->ids($copy));
        self::assertSame('2026-06-01', $this->gaps()->gaps($copy)[0]->date);
    }

    public function testFixAddsMissingAndRequiresLoosenedIgnoresForged(): void
    {
        $base = $this->base();
        [$a, $b] = $this->free($base);
        $base->setFieldSetting($b, ['required' => true]);
        $copy = $this->copyFor($base, 'L');
        $copy->setCapabilities(array_diff_key($copy->getCapabilities(), [$a => true]));
        $copy->setFieldSetting($b, ['required' => false]);

        self::assertSame(2, $this->gaps()->fix($copy, ['missing:'.$a, 'required:'.$b, 'missing:inconnu']));
        self::assertSame([], $this->ids($copy));
    }

    public function testCopyWithoutOriginHasNoGap(): void
    {
        $copy = $this->copyFor($this->base(), 'L');
        $copy->setOrigin(null);

        self::assertSame([], $this->gaps()->gaps($copy));
    }

    /** @return list<string> champs hors socle (un champ du socle reste toujours obligatoire) */
    private function free(NodeType $form): array
    {
        return array_values(array_map(static fn ($f) => $f->getKey(), array_filter($this->fields($form), static fn ($f) => !$f->isLocked() && !$form->isCapabilityLocked($f->getKey()))));
    }

    /** @return list<string> */
    private function ids(NodeType $copy): array
    {
        return array_map(static fn (Gap $g) => $g->id(), $this->gaps()->gaps($copy));
    }

    private function gaps(): FormGaps
    {
        // service encore inutilisé ailleurs (retiré du conteneur de test) : construit à la main
        return new FormGaps($this->resolver(), static::getContainer()->get(MissingOriginFields::class), $this->diff());
    }
}
