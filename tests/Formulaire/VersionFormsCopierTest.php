<?php

declare(strict_types=1);

namespace App\Tests\Formulaire;

use App\Diplome\NextVersionCreator;
use App\Diplome\Spec\CanvasSpec;
use App\Entity\NodeType;
use App\Entity\TypeDiplome;
use App\Entity\TypeDiplomeVersion;
use App\Formulaire\CanvasResolver;
use App\Formulaire\Copy\VersionFormsCopier;
use App\Repository\NodeTypeRepository;
use App\Tests\Support\DatabaseTestCase;

/** Chaque version de type de diplôme possède ses propres copies de formulaires. */
final class VersionFormsCopierTest extends DatabaseTestCase
{
    public function testCanvasAndElementFormsPointToOwnCopies(): void
    {
        $version = $this->version('L');

        foreach ($this->canvasForms($version) as $form) {
            self::assertSame($version, $form->getOwnerVersion(), $form->getKey());
        }
        $config = $version->config();
        $levelKeys = array_values(array_unique(array_map(static fn ($l) => $l->typeKey, $config->structure->levels)));
        self::assertNotEmpty($levelKeys);
        foreach ($levelKeys as $typeKey) {
            $form = $this->types()->findOneByKey((string) $config->elementFormFor($typeKey));
            self::assertNotNull($form, $typeKey);
            self::assertSame($version, $form->getOwnerVersion());
            self::assertSame($typeKey, $form->getOrigin()?->getKey());
        }
    }

    public function testFicheMatiereFormIsNotCopied(): void
    {
        $canvas = static::getContainer()->get(CanvasResolver::class)->forConfig($this->version('L')->config());
        foreach ($canvas->entries(CanvasSpec::FICHE_MATIERE) as $entry) {
            self::assertFalse((bool) $this->types()->findOneByKey((string) $entry->form)?->isCopy());
        }
    }

    public function testRunningTwiceCopiesOnce(): void
    {
        $version = $this->version('L');
        $count = \count($this->types()->findCopiesOf($version));
        static::getContainer()->get(VersionFormsCopier::class)->copyVersion($version);

        self::assertSame($count, \count($this->types()->findCopiesOf($version)));
    }

    public function testNextVersionCopiesPreviousCopies(): void
    {
        $previous = $this->version('L');
        $next = static::getContainer()->get(NextVersionCreator::class)->create($previous->getTypeDiplome());

        $previousForms = $this->canvasForms($previous);
        $nextForms = $this->canvasForms($next);
        self::assertCount(\count($previousForms), $nextForms);
        foreach ($nextForms as $i => $form) {
            self::assertSame($next, $form->getOwnerVersion());
            self::assertSame($previousForms[$i], $form->getOrigin());
        }
    }

    public function testCopyVersionStoresParentCanvasAsSyncBase(): void
    {
        $version = $this->version('L');
        $base = static::getContainer()->get(CanvasResolver::class)->forConfig(null);

        self::assertNull($version->getParentVersion());
        foreach (CanvasSpec::FORMATION_FICHES as $fiche) {
            self::assertSame(
                array_map(static fn ($e) => $e->toArray(), $base->entries($fiche)),
                $version->getCanvasSyncBase()[$fiche],
            );
        }
        self::assertNotNull($version->getCanvasSyncedAt());
    }

    public function testNextVersionHasPreviousAsParent(): void
    {
        $previous = $this->version('L');
        $next = static::getContainer()->get(NextVersionCreator::class)->create($previous->getTypeDiplome());

        self::assertSame($previous, $next->getParentVersion());
        $parentCanvas = static::getContainer()->get(CanvasResolver::class)->forConfig($previous->config());
        self::assertSame(
            array_map(static fn ($e) => $e->toArray(), $parentCanvas->entries(CanvasSpec::FORMATION)),
            $next->getCanvasSyncBase()[CanvasSpec::FORMATION],
        );
    }

    /** @return list<NodeType> formulaires des entrées des fiches formation et parcours, dans l'ordre */
    private function canvasForms(TypeDiplomeVersion $version): array
    {
        $resolver = static::getContainer()->get(CanvasResolver::class);
        $canvas = $resolver->forConfig($version->config());
        $out = [];
        foreach (CanvasSpec::FORMATION_FICHES as $fiche) {
            foreach ($canvas->entries($fiche) as $entry) {
                if (!$entry->isBuiltin() && null !== ($form = $resolver->form($entry))) {
                    $out[] = $form;
                }
            }
        }
        self::assertNotEmpty($out);

        return $out;
    }

    private function version(string $key): TypeDiplomeVersion
    {
        return $this->em->getRepository(TypeDiplome::class)->findOneBy(['key' => $key])->latestVersion();
    }

    private function types(): NodeTypeRepository
    {
        $repo = static::getContainer()->get(NodeTypeRepository::class);
        $repo->reset();

        return $repo;
    }
}
