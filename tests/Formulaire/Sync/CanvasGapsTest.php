<?php

declare(strict_types=1);

namespace App\Tests\Formulaire\Sync;

use App\Diplome\Spec\CanvasEntry;
use App\Diplome\Spec\CanvasSpec;
use App\Entity\TypeDiplomeVersion;
use App\Formulaire\CanvasResolver;
use App\Formulaire\Copy\VersionFormsCopier;
use App\Formulaire\Editor\CanvasEditor;
use App\Formulaire\Editor\NewFormCreator;
use App\Formulaire\Sync\CanvasDiff;
use App\Formulaire\Sync\CanvasGaps;
use App\Formulaire\Sync\CanvasSync;
use App\Formulaire\Sync\Gap;
use App\Repository\NodeTypeRepository;

/** Entrées des fiches du parent absentes des fiches d'une version. */
final class CanvasGapsTest extends SyncTestCase
{
    private const F = CanvasSpec::FORMATION;

    public function testEntryRemovedFromChildIsAGap(): void
    {
        $version = $this->version('L');
        $key = $this->removableKey();
        $this->editor()->remove($version, self::F, $key);

        $gaps = $this->gaps()->gaps($version);

        self::assertSame(['entry:'.self::F.':'.$key], array_map(static fn (Gap $g) => $g->id(), $gaps));
        self::assertSame(Gap::ENTRY, $gaps[0]->kind);
        self::assertNotSame('', $gaps[0]->label);
    }

    public function testEntryOnlyInChildIsNotAGap(): void
    {
        $version = $this->version('L');
        static::getContainer()->get(NewFormCreator::class)->create(self::F, $version);

        self::assertSame([], $this->gaps()->gaps($version));
    }

    public function testPendingParentEntryIsNotRepeated(): void
    {
        static::getContainer()->get(NewFormCreator::class)->create(self::F, null);

        self::assertSame([], $this->gaps()->gaps($this->version('L')));
    }

    public function testFixAddsEntryBackWithItsCopiedForm(): void
    {
        $version = $this->version('L');
        $key = $this->removableKey();
        $copy = $this->resolverCanvas()->form($this->resolverCanvas()->forConfig($version->config())->entry(self::F, $key));
        $this->editor()->remove($version, self::F, $key);
        $this->em->flush();

        self::assertSame(1, $this->gaps()->fix($version, ['entry:'.self::F.':'.$key, 'entry:'.self::F.':inconnue']));
        $this->em->flush();

        self::assertContains($key, array_map(static fn (CanvasEntry $e) => $e->key, $this->resolverCanvas()->forConfig($version->config())->entries(self::F)));
        $form = $this->resolverCanvas()->form($this->resolverCanvas()->forConfig($version->config())->entry(self::F, $key));
        self::assertSame($copy->getId(), $form->getId(), 'la copie restée en base est réutilisée');
        self::assertSame([], $this->gaps()->gaps($version));
    }

    public function testVersionWithoutSyncBaseHasNoGap(): void
    {
        $version = $this->version('L');
        $this->editor()->remove($version, self::F, $this->removableKey());
        $version->setCanvasSyncBase(null);

        self::assertSame([], $this->gaps()->gaps($version));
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

    private function gaps(): CanvasGaps
    {
        $diff = new CanvasDiff($this->resolverCanvas(), static::getContainer()->get(VersionFormsCopier::class));

        return new CanvasGaps($diff, $this->resolverCanvas(), new CanvasSync($diff, $this->resolverCanvas(), $this->copier()), static::getContainer()->get(NodeTypeRepository::class));
    }
}
