<?php

declare(strict_types=1);

namespace App\Tests\Formulaire;

use App\Entity\NodeType;
use App\Entity\TypeDiplome;
use App\Entity\TypeDiplomeVersion;
use App\Formulaire\Copy\FormCopier;
use App\Formulaire\FormResolver;
use App\Formulaire\Sync\FormSnapshot;
use App\Formulaire\ResolvedField;
use App\Repository\NodeTypeRepository;
use App\Tests\Support\DatabaseTestCase;

/** Copie à plat d'un formulaire : mêmes champs, réglages, socle et règles, sans lien vivant avec la source. */
final class FormCopierTest extends DatabaseTestCase
{
    public function testCopyHasSameFieldsSettingsSocleAndRules(): void
    {
        $src = $this->form('param_organisation_formation');
        $src->setLockedCapabilities([array_key_first($src->getCapabilities())]);
        $copy = $this->copier()->copy($src, $this->version('L'), 'essai');
        $this->em->flush();

        self::assertSame($this->snapshot($src), $this->snapshot($copy));
        self::assertSame($src->getLockedCapabilities(), $copy->getLockedCapabilities());
        self::assertCount(\count($src->getValidationRules()), $copy->getValidationRules());
        self::assertSame($src, $copy->getOrigin());
        self::assertSame($this->version('L'), $copy->getOwnerVersion());
        self::assertNotNull($copy->getCopiedAt());
        self::assertSame('param_organisation_formation__essai', $copy->getKey());
        self::assertSame($src->getScope(), $copy->getScope());
    }

    public function testCopyStoresParentSnapshotAsSyncBase(): void
    {
        $src = $this->form('param_organisation_formation');
        $copy = $this->copier()->copy($src, $this->version('L'), 'essai');
        $this->em->flush();

        self::assertSame((new FormSnapshot($this->resolver()))->take($src), $copy->getSyncBase());
        self::assertEquals($copy->getCopiedAt(), $copy->getSyncedAt());
    }

    public function testKeyIsUniqueAndDoesNotStackSuffixes(): void
    {
        $src = $this->form('param_organisation_formation');
        $first = $this->copier()->copy($src, $this->version('L'), 'essai');
        $this->em->flush();
        $second = $this->copier()->copy($src, $this->version('L'), 'essai');
        $ofCopy = $this->copier()->copy($first, $this->version('LP'), 'essai_lp');
        $this->em->flush();

        self::assertSame('param_organisation_formation__essai_2', $second->getKey());
        self::assertSame('param_organisation_formation__essai_lp', $ofCopy->getKey());
    }

    public function testSourceChangeDoesNotReachCopy(): void
    {
        $src = $this->form('param_organisation_formation');
        $key = array_key_first($src->getCapabilities());
        $before = $this->label($src, $key);
        $copy = $this->copier()->copy($src, $this->version('L'), 'essai');
        $this->em->flush();

        $src->setFieldSetting($key, ['label' => 'Changé dans la source']);
        $this->em->flush();

        self::assertSame($before, $this->label($copy, $key));
    }

    public function testElementCopyKeepsFlagCapabilitiesAndTheirLock(): void
    {
        $ec = $this->form('ec');
        $copy = $this->copier()->copy($ec, $this->version('L'), 'essai');
        $this->em->flush();

        self::assertTrue($copy->getCapabilities()['code'] ?? false);
        self::assertTrue($copy->getCapabilities()['mutualisable'] ?? false);
        self::assertTrue($copy->isCapabilityLocked('code'));
    }

    public function testSocleFieldsAreRequiredInCopy(): void
    {
        $src = $this->form('param_presentation_formation');
        $src->setFieldSetting('rythme', ['required' => false]);
        $src->setLockedCapabilities(['rythme']);
        $copy = $this->copier()->copy($src, $this->version('L'), 'essai');
        $this->em->flush();

        self::assertSame(true, $this->snapshot($copy)['rythme'][1]);
    }

    /** @return array<string, array{string, bool, string, int}> */
    private function snapshot(NodeType $form): array
    {
        $out = [];
        foreach ($this->resolver()->fields($form) as $f) {
            $out[$f->getKey()] = [$f->label, $f->required, $f->tab, $f->position];
        }

        return $out;
    }

    private function label(NodeType $form, string $key): ?string
    {
        foreach ($this->resolver()->fields($form) as $f) {
            if ($f->getKey() === $key) {
                return $f->label;
            }
        }

        return null;
    }

    private function form(string $key): NodeType
    {
        return static::getContainer()->get(NodeTypeRepository::class)->findOneByKey($key);
    }

    private function version(string $key): TypeDiplomeVersion
    {
        return $this->em->getRepository(TypeDiplome::class)->findOneBy(['key' => $key])->latestVersion();
    }

    private function resolver(): FormResolver
    {
        return static::getContainer()->get(FormResolver::class);
    }

    private function copier(): FormCopier
    {
        // service pas encore utilisé ailleurs (retiré du conteneur compilé) : construit avec ses dépendances réelles
        return new FormCopier(new FormSnapshot($this->resolver()), static::getContainer()->get(NodeTypeRepository::class), $this->em);
    }
}
