<?php

declare(strict_types=1);

namespace App\Tests\Formulaire\Sync;

use App\Entity\FieldDef;
use App\Entity\NodeType;
use App\Entity\TypeDiplome;
use App\Entity\TypeDiplomeVersion;
use App\Formulaire\Copy\FormCopier;
use App\Formulaire\FormResolver;
use App\Formulaire\ResolvedField;
use App\Formulaire\Sync\FormDiff;
use App\Formulaire\Sync\FormSnapshot;
use App\Formulaire\Sync\FormSync;
use App\Formulaire\Sync\SyncItem;
use App\Repository\NodeTypeRepository;
use App\Tests\Support\DatabaseTestCase;

/** Outils communs aux tests de synchro : un formulaire du modèle de base et sa copie pour une version. */
abstract class SyncTestCase extends DatabaseTestCase
{
    protected const BASE = 'param_organisation_formation';

    protected function base(): NodeType
    {
        return static::getContainer()->get(NodeTypeRepository::class)->findOneByKey(self::BASE);
    }

    protected function copyFor(NodeType $source, string $versionKey, string $suffix = 'essai'): NodeType
    {
        $copy = $this->copier()->copy($source, $this->version($versionKey), $suffix);
        $this->em->flush();

        return $copy;
    }

    protected function version(string $key): TypeDiplomeVersion
    {
        return $this->em->getRepository(TypeDiplome::class)->findOneBy(['key' => $key])->latestVersion();
    }

    /** @return list<ResolvedField> */
    protected function fields(NodeType $form): array
    {
        return $this->resolver()->fields($form);
    }

    protected function setting(NodeType $form, string $key, string $name): mixed
    {
        foreach ($this->fields($form) as $f) {
            if ($f->getKey() === $key) {
                return $f->{$name};
            }
        }

        return null;
    }

    /** Un nouveau champ du catalogue, que le formulaire n'a pas encore. */
    protected function absentKey(NodeType $form, string $key = 'champ_synchro'): string
    {
        $def = (new FieldDef($key, 'Champ synchro'))->setTab($this->fields($form)[0]->tab)->setPosition(999);
        $this->em->persist($def);
        $this->em->flush();

        return $key;
    }

    /** @param list<SyncItem> $items */
    protected function item(array $items, string $id): ?SyncItem
    {
        foreach ($items as $item) {
            if ($item->id === $id) {
                return $item;
            }
        }

        return null;
    }

    protected function resolver(): FormResolver
    {
        return static::getContainer()->get(FormResolver::class);
    }

    protected function snapshots(): FormSnapshot
    {
        return new FormSnapshot($this->resolver());
    }

    protected function diff(): FormDiff
    {
        return new FormDiff($this->snapshots());
    }

    protected function sync(): FormSync
    {
        return new FormSync($this->diff(), $this->resolver());
    }

    protected function copier(): FormCopier
    {
        return new FormCopier($this->snapshots(), static::getContainer()->get(NodeTypeRepository::class), $this->em);
    }
}
