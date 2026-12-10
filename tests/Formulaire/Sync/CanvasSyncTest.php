<?php

declare(strict_types=1);

namespace App\Tests\Formulaire\Sync;

use App\Diplome\NextVersionCreator;
use App\Diplome\Spec\CanvasEntry;
use App\Diplome\Spec\CanvasSpec;
use App\Entity\NodeType;
use App\Entity\TypeDiplomeVersion;
use App\Formulaire\CanvasResolver;
use App\Formulaire\Copy\VersionFormsCopier;
use App\Formulaire\Editor\CanvasEditor;
use App\Formulaire\Editor\NewFormCreator;
use App\Formulaire\Sync\CanvasDiff;
use App\Formulaire\Sync\CanvasSync;
use App\Formulaire\Sync\SyncStatus;

/** Fiches d'une version face à celles de son parent : formulaires ajoutés, retirés, masqués, ordre. */
final class CanvasSyncTest extends SyncTestCase
{
    private const F = CanvasSpec::FORMATION;

    public function testNoChangeGivesNothing(): void
    {
        self::assertSame([], $this->canvasDiff()->diff($this->version('L')));
    }

    public function testFormAddedToParentFicheIsUpstream(): void
    {
        $key = $this->addToBase();

        $items = $this->canvasDiff()->diff($this->version('L'));

        self::assertCount(1, $items);
        self::assertSame('entry:'.self::F.':'.$key, $items[0]->id);
        self::assertSame(SyncStatus::Upstream, $items[0]->status);
        self::assertSame(self::F, $items[0]->group);
    }

    public function testEntryHiddenInParentIsUpstream(): void
    {
        $key = $this->hideableKey();
        $this->editor()->setHidden(null, self::F, $key, true);

        $items = $this->canvasDiff()->diff($this->version('L'));

        self::assertCount(1, $items);
        self::assertSame('entry:'.self::F.':'.$key.':hidden', $items[0]->id);
        self::assertTrue($items[0]->parent);
    }

    public function testOrderChangedInParentIsOneItem(): void
    {
        $this->editor()->move(null, self::F, $this->keys(null)[0], CanvasEditor::DOWN);

        $items = $this->canvasDiff()->diff($this->version('L'));

        self::assertCount(1, $items);
        self::assertSame('order:'.self::F, $items[0]->id);
        self::assertSame(SyncStatus::Upstream, $items[0]->status);
    }

    public function testOrderChangedBothSidesIsConflict(): void
    {
        $version = $this->version('L');
        $this->editor()->move(null, self::F, $this->keys(null)[0], CanvasEditor::DOWN);
        $this->editor()->move($version, self::F, $this->keys($version)[2], CanvasEditor::DOWN);

        self::assertSame(SyncStatus::Conflict, $this->item($this->canvasDiff()->diff($version), 'order:'.self::F)->status);
    }

    public function testEntryAddedOnlyInVersionIsLocal(): void
    {
        $version = $this->version('L');
        $key = $this->entryKey(static::getContainer()->get(NewFormCreator::class)->create(self::F, $version));

        $items = $this->canvasDiff()->diff($version);

        self::assertCount(1, $items);
        self::assertSame('entry:'.self::F.':'.$key, $items[0]->id);
        self::assertSame(SyncStatus::Local, $items[0]->status);
    }

    public function testAddedFormIsCopiedAndInsertedAfterPrevious(): void
    {
        $version = $this->version('L');
        $key = $this->addToBase();
        $parentKeys = $this->keys(null);
        $previous = $parentKeys[array_search($key, $parentKeys, true) - 1];

        self::assertTrue($this->canvasSync()->apply($version, ['entry:'.self::F.':'.$key], []));
        $this->em->flush();

        $keys = $this->keys($version);
        self::assertSame($previous, $keys[array_search($key, $keys, true) - 1]);
        $form = $this->formOf($version, $key);
        self::assertSame($version, $form->getOwnerVersion());
        self::assertSame($this->formOf(null, $key), $form->getOrigin());
        self::assertSame([], $this->canvasDiff()->diff($version));
    }

