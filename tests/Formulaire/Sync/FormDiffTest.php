<?php

declare(strict_types=1);

namespace App\Tests\Formulaire\Sync;

use App\Formulaire\Sync\SyncStatus;

/** Comparaison à trois états : parent actuel, instantané à la copie, copie actuelle. */
final class FormDiffTest extends SyncTestCase
{
    public function testNoChangeGivesNothing(): void
    {
        $copy = $this->copyFor($this->base(), 'L');

        self::assertSame([], $this->diff()->diff($copy));
    }

    public function testLabelChangedInParentIsUpstream(): void
    {
        $base = $this->base();
        $copy = $this->copyFor($base, 'L');
        $key = $this->fields($base)[0]->getKey();
        $old = $this->setting($base, $key, 'label');
        $base->setFieldSetting($key, ['label' => 'Nouveau libellé']);

        $items = $this->diff()->diff($copy);

        self::assertCount(1, $items);
        $item = $this->item($items, 'field:'.$key.':label');
        self::assertSame(SyncStatus::Upstream, $item->status);
        self::assertSame('Nouveau libellé', $item->parent);
        self::assertSame($old, $item->here);
        self::assertSame($old, $item->base);
        self::assertTrue($item->selectable);
        self::assertSame($this->setting($base, $key, 'tab'), $item->group);
    }

    public function testFieldAddedToParentIsOneUpstreamItem(): void
    {
        $base = $this->base();
        $copy = $this->copyFor($base, 'L');
        $new = $this->absentKey($base);
        $base->setCapabilities(array_merge($base->getCapabilities(), [$new => true]));

        $items = $this->diff()->diff($copy);

        self::assertCount(1, $items);
        self::assertSame('field:'.$new, $items[0]->id);
        self::assertSame(SyncStatus::Upstream, $items[0]->status);
        self::assertTrue($items[0]->parent);
        self::assertNull($items[0]->here);
    }

    public function testFieldAddedOrRemovedMidTabDoesNotMoveItsNeighbours(): void
    {
        $base = $this->base();
        $copy = $this->copyFor($base, 'L');
        $first = $this->fields($base)[0];
        $new = $this->absentKey($base);
        $base->setCapabilities(array_merge($base->getCapabilities(), [$new => true]));
        $base->setFieldSetting($new, ['tab' => $first->tab, 'position' => $first->position + 1]);
        $removed = $this->fields($copy)[0]->getKey();
        $copy->setCapabilities(array_diff_key($copy->getCapabilities(), [$removed => true]));

        $ids = array_map(static fn ($i) => $i->id, $this->diff()->diff($copy));
        sort($ids);

        self::assertSame(['field:'.$new, 'field:'.$removed], $ids);
    }

    public function testSameSettingChangedBothSidesIsConflict(): void
    {
        $base = $this->base();
        $copy = $this->copyFor($base, 'L');
        $key = $this->fields($base)[0]->getKey();
        $base->setFieldSetting($key, ['help' => 'aide du parent']);
        $copy->setFieldSetting($key, ['help' => 'aide du diplôme']);

        $item = $this->item($this->diff()->diff($copy), 'field:'.$key.':help');

        self::assertSame(SyncStatus::Conflict, $item->status);
        self::assertSame('aide du parent', $item->parent);
        self::assertSame('aide du diplôme', $item->here);
    }

    public function testChangedOnlyInCopyIsLocal(): void
    {
        $base = $this->base();
        $copy = $this->copyFor($base, 'L');
        $key = $this->fields($base)[0]->getKey();
        $copy->setFieldSetting($key, ['label' => 'Libellé du diplôme']);

        $items = $this->diff()->diff($copy);

        self::assertCount(1, $items);
        self::assertSame(SyncStatus::Local, $items[0]->status);
        self::assertFalse($items[0]->selectable);
    }

    public function testSameChangeBothSidesIsAlignedNotListed(): void
    {
        $base = $this->base();
        $copy = $this->copyFor($base, 'L');
        $key = $this->fields($base)[0]->getKey();
        $base->setFieldSetting($key, ['label' => 'Même']);
        $copy->setFieldSetting($key, ['label' => 'Même']);

        self::assertSame([], $this->diff()->diff($copy));
        self::assertSame(['field:'.$key.':label'], $this->diff()->aligned($copy));
    }

    public function testRemovalOfLockedFieldIsNotSelectable(): void
    {
        $base = $this->base();
        $copy = $this->copyFor($base, 'L');
        $key = $this->fields($base)[0]->getKey();
        $copy->setLockedCapabilities([...$copy->getLockedCapabilities(), $key]);
        $base->setCapabilities(array_diff_key($base->getCapabilities(), [$key => true]));

        $item = $this->item($this->diff()->diff($copy), 'field:'.$key);

        self::assertSame(SyncStatus::Upstream, $item->status);
        self::assertNull($item->parent);
        self::assertFalse($item->selectable);
    }

    public function testCopyWithoutOriginGivesNothing(): void
    {
        $base = $this->base();
        $copy = $this->copyFor($base, 'L');
        $base->setFieldSetting($this->fields($base)[0]->getKey(), ['label' => 'Autre']);
        $copy->setOrigin(null);

        self::assertSame([], $this->diff()->diff($copy));
    }

    public function testReorderInParentIsRankUpstream(): void
    {
        $base = $this->base();
        $copy = $this->copyFor($base, 'L');
        [$first, $second] = $this->twoInSameTab($base);
        $base->setFieldSetting($first->getKey(), ['position' => $second->position + 1]);

        $items = $this->diff()->diff($copy);

        $ids = array_map(static fn ($i) => $i->id, $items);
        self::assertContains('field:'.$first->getKey().':rank', $ids);
        foreach ($items as $item) {
            self::assertSame(SyncStatus::Upstream, $item->status);
        }
    }

    /** @return array{\App\Formulaire\ResolvedField, \App\Formulaire\ResolvedField} deux champs consécutifs d'un même onglet */
    private function twoInSameTab(\App\Entity\NodeType $form): array
    {
        $fields = $this->fields($form);
        for ($i = 0; $i < \count($fields) - 1; ++$i) {
            if ($fields[$i]->tab === $fields[$i + 1]->tab) {
                return [$fields[$i], $fields[$i + 1]];
            }
        }
        self::fail('pas deux champs dans le même onglet');
    }
}
