<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\FormScope;
use App\Enum\NodeFamily;
use App\Enum\NodeKind;
use App\Repository\NodeTypeRepository;
use App\Validation\ValidationRule;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Type de nœud — le métamodèle, entièrement piloté par les données.
 *
 * Le socle ne connaît AUCUNE hiérarchie en dur : le type déclare seulement ce
 * qu'il porte (`capabilities`) et lesquelles sont réservées à l'admin. Qui peut
 * être enfant de qui est décidé par le squelette de CHAQUE formation
 * (Formation::structure), pas par le type.
 */
#[ORM\Entity(repositoryClass: NodeTypeRepository::class)]
#[ORM\Table(name: 'node_type')]
class NodeType
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Identifiant stable, ex. "ue", "semestre", "bloc_competences". */
    #[ORM\Column(length: 64, unique: true)]
    private string $key;

    #[ORM\Column(length: 120)]
    private string $label;

    /** Nom d'icône (libre — le proto affiche un emoji ou un label). */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $icon = null;

    #[ORM\Column(length: 20, enumType: NodeFamily::class)]
    private NodeFamily $family = NodeFamily::Structural;

    /**
     * Structurel (libellé saisi par le responsable, ex. UE) ou temporel (nom
     * entièrement calculé — type + référence numérotée, ex. « Année 1 » — le
     * champ Libellé n'est alors même pas proposé côté éditeur).
     */
    #[ORM\Column(length: 20, enumType: NodeKind::class)]
    private NodeKind $kind = NodeKind::Structurel;

    /** Rang dans les listes et les sélecteurs, réglé par glisser-déposer ou flèches (jamais saisi). */
    #[ORM\Column]
    private int $position = 0;

    /**
     * Capacités par défaut : quels attributs ce type expose.
     * Clés connues : ects, ectsTarget, ueType, nature, competencies,
     * ficheMatiere, hours, mccc, mutualisable.
     *
     * @var array<string, bool|int|null>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $capabilities = [];

    /**
     * Capacités « réservées admin » : présentes sur le type mais que le
     * responsable de formation ne peut pas activer/désactiver par nœud
     * (l'override du nœud est ignoré pour ces clés).
     *
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $lockedCapabilities = [];

    /**
     * Règles de validation des onglets de ce type (cf. App\Validation\ValidationRule),
     * en plus des champs obligatoires : elles pilotent la pastille de l'onglet et les erreurs affichées.
     *
     * @var list<array<string, mixed>>
     */
    #[ORM\Column(type: Types::JSON, options: ['default' => '[]'])]
    private array $validationRules = [];

    /** Cible d'ECTS pour l'agrégation (30 semestre, 60 année…), ou null. */
    #[ORM\Column(nullable: true)]
    private ?int $ectsTarget = null;

    /**
     * Ce type porte-t-il une référence hiérarchique calculée (« Année 1 »,
     * « UE 1.1 ») ? Les niveaux non numérotés (ex. Semestre) sont « transparents »
     * pour la numérotation : leurs enfants héritent du contexte du parent numéroté.
     */
    #[ORM\Column]
    private bool $numbered = false;

    /** Style de l'indice : "decimal" (1, 2…), "alpha" (a, b…), "roman" (i, ii…). */
    #[ORM\Column(length: 12)]
    private string $numberStyle = 'decimal';

    /**
     * Si numéroté : comptage global continu sur tout l'arbre (Semestre 1, 2,
     * 3, 4…, sans préfixe du parent) plutôt que contextuel/imbriqué (défaut,
     * réinitialisé sous chaque parent numéroté, ex. UE 1.1, 1.2, 2.1…).
     */
    #[ORM\Column]
    private bool $globalNumbering = false;

    /** Le bouton « Transformer en bloc de choix » est-il proposé pour ce type ? */
    #[ORM\Column]
    private bool $choiceTransformable = true;

    /** Le code de l'ELP est-il obligatoire pour ce type ? (libellé et aide du champ « code » en dépendent) */
    #[ORM\Column]
    private bool $codeRequired = false;

    /** Ce type est-il le niveau élément (EC), dernier niveau de toute chaîne ? Un seul type le porte, jamais une variante. */
    #[ORM\Column(options: ['default' => false])]
    private bool $elementLevel = false;

    /** Type "socle" livré par les fixtures — informatif, non bloquant dans le proto. */
    #[ORM\Column]
    private bool $system = false;

    /**
     * Formulaire recopié pour créer celui-ci (copie à plat, pas un héritage) : sert seulement à
     * savoir à qui proposer un champ ajouté au modèle de base. Null pour un formulaire du modèle de base.
     */
    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?NodeType $origin = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $copiedAt = null;

    /** Première modification d'une copie après sa recopie : elle devient une variante de son origine. */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $modifiedAt = null;

    /**
     * Instantané du parent (`origin`) à la copie ou à la dernière synchro (format `FormSnapshot::take()`) :
     * l'écart parent actuel / instantané dit ce que le parent a changé depuis.
     *
     * @var array<string, mixed>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $syncBase = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $syncedAt = null;

    /** Version de type de diplôme à qui appartient cette copie ; null pour un formulaire du modèle de base. */
    #[ORM\ManyToOne(targetEntity: TypeDiplomeVersion::class)]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    private ?TypeDiplomeVersion $ownerVersion = null;

    /**
     * Réglages propres à ce formulaire, par clé de champ : libellé, aide,
     * obligatoire, onglet et position.
     *
     * @var array<string, array{label?: string, help?: string, required?: bool, tab?: string, position?: int}>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $fieldSettings = [];

    /** Portée du formulaire : formation, parcours ou élément. */
    #[ORM\Column(length: 20, nullable: true, enumType: FormScope::class)]
    private ?FormScope $scope = null;

    /** Clé de l'entrée que ce formulaire occupe dans le canevas par défaut (null : absent du canevas par défaut). */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $defaultEntryKey = null;

    /** Rang de cette entrée dans le canevas par défaut. */
    #[ORM\Column(nullable: true)]
    private ?int $defaultEntryPosition = null;

    public function __construct(string $key, string $label)
    {
        $this->key = $key;
        $this->label = $label;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function setPosition(int $position): self
    {
        $this->position = $position;

        return $this;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function setKey(string $key): self
    {
        $this->key = $key;

        return $this;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function setLabel(string $label): self
    {
        $this->label = $label;

        return $this;
    }

    public function getIcon(): ?string
    {
        return $this->icon;
    }

    public function setIcon(?string $icon): self
    {
        $this->icon = $icon;

        return $this;
    }

    public function getFamily(): NodeFamily
    {
        return $this->family;
    }

    public function setFamily(NodeFamily $family): self
    {
        $this->family = $family;

        return $this;
    }

    public function getKind(): NodeKind
    {
        return $this->kind;
    }

    public function setKind(NodeKind $kind): self
    {
        $this->kind = $kind;

        return $this;
    }

    public function isTemporel(): bool
    {
        return $this->kind === NodeKind::Temporel;
    }

    /** @return array<string, bool|int|null> */
    public function getCapabilities(): array
    {
        return $this->capabilities;
    }

    /** @param array<string, bool|int|null> $capabilities */
    public function setCapabilities(array $capabilities): self
    {
        $this->capabilities = $capabilities;

        return $this;
    }

    public function hasCapability(string $name): bool
    {
        return \array_key_exists($name, $this->capabilities);
    }

    /** Valeur par défaut (activé/désactivé) de la capacité pour ce type. */
    public function capabilityDefault(string $name): bool
    {
        return (bool) ($this->capabilities[$name] ?? false);
    }

    /** @return list<string> */
    public function getLockedCapabilities(): array
    {
        return $this->lockedCapabilities;
    }

    /** @param list<string> $keys */
    public function setLockedCapabilities(array $keys): self
    {
        // on ne verrouille que des capacités effectivement portées par le type
        $this->lockedCapabilities = array_values(array_filter(
            array_unique(array_map('strval', $keys)),
            fn (string $k) => \array_key_exists($k, $this->capabilities),
        ));

        return $this;
    }

    public function isCapabilityLocked(string $name): bool
    {
        return \in_array($name, $this->lockedCapabilities, true);
    }

    public function getEctsTarget(): ?int
    {
        return $this->ectsTarget;
    }

    public function setEctsTarget(?int $ectsTarget): self
    {
        $this->ectsTarget = $ectsTarget;

        return $this;
    }

    public const NUMBER_STYLES = [
        'decimal' => 'Décimal (1, 2, 3…)',
        'alpha' => 'Alphabétique (a, b, c…)',
        'alpha_upper' => 'Alphabétique majuscule (A, B, C…)',
        'roman' => 'Romain (i, ii, iii…)',
    ];

    public function isNumbered(): bool
    {
        return $this->numbered;
    }

    public function setNumbered(bool $numbered): self
    {
        $this->numbered = $numbered;

        return $this;
    }

    public function getNumberStyle(): string
    {
        return $this->numberStyle;
    }

    public function setNumberStyle(string $style): self
    {
        $this->numberStyle = \array_key_exists($style, self::NUMBER_STYLES) ? $style : 'decimal';

        return $this;
    }

    public function isGlobalNumbering(): bool
    {
        return $this->globalNumbering;
    }

    public function setGlobalNumbering(bool $globalNumbering): self
    {
        $this->globalNumbering = $globalNumbering;

        return $this;
    }

    public function isChoiceTransformable(): bool
    {
        return $this->choiceTransformable;
    }

    public function setChoiceTransformable(bool $choiceTransformable): self
    {
        $this->choiceTransformable = $choiceTransformable;

        return $this;
    }

    public function isCodeRequired(): bool
    {
        return $this->codeRequired;
    }

    public function setCodeRequired(bool $codeRequired): self
    {
        $this->codeRequired = $codeRequired;

        return $this;
    }

    public function isElementLevel(): bool
    {
        return $this->elementLevel;
    }

    public function setElementLevel(bool $elementLevel): self
    {
        $this->elementLevel = $elementLevel;

        return $this;
    }

    public function isSystem(): bool
    {
        return $this->system;
    }

    public function setSystem(bool $system): self
    {
        $this->system = $system;

        return $this;
    }

    public function getOrigin(): ?NodeType
    {
        return $this->origin;
    }

    public function setOrigin(?NodeType $origin): self
    {
        if ($origin === $this) {
            throw new \DomainException('Un formulaire ne peut pas être sa propre origine.');
        }
        $this->origin = $origin;

        return $this;
    }

    public function getCopiedAt(): ?\DateTimeImmutable
    {
        return $this->copiedAt;
    }

    public function setCopiedAt(?\DateTimeImmutable $copiedAt): self
    {
        $this->copiedAt = $copiedAt;

        return $this;
    }

    public function getOwnerVersion(): ?TypeDiplomeVersion
    {
        return $this->ownerVersion;
    }

    public function setOwnerVersion(?TypeDiplomeVersion $ownerVersion): self
    {
        $this->ownerVersion = $ownerVersion;

        return $this;
    }

    /** Copie appartenant à une version de type de diplôme (sinon : formulaire du modèle de base). */
    public function isCopy(): bool
    {
        return null !== $this->ownerVersion;
    }

    public function getModifiedAt(): ?\DateTimeImmutable
    {
        return $this->modifiedAt;
    }

    /** Marque la copie modifiée (la date de la première modification est gardée). */
    /** @return array<string, mixed>|null */
    public function getSyncBase(): ?array
    {
        return $this->syncBase;
    }

    /** @param array<string, mixed>|null $syncBase */
    public function setSyncBase(?array $syncBase): self
    {
        $this->syncBase = $syncBase;

        return $this;
    }

    public function getSyncedAt(): ?\DateTimeImmutable
    {
        return $this->syncedAt;
    }

    public function setSyncedAt(?\DateTimeImmutable $syncedAt): self
    {
        $this->syncedAt = $syncedAt;

        return $this;
    }

    public function markModified(): self
    {
        if ($this->isCopy() && null === $this->modifiedAt) {
            $this->modifiedAt = new \DateTimeImmutable();
        }

        return $this;
    }

    /** Copie modifiée depuis sa recopie : une variante de son origine (un formulaire créé dans la version n'en est pas une). */
    public function isVariant(): bool
    {
        return null !== $this->modifiedAt && $this->isCopy() && !$this->isAddedInVersion();
    }

    /**
     * Formulaire créé dans la version (« + Formulaire »), pas recopié : ni origine ni date de copie.
     * Une copie dont l'origine a été supprimée garde sa date de copie et n'en est pas un.
     */
    public function isAddedInVersion(): bool
    {
        return $this->isCopy() && null === $this->origin && null === $this->copiedAt;
    }

    /** @return array<string, array{label?: string, help?: string, required?: bool, tab?: string, position?: int}> */
    public function getFieldSettings(): array
    {
        return $this->fieldSettings;
    }

    /**
     * Fusionne des réglages dans le champ donné : une valeur `null` retire la
     * propriété, une entrée devenue vide retire la clé du champ.
     *
     * @param array<string, mixed> $settings
     */
    public function setFieldSetting(string $fieldKey, array $settings): self
    {
        $current = $this->fieldSettings[$fieldKey] ?? [];

        foreach ($settings as $name => $value) {
            if (null === $value) {
                unset($current[$name]);
            } else {
                $current[$name] = $value;
            }
        }

        if ([] === $current) {
            unset($this->fieldSettings[$fieldKey]);
        } else {
            $this->fieldSettings[$fieldKey] = $current;
        }

        return $this;
    }

    public function getScope(): ?FormScope
    {
        return $this->scope;
    }

    public function setScope(?FormScope $scope): self
    {
        $this->scope = $scope;

        return $this;
    }

    public function getDefaultEntryKey(): ?string
    {
        return $this->defaultEntryKey;
    }

    public function setDefaultEntryKey(?string $key): self
    {
        $this->defaultEntryKey = $key;

        return $this;
    }

    public function getDefaultEntryPosition(): ?int
    {
        return $this->defaultEntryPosition;
    }

    public function setDefaultEntryPosition(?int $position): self
    {
        $this->defaultEntryPosition = $position;

        return $this;
    }

    /** @return list<ValidationRule> */
    public function getValidationRules(): array
    {
        return array_map(ValidationRule::fromArray(...), $this->validationRules);
    }

    public function addValidationRule(ValidationRule $rule): self
    {
        $this->validationRules[] = $rule->toArray();

        return $this;
    }

    public function removeValidationRule(string $id): self
    {
        $this->validationRules = array_values(array_filter($this->validationRules, static fn (array $r) => ($r['id'] ?? null) !== $id));

        return $this;
    }
}
