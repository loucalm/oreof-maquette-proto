<?php

declare(strict_types=1);

namespace App\Formulaire\Copy;

use App\Entity\NodeType;
use App\Entity\TypeDiplomeVersion;
use App\Formulaire\Sync\FormSnapshot;
use App\Validation\ValidationRule;
use App\Repository\NodeTypeRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Recopie un formulaire à plat pour une version de type de diplôme : champs visibles, leurs réglages
 * résolus, socle et règles d'onglet. La copie ne relit jamais sa source : elle en garde l'origine et
 * l'instantané (`syncBase`), pour qu'on puisse lui proposer plus tard ce que son parent a changé.
 */
final class FormCopier
{
    /** Séparateur entre la clé d'origine et le suffixe de la copie. */
    public const SEPARATOR = '__';

    public function __construct(
        private readonly FormSnapshot $snapshots,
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
            ->setPosition($source->getPosition())
            ->setIcon($source->getIcon())
            ->setEctsTarget($source->getEctsTarget())
            ->setOrigin($source)
            ->setOwnerVersion($owner)
            ->setCopiedAt($now = new \DateTimeImmutable());

        $snapshot = $this->snapshots->take($source);
        $this->write($copy, $snapshot);
        $copy->setSyncBase($snapshot)->setSyncedAt($now);

        $this->em->persist($copy);
        $this->types->reset();

        return $copy;
    }

    /**
     * Doublon d'un formulaire dans le modèle de base (« + Nouveau » de l'administration) : un formulaire
     * du modèle de base à part entière, sans origine. Persisté, pas enregistré.
     */
    public function duplicate(NodeType $source): NodeType
    {
        $form = (new NodeType($this->uniqueKey($source, 'copie'), $source->getLabel().' (copie)'))
            ->setFamily($source->getFamily())
            ->setKind($source->getKind())
            ->setScope($source->getScope())
            ->setPosition($source->getPosition())
            ->setIcon($source->getIcon())
            ->setEctsTarget($source->getEctsTarget());
        $this->write($form, $this->snapshots->take($source));
        $this->em->persist($form);
        $this->types->reset();

        return $form;
    }

    /** @param array{capabilities: array<string, true>, settings: array<string, array<string, mixed>>, locked: list<string>, rules: list<array<string, mixed>>} $snapshot */
    private function write(NodeType $form, array $snapshot): void
    {
        foreach ($snapshot['settings'] as $key => $settings) {
            $form->setFieldSetting($key, $settings);
        }
        $form->setCapabilities($snapshot['capabilities']);
        $form->setLockedCapabilities($snapshot['locked']);
        foreach ($snapshot['rules'] as $rule) {
            $form->addValidationRule(ValidationRule::fromArray($rule));
        }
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
