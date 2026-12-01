<?php

declare(strict_types=1);

namespace App\Maquette\Doc;

use App\Entity\Formation;
use App\Entity\NodeType;
use App\Enum\NodeFamily;

/**
 * Nœud de l'arbre d'une maquette — value object mutable, hydraté depuis le
 * document JSON `Formation::arbre` par le service App\Maquette\Maquette.
 *
 * Expose volontairement la même surface de lecture que l'ancienne entité
 * App\Entity\Node (getId/getType/getLabel/getChildren/…) pour que les gabarits
 * et le moteur de statut n'aient presque rien à changer. La position d'un nœud
 * = son index dans le tableau `children` de son parent (ou dans `roots`).
 */
final class TreeNode
{
    /** Attribut d'une ancienne forme de maquette, retiré au chargement (cf. fromArray()). */
    private const LEGACY_MARKER = '_imposed';

    /** @var list<TreeNode> */
    public array $children = [];

    public ?TreeNode $parent = null;

    public ?MaquetteDoc $doc = null;

    private ?NodeType $type = null;

    private ?NodeType $form = null;

    /**
     * @param array<string, mixed>       $attributes
     * @param array<string, bool>|null   $capabilityOverrides
     * @param list<string>               $locked
     */
    public function __construct(
        public string $nid,
        public string $typeKey,
        public string $label = '',
        public ?string $code = null,
        public array $attributes = [],
        public ?array $capabilityOverrides = null,
        public array $locked = [],
        public bool $mutualized = false,
        public ?string $mutualizedFrom = null,
        /** @var list<string> accès à un nœud mutualisé (`composante:…`, `formation:id`, `parcours:id:nid`) ; vide = toutes les formations */
        public array $sharedWith = [],
    ) {
    }

    // ─── résolution du type (posée par Maquette à l'hydratation) ───

    /**
     * Formulaire du nœud : la copie que la version de sa formation a faite du formulaire de son type
     * (cf. VersionConfig::$elementForms). Le type garde l'identité (clé, numérotation, rôle d'EC) ;
     * le formulaire décide des champs (capacités et verrous).
     */
    public function bindForm(NodeType $form): void
    {
        $this->form = $form;
    }

    public function getForm(): NodeType
    {
        return $this->form ?? $this->getType();
    }

    public function bindType(NodeType $type): void
    {
        $this->type = $type;
    }

    public function getType(): NodeType
    {
        \assert($this->type instanceof NodeType, "Type « {$this->typeKey} » non résolu pour le nœud {$this->nid}.");

        return $this->type;
    }

    // ─── identité / libellé ───

