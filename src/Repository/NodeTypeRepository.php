<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\NodeType;
use App\Entity\TypeDiplomeVersion;
use App\Enum\NodeFamily;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @extends ServiceEntityRepository<NodeType>
 */
class NodeTypeRepository extends ServiceEntityRepository implements ResetInterface
{
    /** @var array<string, NodeType>|null mémo par requête : le métamodèle est relu à chaque nœud affiché */
    private ?array $indexed = null;

    /** @var list<NodeType>|null */
    private ?array $ordered = null;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, NodeType::class);
    }

    public function findOneByKey(string $key): ?NodeType
    {
        return $this->findAllIndexed()[$key] ?? null;
    }

    /** @return list<NodeType> */
    public function findAllOrdered(): array
    {
        return $this->ordered ??= $this->createQueryBuilder('t')
            ->orderBy('t.position', 'ASC')
            ->addOrderBy('t.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /** Rang d'un nouveau type : après tous les autres. */
    public function nextPosition(): int
    {
        return array_reduce($this->findAllOrdered(), static fn (int $max, NodeType $t) => max($max, $t->getPosition()), 0) + 10;
    }

    /**
     * Nouvel ordre d'une liste de types (clés) : ils reprennent, dans cet ordre, les rangs qu'ils
     * occupaient ; les autres ne bougent pas. Tous les rangs sont ensuite renumérotés de 10 en 10.
     * Le flush reste à la charge de l'appelant.
     *
     * @param list<string> $keys
     */
    public function reorder(array $keys): void
    {
        $all = $this->findAllOrdered();
        $byKey = [];
        foreach ($all as $t) {
            $byKey[$t->getKey()] = $t;
        }
        $wanted = array_values(array_unique(array_filter($keys, static fn (string $k) => isset($byKey[$k]))));
        $slots = array_keys(array_filter($all, static fn (NodeType $t) => \in_array($t->getKey(), $wanted, true)));
        foreach ($slots as $i => $slot) {
            $all[$slot] = $byKey[$wanted[$i]];
        }
        foreach ($all as $rank => $type) {
            $type->setPosition(($rank + 1) * 10);
        }
        $this->ordered = null;
    }

    /**
     * Indexé par clé.
     *
     * @return array<string, NodeType>
     */
    public function findAllIndexed(): array
    {
        if (null === $this->indexed) {
            $this->indexed = [];
            foreach ($this->findAll() as $type) {
                $this->indexed[$type->getKey()] = $type;
            }
        }

        return $this->indexed;
    }

    /** Le type qui joue le rôle d'EC (réglage « niveau élément »), ou null s'il n'est pas désigné. */
    public function findElementLevel(): ?NodeType
    {
        foreach ($this->findAllOrdered() as $type) {
            if ($type->isElementLevel()) {
                return $type;
            }
        }

        return null;
    }

    /**
     * Copies dont la chaîne d'origine atteint ce formulaire (copies de copies comprises),
     * par type de diplôme puis année universitaire.
     *
     * @return list<NodeType>
     */
    public function findDescendantCopies(NodeType $form): array
    {
        $all = $this->findAll();
        $found = [];
        $frontier = [$form];
        while ([] !== $frontier) {
            $next = [];
            foreach ($all as $t) {
                if (null !== $t->getOrigin() && \in_array($t->getOrigin(), $frontier, true) && !\in_array($t, $found, true)) {
                    $found[] = $t;
                    $next[] = $t;
                }
            }
            $frontier = $next;
        }
        $found = array_values(array_filter($found, static fn (NodeType $t) => $t->isCopy()));
        usort($found, static fn (NodeType $a, NodeType $b) => [$a->getOwnerVersion()->getTypeDiplome()->getLabel(), $a->getOwnerVersion()->getAnneeUniversitaire(), $a->getId()]
            <=> [$b->getOwnerVersion()->getTypeDiplome()->getLabel(), $b->getOwnerVersion()->getAnneeUniversitaire(), $b->getId()]);

        return $found;
    }

    /** @return list<NodeType> formulaires recopiés appartenant à cette version */
    public function findCopiesOf(TypeDiplomeVersion $version): array
    {
        return array_values(array_filter($this->findAllOrdered(), static fn (NodeType $t) => $t->getOwnerVersion() === $version));
    }

    public function reset(): void
    {
        $this->indexed = null;
        $this->ordered = null;
    }

    /**
     * Types utilisables dans un arbre pédagogique (squelette de formation ou de
     * template) : exclut la famille `Parameter` (sections fixes Organisation/
     * Présentation/Configuration/BCC, jamais des nœuds d'arbre) et la famille
     * `Competence` (arbre BCC parallèle — ses nœuds se créent depuis l'éditeur
     * BCC, jamais depuis le squelette pédagogique).
     *
     * @return list<NodeType>
     */
    public function forTree(): array
    {
        return array_values(array_filter(
            $this->findAllOrdered(),
            static fn (NodeType $t) => !\in_array($t->getFamily(), [NodeFamily::Parameter, NodeFamily::Competence], true),
        ));
    }

    /** Nombre d'autres types qui portent encore cette capacité (pour savoir si un FieldDef partagé peut être supprimé). */
    public function countUsingCapability(string $key, ?string $excludeTypeKey = null): int
    {
        $count = 0;
        foreach ($this->findAll() as $type) {
            if ($type->getKey() === $excludeTypeKey) {
                continue;
            }
            if ($type->hasCapability($key)) {
                ++$count;
            }
        }

        return $count;
    }
}
