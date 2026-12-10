<?php

declare(strict_types=1);

namespace App\Entity;

use App\Diplome\Spec\VersionConfig;
use App\Repository\TypeDiplomeVersionRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Configuration d'un type de diplôme pour une année universitaire (`AAAA-AAAA`).
 * `config` est le JSON de `VersionConfig` (lecture typée via `config()`).
 */
#[ORM\Entity(repositoryClass: TypeDiplomeVersionRepository::class)]
#[ORM\Table(name: 'type_diplome_version')]
#[ORM\UniqueConstraint(name: 'uniq_type_diplome_annee', columns: ['type_diplome_id', 'annee_universitaire'])]
class TypeDiplomeVersion
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'versions')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private TypeDiplome $typeDiplome;

    /** Format `AAAA-AAAA`, ex. `2026-2027`. */
    #[ORM\Column(length: 9)]
    private string $anneeUniversitaire;

    /** @var array<string, mixed> */
    #[ORM\Column(type: Types::JSON)]
    private array $config = [];

    /** Type de départ de la version, « clé@année » (ex. `licence@2025-2026`). */
    #[ORM\Column(length: 80, nullable: true)]
    private ?string $basedOn = null;

    /** Version dont celle-ci a recopié ses formulaires ; null : le modèle de base. */
    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?self $parentVersion = null;

    /**
     * Entrées des fiches Formation et Parcours du parent à la copie ou à la dernière synchro
     * (`CanvasEntry::toArray()` par fiche) : l'écart avec le canevas actuel du parent dit ce qu'il a changé.
     *
     * @var array<string, list<array<string, mixed>>>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $canvasSyncBase = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $canvasSyncedAt = null;

    public function __construct(TypeDiplome $typeDiplome, string $anneeUniversitaire)
    {
        $this->typeDiplome = $typeDiplome;
        $this->anneeUniversitaire = $anneeUniversitaire;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTypeDiplome(): TypeDiplome
    {
        return $this->typeDiplome;
    }

    public function setTypeDiplome(TypeDiplome $typeDiplome): self
    {
        $this->typeDiplome = $typeDiplome;

        return $this;
    }

    public function getAnneeUniversitaire(): string
    {
        return $this->anneeUniversitaire;
    }

    public function setAnneeUniversitaire(string $anneeUniversitaire): self
    {
        $this->anneeUniversitaire = $anneeUniversitaire;

        return $this;
    }

    public function config(): VersionConfig
    {
        return VersionConfig::fromArray($this->config);
    }

    public function setConfig(VersionConfig $config): self
    {
        $this->config = $config->toArray();

        return $this;
    }

    public function getBasedOn(): ?string
    {
        return $this->basedOn;
    }

    public function setBasedOn(?string $basedOn): self
    {
        $this->basedOn = $basedOn;

        return $this;
    }

    public function getParentVersion(): ?self
    {
        return $this->parentVersion;
    }

    public function setParentVersion(?self $parentVersion): self
    {
        $this->parentVersion = $parentVersion;

        return $this;
    }

    /** @return array<string, list<array<string, mixed>>>|null */
    public function getCanvasSyncBase(): ?array
    {
        return $this->canvasSyncBase;
    }

    /** @param array<string, list<array<string, mixed>>>|null $canvasSyncBase */
    public function setCanvasSyncBase(?array $canvasSyncBase): self
    {
        $this->canvasSyncBase = $canvasSyncBase;

        return $this;
    }

    public function getCanvasSyncedAt(): ?\DateTimeImmutable
    {
        return $this->canvasSyncedAt;
    }

    public function setCanvasSyncedAt(?\DateTimeImmutable $canvasSyncedAt): self
    {
        $this->canvasSyncedAt = $canvasSyncedAt;

        return $this;
    }

    /** Référence « clé@année » (valeur de `basedOn` des versions qui en partent). */
    public function reference(): string
    {
        return $this->typeDiplome->getKey().'@'.$this->anneeUniversitaire;
    }

    /** Première année de `anneeUniversitaire` (2026 pour `2026-2027`). */
    public function startYear(): int
    {
        return (int) substr($this->anneeUniversitaire, 0, 4);
    }
}
