<?php

declare(strict_types=1);

namespace App\Formulaire\Copy;

use App\Entity\NodeType;
use App\Entity\TypeDiplomeVersion;
use App\Formulaire\FormResolver;
use App\Repository\NodeTypeRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Recopie un formulaire à plat pour une version de type de diplôme : champs visibles, leurs réglages
 * résolus, socle et règles d'onglet. La copie ne relit jamais sa source : elle n'en garde que
 * l'origine, pour qu'on puisse lui proposer plus tard un champ ajouté au modèle de base.
 */
final class FormCopier
{
    /** Séparateur entre la clé d'origine et le suffixe de la copie. */
    public const SEPARATOR = '__';

    public function __construct(
        private readonly FormResolver $forms,
        private readonly NodeTypeRepository $types,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /** La copie est persistée, pas enregistrée (flush à la charge de l'appelant). */
    public function copy(NodeType $source, TypeDiplomeVersion $owner, string $suffix): NodeType
    {
        $copy = (new NodeType($this->uniqueKey($source, $suffix), $source->getLabel()))
            ->setFamily($source->getFamily())
            ->setKind($source->getKind())
            ->setScope($source->getScope())
            ->setIcon($source->getIcon())
            ->setPosition($source->getPosition())
            ->setEctsTarget($source->getEctsTarget())
            ->setOrigin($source)
            ->setOwnerVersion($owner)
            ->setCopiedAt(new \DateTimeImmutable());

        $capabilities = [];
        $locked = [];
        foreach ($this->forms->lineage($source) as $t) {
            array_push($locked, ...$t->getLockedCapabilities());
            foreach ($t->getValidationRules() as $rule) {
                $copy->addValidationRule($rule);
            }
        }
        foreach ($this->forms->fields($source) as $field) {
            $key = $field->getKey();
            $capabilities[$key] = true;
            $settings = ['label' => $field->label, 'help' => $field->help, 'required' => $field->required, 'tab' => $field->tab, 'position' => $field->position];
            $addedAt = $source->getFieldSettings()[$key]['addedAt'] ?? null;
            if (null !== $addedAt) {
                $settings['addedAt'] = $addedAt;
            }
            $copy->setFieldSetting($key, $settings);
        }
        $copy->setCapabilities($capabilities);
        $copy->setLockedCapabilities(array_values(array_unique(array_filter($locked, static fn (string $k) => isset($capabilities[$k])))));

        $this->em->persist($copy);
        $this->types->reset();

        return $copy;
    }

    private function uniqueKey(NodeType $source, string $suffix): string
    {
        $root = explode(self::SEPARATOR, $source->getKey(), 2)[0];
        $base = substr($root, 0, 60 - \strlen(self::SEPARATOR) - \strlen($suffix)).self::SEPARATOR.$suffix;
        $key = $base;
        for ($i = 2; null !== $this->types->findOneByKey($key) || $this->pending($key); ++$i) {
            $key = $base.'_'.$i;
        }

        return $key;
    }

    /** Clé d'une copie persistée mais pas encore enregistrée (le dépôt ne la voit pas encore). */
    private function pending(string $key): bool
    {
        foreach ($this->em->getUnitOfWork()->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof NodeType && $entity->getKey() === $key) {
                return true;
            }
        }

        return false;
    }
}
