<?php

declare(strict_types=1);

namespace App\Tests\Formulaire\Sync;

use App\Formulaire\Sync\SyncStatus;

/** Report dans une copie des éléments choisis ; l'instantané n'avance que pour ce qui est traité. */
final class FormSyncTest extends SyncTestCase
{
    public function testApplyingUpstreamLabelUpdatesCopyAndBase(): void
    {
        $base = $this->base();
        $copy = $this->copyFor($base, 'L');
        $key = $this->fields($base)[0]->getKey();
        $base->setFieldSetting($key, ['label' => 'Nouveau libellé']);

        self::assertTrue($this->sync()->apply($copy, ['field:'.$key.':label'], []));

        self::assertSame('Nouveau libellé', $this->setting($copy, $key, 'label'));
        self::assertSame([], $this->diff()->diff($copy));
        self::assertNotNull($copy->getModifiedAt());
    }

    public function testAddedFieldIsGraftedWithParentSettings(): void
    {
        $base = $this->base();
        $copy = $this->copyFor($base, 'L');
        $new = $this->absentKey($base);
        $base->setCapabilities(array_merge($base->getCapabilities(), [$new => true]));

        $this->sync()->apply($copy, ['field:'.$new], []);

        self::assertTrue($copy->getCapabilities()[$new] ?? false);
        self::assertSame([], $this->diff()->diff($copy));
    }

    public function testRemovedFieldIsRemovedFromCopy(): void
    {
        $base = $this->base();
        $copy = $this->copyFor($base, 'L');
        $key = $this->fields($base)[0]->getKey();
        $base->setCapabilities(array_diff_key($base->getCapabilities(), [$key => true]));

        $this->sync()->apply($copy, ['field:'.$key], []);

        self::assertFalse($copy->getCapabilities()[$key] ?? false);
        self::assertSame([], $this->diff()->diff($copy));
    }

    public function testUnselectedItemStaysProposed(): void
    {
        $base = $this->base();
        $copy = $this->copyFor($base, 'L');
        [$a, $b] = $this->fields($base);
        $base->setFieldSetting($a->getKey(), ['label' => 'A2']);
        $base->setFieldSetting($b->getKey(), ['label' => 'B2']);

        $this->sync()->apply($copy, ['field:'.$a->getKey().':label'], []);

        $items = $this->diff()->diff($copy);
        self::assertCount(1, $items);
        self::assertSame('field:'.$b->getKey().':label', $items[0]->id);
    }

    public function testConflictKeepHereLeavesCopyAndIsNotProposedAgain(): void
    {
        [$copy, $key] = $this->conflict();

        $this->sync()->apply($copy, [], ['field:'.$key.':help' => 'here']);

        self::assertSame('aide du diplôme', $this->setting($copy, $key, 'help'));
        $items = $this->diff()->diff($copy);
        self::assertCount(1, $items);
        self::assertSame(SyncStatus::Local, $items[0]->status);
    }

    public function testConflictTakeParentWritesParentValue(): void
    {
        [$copy, $key] = $this->conflict();

        $this->sync()->apply($copy, [], ['field:'.$key.':help' => 'parent']);

        self::assertSame('aide du parent', $this->setting($copy, $key, 'help'));
        self::assertSame([], $this->diff()->diff($copy));
    }

    public function testConflictWithoutResolutionStaysConflict(): void
    {
        [$copy, $key] = $this->conflict();

        self::assertFalse($this->sync()->apply($copy, ['field:'.$key.':help'], []));

        self::assertSame(SyncStatus::Conflict, $this->item($this->diff()->diff($copy), 'field:'.$key.':help')->status);
    }

    public function testForcedRemovalOfLockedFieldIsIgnored(): void
    {
        $base = $this->base();
        $copy = $this->copyFor($base, 'L');
        $key = $this->fields($base)[0]->getKey();
        $copy->setLockedCapabilities([...$copy->getLockedCapabilities(), $key]);
        $base->setCapabilities(array_diff_key($base->getCapabilities(), [$key => true]));

        $this->sync()->apply($copy, ['field:'.$key], []);

        self::assertTrue($copy->getCapabilities()[$key]);
        self::assertNotNull($this->item($this->diff()->diff($copy), 'field:'.$key));
    }

    public function testSecondApplyWithoutParentChangeProposesNothing(): void
    {
        $base = $this->base();
        $copy = $this->copyFor($base, 'L');
        [$first, $second] = $this->fields($base);
        $base->setFieldSetting($first->getKey(), ['position' => $second->position + 1, 'label' => 'Déplacé']);
        $ids = array_map(static fn ($i) => $i->id, $this->diff()->diff($copy));

        $this->sync()->apply($copy, $ids, []);

        self::assertSame([], $this->diff()->diff($copy));
        self::assertFalse($this->sync()->apply($copy, $ids, []));
    }

    public function testCascadeTwoLevels(): void
    {
        $base = $this->base();
        $licence = $this->copyFor($base, 'L');
        $pro = $this->copyFor($licence, 'LP', 'essai_lp');
        $key = $this->fields($base)[0]->getKey();
        $base->setFieldSetting($key, ['label' => 'Depuis le modèle']);

        self::assertSame([], $this->diff()->diff($pro));
        $this->sync()->apply($licence, ['field:'.$key.':label'], []);

        $item = $this->item($this->diff()->diff($pro), 'field:'.$key.':label');
        self::assertSame(SyncStatus::Upstream, $item->status);
        self::assertSame('Depuis le modèle', $item->parent);
    }

    /** @return array{\App\Entity\NodeType, string} copie dont l'aide d'un champ a changé des deux côtés */
    private function conflict(): array
    {
        $base = $this->base();
        $copy = $this->copyFor($base, 'L');
        $key = $this->fields($base)[0]->getKey();
        $base->setFieldSetting($key, ['help' => 'aide du parent']);
        $copy->setFieldSetting($key, ['help' => 'aide du diplôme']);

        return [$copy, $key];
    }
}
