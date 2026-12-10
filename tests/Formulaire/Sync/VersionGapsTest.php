<?php

declare(strict_types=1);

namespace App\Tests\Formulaire\Sync;

use App\Diplome\Spec\CanvasSpec;
use App\Formulaire\CanvasResolver;
use App\Formulaire\Editor\CanvasEditor;
use App\Formulaire\Sync\VersionSync;

/** Écarts d'une version : fiches et formulaires copiés réunis, reprise par ids préfixés. */
final class VersionGapsTest extends SyncTestCase
{
    public function testGapCountsAggregateFormsAndFichesAndFixRoutesPrefixedIds(): void
    {
        $version = $this->version('L');
        $sync = static::getContainer()->get(VersionSync::class);
        $form = $sync->forms($version)[0];
        $field = $this->fields($form)[0]->getKey();
        $form->setCapabilities(array_diff_key($form->getCapabilities(), [$field => true]));
        $canvas = static::getContainer()->get(CanvasResolver::class);
        $entry = null;
        foreach ($canvas->forConfig($version->config())->entries(CanvasSpec::FORMATION) as $e) {
            if (!$e->isBuiltin() && $canvas->form($e) !== $form) {
                $entry = $e->key;
            }
        }
        static::getContainer()->get(CanvasEditor::class)->remove($version, CanvasSpec::FORMATION, $entry);
        $this->em->flush();

        self::assertSame(1, $sync->formGapCount($form));
        self::assertSame(2, $sync->gapCount($version));
        $gaps = $sync->gaps($version);
        self::assertCount(1, $gaps['fiches']);
        self::assertCount(1, $gaps['forms'][$form->getKey()]);

        $fixed = $sync->fixGaps($version, [
            VersionSync::FICHES.'|entry:'.CanvasSpec::FORMATION.':'.$entry,
            $form->getKey().'|missing:'.$field,
            'inconnu|missing:'.$field,
        ]);

        self::assertSame(2, $fixed);
        self::assertSame(0, $sync->gapCount($version));
        $descendant = array_values(array_filter($sync->descendants($form->getOrigin()), static fn ($d) => $d['form'] === $form))[0];
        self::assertSame(0, $descendant['gaps']);
    }
}