    public function getId(): string
    {
        return $this->nid;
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

    public function getDisplayLabel(): string
    {
        return $this->label !== '' ? $this->label : $this->getType()->getLabel();
    }

    public function getCode(): ?string
    {
        return $this->code;
    }

    public function setCode(?string $code): self
    {
        $this->code = $code;

        return $this;
    }

    // ─── attributs ───

    /** @return array<string, mixed> */
    public function getAttributes(): array
    {
        return $this->attributes;
    }

    /** @param array<string, mixed> $attributes */
    public function setAttributes(array $attributes): self
    {
        $this->attributes = $attributes;
        $this->doc?->touch();

        return $this;
    }

    public function getAttribute(string $key): mixed
    {
        return $this->attributes[$key] ?? null;
    }

    public function setAttribute(string $key, mixed $value): self
    {
        if ($value === null || $value === '' || $value === []) {
            unset($this->attributes[$key]);
        } else {
            $this->attributes[$key] = $value;
        }
        $this->doc?->touch();

        return $this;
    }

    // ─── capacités ───

    /** @return array<string, bool>|null */
    public function getCapabilityOverrides(): ?array
    {
        return $this->capabilityOverrides;
    }

    /** @param array<string, bool>|null $overrides */
    public function setCapabilityOverrides(?array $overrides): self
    {
        $this->capabilityOverrides = $overrides;

        return $this;
    }

    /** @return array<string, bool> */
    public function effectiveCapabilities(): array
    {
        $caps = [];
        $form = $this->getForm();
        foreach ($form->getCapabilities() as $name => $value) {
            $caps[$name] = (bool) $value;
        }
        foreach ($this->capabilityOverrides ?? [] as $name => $value) {
            if (!$form->isCapabilityLocked($name)) {
                $caps[$name] = (bool) $value;
            }
        }

        return $caps;
    }

    public function can(string $capability): bool
    {
        return $this->effectiveCapabilities()[$capability] ?? false;
    }

    // ─── arbre ───

    /** @return list<TreeNode> */
    public function getChildren(): array
    {
        return $this->children;
    }

    public function getParent(): ?self
    {
        return $this->parent;
    }

    public function getFormation(): ?Formation
    {
        return $this->doc?->formation;
    }

    /** Position = index parmi les frères (0 si racine orpheline). */
    public function getPosition(): int
    {
        $siblings = $this->parent?->children ?? $this->doc?->roots ?? [];
        $i = array_search($this, $siblings, true);

        return $i === false ? 0 : $i;
    }


    // ─── bloc de choix : imbrication à l'infini, transparente pour le squelette ───

    public function isChoiceBloc(): bool
    {
        return $this->typeKey === 'bloc_choix';
    }

    /**
     * Type que ce nœud représente pour le squelette de la formation : lui-même,
     * ou — s'il s'agit d'un bloc de choix — celui du plus proche ancêtre qui
     * n'en est pas un. Un bloc de choix est transparent : il hérite toujours de
     * la position de son hôte réel (le UE/EC — ou tout autre niveau — qu'il
     * remplace), ce qui permet de l'imbriquer en lui-même à l'infini sans que
     * le squelette (une chaîne linéaire) ait besoin d'en avoir connaissance.
     */
    public function getEffectiveHostTypeKey(): string
    {
        $n = $this;
        while ($n->isChoiceBloc() && $n->parent !== null) {
            $n = $n->parent;
        }

        return $n->typeKey;
    }

    /**
     * Clés de type qu'on peut ajouter comme enfant ici : le type prévu par le
     * squelette à cet endroit (résolu via l'hôte effectif), plus « bloc_choix »
     * lui-même — sauf s'il n'y a rien à substituer (feuille du squelette) ou
     * si c'est déjà lui le type prévu.
     *
     * @return list<string>
     */
    public function allowedChildTypeKeys(): array
    {
        $formation = $this->getFormation();
        if ($formation === null) {
            return [];
        }
        $designated = $formation->getChildTypeKey($this->getEffectiveHostTypeKey());
        if ($designated === null) {
            return [];
        }

        return 'bloc_choix' === $designated ? [$designated] : [$designated, 'bloc_choix'];
    }

    public function acceptsChildType(string $typeKey): bool
    {
        return \in_array($typeKey, $this->allowedChildTypeKeys(), true);
    }

    /** Aucun type de nœud n'est prévu ici, pas même un bloc de choix. */
    public function isLeaf(): bool
    {
        return [] === $this->allowedChildTypeKeys();
    }

    // ─── nature ───

    public function isParcours(): bool
    {
        return $this->typeKey === 'parcours';
    }

    public function isCompetenceNode(): bool
    {
        return $this->getType()->getFamily() === NodeFamily::Competence;
    }

    public function isBloc(): bool
    {
        return $this->typeKey === 'bloc_competences';
    }

    public function isTransversalBloc(): bool
    {
        return $this->isBloc() && (bool) ($this->attributes['transversal'] ?? false);
    }

    public function getDescription(): string
    {
        return trim((string) ($this->attributes['description'] ?? ''));
    }

    // ─── mutualisation ───

    public function isMutualized(): bool
    {
        return $this->mutualized;
    }

    public function setMutualized(bool $mutualized): self
    {
        $this->mutualized = $mutualized;

        return $this;
    }

    /** @return list<string> */
    public function getSharedWith(): array
    {
        return $this->sharedWith;
    }

    /** @param list<string> $scopes */
    public function setSharedWith(array $scopes): self
    {
        $this->sharedWith = array_values(array_unique(array_filter(array_map('strval', $scopes), static fn (string $s) => '' !== $s)));

        return $this;
    }

    public function getMutualizedFrom(): ?string
    {
        return $this->mutualizedFrom;
    }

    /**
     * Élément raccroché (lui-même ou un ancêtre) : son contenu est synchronisé avec la source,
     * figé à la date du raccrochement ; il ne se modifie pas ici, seulement par « Resynchroniser ».
     */
    public function getSyncedRoot(): ?self
    {
        for ($n = $this; null !== $n; $n = $n->getParent()) {
            if (null !== $n->mutualizedFrom) {
                return $n;
            }
        }

        return null;
    }

    public function isSynced(): bool
    {
        return null !== $this->getSyncedRoot();
    }

    public function setMutualizedFrom(?string $ref): self
    {
        $this->mutualizedFrom = $ref;

        return $this;
    }

    // ─── verrous de nœud (actions interdites au responsable) ───

    /** @return list<string> */
    public function getLocked(): array
    {
        return $this->locked;
    }

    public function isLocked(string $action): bool
    {
        return \in_array($action, $this->locked, true);
    }

    // ─── ramification entre parcours ───

    public function getParcoursParent(): ?self
    {
        $ref = $this->attributes['parcoursParent'] ?? null;

        return \is_string($ref) ? $this->doc?->node($ref) : null;
    }

    public function setParcoursParent(?self $parent): self
    {
        if ($parent === null) {
            unset($this->attributes['parcoursParent']);
        } else {
            $this->attributes['parcoursParent'] = $parent->nid;
        }

        return $this;
    }

    /** Période de début du parcours sur l'axe temporel (défaut 1). */
    public function getPeriodeDebut(): int
    {
        return max(1, (int) ($this->attributes['periodeDebut'] ?? $this->attributes['anneeDebut'] ?? 1));
    }

    /** Période de fin ; par défaut, début + (nb de périodes enfants - 1). */
    public function getPeriodeFin(): int
    {
        $stored = (int) ($this->attributes['periodeFin'] ?? $this->attributes['anneeFin'] ?? 0);
        if ($stored > 0) {
            return max($stored, $this->getPeriodeDebut());
        }
        $periodeKey = $this->getFormation()?->getChildTypeKey('parcours');
        $nb = 0;
        foreach ($this->children as $c) {
            if ($c->typeKey === $periodeKey) {
                ++$nb;
            }
        }

        return $this->getPeriodeDebut() + max(0, $nb - 1);
    }

    /**
     * Règle de ramification : un parcours enfant se sépare du parent — il
     * commence après lui et se prolonge au moins jusqu'à sa fin.
     */
    public static function parcoursPeriodsAllowChild(int $parentDebut, int $parentFin, int $childDebut, int $childFin): bool
    {
        return $childDebut > $parentDebut
            && $childDebut <= $parentFin + 1
            && $childFin >= $parentFin;
    }

    // ─── BCC porté par un nœud (parcours en multi) ───

    /** @return list<TreeNode> blocs de compétences, transversal en tête */
    public function getBccBlocs(): array
    {
        $blocs = array_values(array_filter($this->children, static fn (TreeNode $n) => $n->isBloc()));
        usort($blocs, static fn (TreeNode $a, TreeNode $b): int => [!$a->isTransversalBloc(), $a->getPosition()] <=> [!$b->isTransversalBloc(), $b->getPosition()]);

        return $blocs;
    }

    // ─── sections « Paramètre du parcours » (document JSON 2/3) ───

    /** @return array<string, mixed> */
    public function getParametre(string $section): array
    {
        if (!$this->isParcours() || $this->doc === null) {
            return [];
        }

        return $this->doc->parcoursParam($this->nid, $section);
    }

    /** @param array<string, mixed> $data */
    public function setParametre(string $section, array $data): self
    {
        if ($this->isParcours() && $this->doc !== null) {
            $this->doc->setParcoursParam($this->nid, $section, $data);
        }

        return $this;
    }

    // ─── (dé)sérialisation ───

    /** @param array<string, mixed> $raw */
    public static function fromArray(array $raw): self
    {
        $attributes = \is_array($raw['attributes'] ?? null) ? $raw['attributes'] : [];
        $locked = array_values(array_filter((array) ($raw['locked'] ?? []), 'is_string'));
        // marqueur d'une ancienne forme (nœud ajouté d'office par le type de diplôme) : le nœud
        // redevient ordinaire, sans le marqueur ni les verrous qui l'accompagnaient
        if (\array_key_exists(self::LEGACY_MARKER, $attributes)) {
            unset($attributes[self::LEGACY_MARKER]);
            $locked = [];
        }

        return new self(
            nid: (string) ($raw['nid'] ?? ''),
            typeKey: (string) ($raw['type'] ?? ''),
            label: (string) ($raw['label'] ?? ''),
            code: isset($raw['code']) && $raw['code'] !== '' ? (string) $raw['code'] : null,
            attributes: $attributes,
            capabilityOverrides: \is_array($raw['capabilityOverrides'] ?? null) ? $raw['capabilityOverrides'] : null,
            locked: $locked,
            mutualized: (bool) ($raw['mutualized'] ?? false),
            mutualizedFrom: isset($raw['mutualizedFrom']) && $raw['mutualizedFrom'] !== '' ? (string) $raw['mutualizedFrom'] : null,
            sharedWith: \is_array($raw['sharedWith'] ?? null) ? array_values(array_map('strval', $raw['sharedWith'])) : [],
        );
    }

    /**
     * Empreinte du CONTENU du sous-arbre (types, libellés, codes, attributs),
     * indépendante des identifiants : sert à détecter qu'une source mutualisée
     * a changé depuis sa copie.
     */
    public function contentHash(): string
    {
        return md5((string) json_encode($this->contentArray()));
    }

    /** @return array<string, mixed> */
    private function contentArray(): array
    {
        $attributes = $this->attributes;
        unset($attributes['_sourceHash']);
        ksort($attributes);

        return [
            't' => $this->typeKey,
            'l' => $this->label,
            'c' => $this->code,
            'a' => $attributes,
            'k' => array_map(static fn (TreeNode $c) => $c->contentArray(), $this->children),
        ];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $out = [
            'nid' => $this->nid,
            'type' => $this->typeKey,
            'label' => $this->label,
        ];
        if ($this->code !== null && $this->code !== '') {
            $out['code'] = $this->code;
        }
        if ($this->attributes !== []) {
            $out['attributes'] = $this->attributes;
        }
        if ($this->capabilityOverrides !== null && $this->capabilityOverrides !== []) {
            $out['capabilityOverrides'] = $this->capabilityOverrides;
        }
        if ($this->locked !== []) {
            $out['locked'] = array_values($this->locked);
        }
        if ($this->mutualized) {
            $out['mutualized'] = true;
        }
        if ($this->mutualized && $this->sharedWith !== []) {
            $out['sharedWith'] = $this->sharedWith;
        }
        if ($this->mutualizedFrom !== null) {
            $out['mutualizedFrom'] = $this->mutualizedFrom;
        }
        if ($this->children !== []) {
            $out['children'] = array_map(static fn (TreeNode $c) => $c->toArray(), $this->children);
        }

        return $out;
    }
}