    public function testAddedFormWithoutPreviousGoesLast(): void
    {
        $version = $this->version('L');
        $key = $this->addToBase();
        $parentKeys = $this->keys(null);
        $previous = $parentKeys[array_search($key, $parentKeys, true) - 1];
        $this->editor()->remove($version, self::F, $previous);

        $this->canvasSync()->apply($version, ['entry:'.self::F.':'.$key], []);

        $keys = $this->keys($version);
        self::assertSame($key, end($keys));
    }

    public function testRemovedEntryLeavesCopyInDatabase(): void
    {
        $version = $this->version('L');
        $key = $this->removableKey();
        $copy = $this->formOf($version, $key);
        $this->editor()->remove(null, self::F, $key);

        $this->canvasSync()->apply($version, ['entry:'.self::F.':'.$key], []);
        $this->em->flush();

        self::assertNotContains($key, $this->keys($version));
        self::assertNotNull($this->em->find(NodeType::class, $copy->getId()));
        self::assertSame([], $this->canvasDiff()->diff($version));
    }

    public function testOrderAppliedKeepsOwnEntries(): void
    {
        $version = $this->version('L');
        $own = $this->entryKey(static::getContainer()->get(NewFormCreator::class)->create(self::F, $version));
        $this->editor()->move(null, self::F, $this->keys(null)[0], CanvasEditor::DOWN);

        $this->canvasSync()->apply($version, ['order:'.self::F], []);

        $mine = $this->keys($version);
        self::assertContains($own, $mine);
        self::assertSame(
            array_values(array_intersect($this->keys(null), $mine)),
            array_values(array_diff($mine, [$own])),
        );
        $items = $this->canvasDiff()->diff($version);
        self::assertCount(1, $items);
        self::assertSame(SyncStatus::Local, $items[0]->status);
    }

    public function testCascadeNewFormReachesGrandChildAfterChildApplies(): void
    {
        $licence = $this->version('L');
        $next = static::getContainer()->get(NextVersionCreator::class)->create($licence->getTypeDiplome());
        $key = $this->addToBase();

        self::assertSame([], $this->canvasDiff()->diff($next));
        $this->canvasSync()->apply($licence, ['entry:'.self::F.':'.$key], []);
        $this->em->flush();

        $item = $this->item($this->canvasDiff()->diff($next), 'entry:'.self::F.':'.$key);
        self::assertSame(SyncStatus::Upstream, $item->status);
        $this->canvasSync()->apply($next, [$item->id], []);
        $this->em->flush();
        self::assertSame($this->formOf($licence, $key), $this->formOf($next, $key)->getOrigin());
    }

    private function addToBase(): string
    {
        return $this->entryKey(static::getContainer()->get(NewFormCreator::class)->create(self::F, null));
    }

    /** `fiche:entrée` rendu par l'éditeur → clé de l'entrée */
    private function entryKey(string $view): string
    {
        return explode(':', $view, 2)[1];
    }

    /** @return list<string> */
    private function keys(?TypeDiplomeVersion $version): array
    {
        return array_map(static fn (CanvasEntry $e) => $e->key, $this->resolverCanvas()->forConfig($version?->config())->entries(self::F));
    }

    private function formOf(?TypeDiplomeVersion $version, string $key): NodeType
    {
        $entry = $this->resolverCanvas()->forConfig($version?->config())->entry(self::F, $key);

        return $this->resolverCanvas()->form($entry);
    }

    private function hideableKey(): string
    {
        foreach ($this->resolverCanvas()->forConfig(null)->entries(self::F) as $e) {
            if (!$e->hidden && $this->editor()->hideable(self::F, $e)) {
                return $e->key;
            }
        }
        self::fail('aucune entrée masquable');
    }

    private function removableKey(): string
    {
        foreach ($this->resolverCanvas()->forConfig(null)->entries(self::F) as $e) {
            if (!$e->isBuiltin()) {
                return $e->key;
            }
        }
        self::fail('aucun formulaire');
    }

    private function editor(): CanvasEditor
    {
        return static::getContainer()->get(CanvasEditor::class);
    }

    private function resolverCanvas(): CanvasResolver
    {
        return static::getContainer()->get(CanvasResolver::class);
    }

    private function canvasDiff(): CanvasDiff
    {
        return new CanvasDiff($this->resolverCanvas(), static::getContainer()->get(VersionFormsCopier::class));
    }

    private function canvasSync(): CanvasSync
    {
        return new CanvasSync($this->canvasDiff(), $this->resolverCanvas(), $this->copier());
    }
}
