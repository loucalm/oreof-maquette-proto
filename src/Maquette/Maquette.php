<?php

declare(strict_types=1);

namespace App\Maquette;

use App\Diplome\TypeDiplomeResolver;
use App\Entity\Formation;
use App\Diplome\Check\StructureGuard;
use App\Diplome\Check\StructureViolationException;
use App\Entity\FormationRevision;
use App\Maquette\Doc\MaquetteDoc;
use App\Maquette\Doc\TreeNode;
use App\Repository\FormationRepository;
use App\Repository\FormationRevisionRepository;
use App\Repository\NodeTypeRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Service unique de manipulation des maquettes.
 *
 * Une formation stocke sa maquette dans 3 colonnes JSON (`parametres`,
 * `dataParcours`, `arbre`). Ce service les hydrate en un MaquetteDoc
 * manipulable, et le resérialise. Toute création / modification / déplacement /
 * suppression de nœud, tout paramètre de formation ou de parcours, et l'export
 * passent par ici — plus aucune ligne `Node` en base.
 *
 * Historique : `open()` capture l'état complet de la formation tel qu'il est
 * au tout premier accès de la requête ; `save()` compare cet état « avant » à
 * l'état qui vient d'être écrit et, s'il diffère, l'archive dans une
 * FormationRevision (avec une description auto-générée) avant d'écraser —
 * aucun contrôleur n'a besoin de le déclencher explicitement.
 */
final class Maquette
{
    /** Nombre de révisions conservées par formation (purge à chaque save). */
    private const MAX_REVISIONS = 50;

    /** @var array<int, MaquetteDoc> cache par requête, fid → doc */
    private array $cache = [];

    /** @var array<int, array<string, mixed>> état complet au 1er open() de la requête, fid → snapshot */
    private array $before = [];

    /** true pendant restore() : revenir à un état passé n'est jamais bloqué par les bornes */
    private bool $bypassGuard = false;

    /** @var array<string, \App\Entity\NodeType>|null */
    private ?array $typeMap = null;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly NodeTypeRepository $types,
        private readonly FormationRepository $formations,
        private readonly FormationRevisionRepository $revisions,
        private readonly Completion $completion,
        private readonly StructureGuard $guard,
        private readonly TypeDiplomeResolver $versions,
    ) {
    }

    public function open(Formation $formation): MaquetteDoc
    {
        $id = $formation->getId() ?? spl_object_id($formation);
        $this->before[$id] ??= $this->snapshotOf($formation);

        return $this->cache[$id] ??= $this->hydrate($formation);
    }

    /**
     * @param FormationRevision|null $restoredFrom renseigné uniquement par restore() : la
     *                                              révision-cible restaurée, pour que l'historique
     *                                              puisse reconstituer le chemin actuel.
     */
    /**
     * @param bool $coalesce une rafale de modifications de même libellé (ex. saisie rapide, enregistrée
     *                       ligne à ligne) ne crée qu'UNE révision : l'état d'avant la rafale
     */
    public function save(Formation $formation, MaquetteDoc $doc, ?string $label = null, ?FormationRevision $restoredFrom = null, bool $coalesce = false): void
    {
        $doc->reindex();
        $id = $formation->getId() ?? spl_object_id($formation);
        $before = $this->before[$id] ?? null;

        if (!$this->bypassGuard) {
            try {
                $this->guard->assertAllowed($formation, null !== $before ? $this->hydrateRaw($formation, $before) : null, $doc);
            } catch (StructureViolationException $e) {
                unset($this->cache[$id]); // le doc modifié, refusé, ne doit pas survivre en cache
                throw $e;
            }
        }

        $formation->setArbre($doc->dumpTree());
        $formation->setDataParcours($doc->parcours);
        $formation->setParametres($doc->parametres);
        $formation->setStats($this->completion->docStats($doc));

        if ($before !== null && $formation->getId() !== null) {
            $after = $this->snapshotOf($formation);
            $label ??= $this->describeChange($before, $after);
            if ($label !== null && $coalesce && $this->continuesBurst($formation, $label)) {
                $label = null; // la révision de début de rafale couvre déjà cet état
            }
            if ($label !== null) {
                $revision = new FormationRevision($formation, $label, $before);
                if ($restoredFrom !== null) {
                    $revision->setRestoredFrom($restoredFrom);
                }
                $this->em->persist($revision);
                $this->revisions->pruneOlderThan($formation, self::MAX_REVISIONS);
            }
        }
        // une modification normale invalide le « rétablir » en attente
        if ($formation->getRedoSnapshot() !== []) {
            $formation->setRedoSnapshot([]);
        }

        $this->em->flush();

        $this->before[$id] = $this->snapshotOf($formation);
        $this->cache[$id] = $doc;
    }

    /**
     * Enregistre la structure de départ générée d'après le type de diplôme, sans le garde : les
     * obligations encore à remplir (ex. « au moins 1 EC Stage dans le dernier semestre ») y sont des
     * écarts de départ, qui servent de référence aux modifications suivantes (cf. StructureGuard).
     */
    public function saveGenerated(Formation $formation, MaquetteDoc $doc, string $label): void
    {
        $this->bypassGuard = true;
        try {
            $this->save($formation, $doc, $label);
        } finally {
            $this->bypassGuard = false;
        }
    }

    /**
     * Réapplique l'état d'une révision comme état courant. L'état remplacé
     * est lui-même archivé (via save()) : une restauration reste annulable.
     */
    public function restore(Formation $formation, FormationRevision $revision): void
    {
        $this->open($formation); // capture l'état courant comme « avant », pour cette restauration
        $snap = $revision->getSnapshot();
        $this->applySnapshotScalars($formation, $snap);

        $doc = $this->hydrateRaw($formation, $snap);
        $this->bypassGuard = true;
        try {
            $this->save($formation, $doc, sprintf('Restauration de l’état du %s', $revision->getCreatedAt()->format('d/m/Y à H:i')), $revision);
        } finally {
            $this->bypassGuard = false;
        }
    }

    /** Y a-t-il une modification à annuler (bandeau d'actions) ? */
    public function canUndo(Formation $formation): bool
    {
        return $formation->getId() !== null && $this->revisions->findRecentFor($formation, 1) !== [];
    }

    /** Y a-t-il un « annuler » précédent à rétablir ? */
    public function canRedo(Formation $formation): bool
    {
        return $formation->getRedoSnapshot() !== [];
    }

    /**
     * Annule la dernière modification enregistrée : bascule l'état courant vers
     * la révision la plus récente, et range l'état quitté dans le tampon
     * « rétablir » (1 seul niveau — cf. redo()). La révision consommée est
     * retirée de l'historique : son contenu vit désormais dans ce tampon.
     */
    public function undo(Formation $formation): bool
    {
        $this->open($formation);
        $top = $this->revisions->findRecentFor($formation, 1);
        if ($top === []) {
            return false;
        }
        $revision = $top[0];

        $formation->setRedoSnapshot($this->snapshotOf($formation));
        $doc = $this->applySnapshot($formation, $revision->getSnapshot());
        $this->em->remove($revision);
        $this->finishSnapshotSwitch($formation, $doc);

        return true;
    }

    /** Réapplique l'état quitté par le dernier undo() (cf. undo()). */
    public function redo(Formation $formation): bool
    {
        $this->open($formation);
        $snap = $formation->getRedoSnapshot();
        if ($snap === []) {
            return false;
        }

        $this->em->persist(new FormationRevision($formation, 'Avant rétablissement', $this->snapshotOf($formation)));
        $this->revisions->pruneOlderThan($formation, self::MAX_REVISIONS);

        $formation->setRedoSnapshot([]);
        $doc = $this->applySnapshot($formation, $snap);
        $this->finishSnapshotSwitch($formation, $doc);

        return true;
    }

    /** Recalcule et persiste le cache de stats sans autre modification (amorçage). */
    public function refreshStats(Formation $formation): void
    {
        $formation->setStats($this->completion->docStats($this->open($formation)));
        $this->em->flush();
    }

    /** @return list<FormationRevision> les plus récentes d'abord */
    public function history(Formation $formation): array
    {
        return $this->revisions->findRecentFor($formation, self::MAX_REVISIONS);
    }

    /**
     * Historique annoté du « chemin actuel » : quand une restauration a eu lieu,
     * tout ce qui se trouve entre l'état courant et l'état restauré a été
     * écarté (toujours consultable/restaurable, mais ce n'est plus l'ascendance
     * de l'état actuel). Repère aussi la ligne qui EST l'état actuel, le cas
     * échéant (uniquement juste après une restauration : sinon l'état courant
     * a avancé au-delà de toute ligne de l'historique).
     *
     * Algorithme (le journal est linéaire, jamais arborescent — pas besoin de
     * pile) : on descend la liste (la plus récente d'abord). Tant qu'aucune
     * restauration n'a été rencontrée, chaque ligne est sur le chemin actuel.
     * Dès qu'on croise une ligne « Restauration » on ouvre une plage écartée
     * jusqu'à sa cible (`restoredFrom`) ; la cible referme la plage. Cette
     * cible n'est l'état actuel que si la plage a été ouverte par la toute
     * première ligne (la plus récente) — sinon une modification normale a eu
     * lieu depuis cette restauration-là, et l'état actuel a avancé au-delà de
     * toute ligne de l'historique (aucune ligne n'est alors « current »).
     * Une cible qui est elle-même une restauration rouvre aussitôt une
     * nouvelle plage : les restaurations en chaîne se résolvent sans
     * complexité supplémentaire.
     *
     * @return list<array{revision: FormationRevision, status: 'current'|'path'|'superseded'}>
     */
    public function historyWithStatus(Formation $formation): array
    {
        $skipUntilId = null;
        $skipOpenedByTop = false;
        $rows = [];

        foreach ($this->history($formation) as $index => $r) {
            if ($skipUntilId !== null) {
                if ($r->getId() !== $skipUntilId) {
                    $rows[] = ['revision' => $r, 'status' => 'superseded'];
                    continue;
                }
                $rows[] = ['revision' => $r, 'status' => $skipOpenedByTop ? 'current' : 'path'];
                $skipUntilId = null;
            } else {
                $rows[] = ['revision' => $r, 'status' => 'path'];
            }

            if ($r->getRestoredFrom() !== null) {
                $skipOpenedByTop = 0 === $index;
                $skipUntilId = $r->getRestoredFrom()->getId();
            }
        }

        return $rows;
    }

    /**
     * Avant suppression définitive de la formation (sinon révisions orphelines). La maquette ouverte est aussi
     * oubliée : une formation créée ensuite dans le même processus peut reprendre le même identifiant.
     */
    public function deleteHistory(Formation $formation): void
    {
        $this->revisions->deleteAllFor($formation);
        // la suppression en masse ne touche pas les révisions déjà chargées : elles ne doivent plus être suivies
        foreach ($this->em->getUnitOfWork()->getIdentityMap()[FormationRevision::class] ?? [] as $revision) {
            if ($revision instanceof FormationRevision && $revision->getFormation() === $formation) {
                $this->em->detach($revision);
            }
        }
        if (null !== $formation->getId()) {
            unset($this->cache[$formation->getId()], $this->before[$formation->getId()]);
        }
    }

    /**
     * Nœuds mutualisés d'autres formations, d'une clé de type donnée.
     * Chaque nœud porte sa formation d'origine (`->getFormation()`).
     *
     * @return list<TreeNode>
     */
    public function findMutualized(Formation $exclude, string $typeKey, ?TreeNode $host = null): array
    {
        $out = [];
        foreach ($this->formations->findAll() as $other) {
            if ($other === $exclude) {
                continue;
            }
            foreach ($this->open($other)->allNodes() as $node) {
                if ($node->mutualized && $node->typeKey === $typeKey && $this->canAttach($node, $exclude, $host)) {
                    $out[] = $node;
                }
            }
        }

        return $out;
    }

    /**
     * Un nœud mutualisé est accessible à la formation (et au parcours de l'emplacement $host) si sa
     * liste d'accès est vide (toutes les formations) ou cite sa composante, la formation ou l'un des
     * parcours qui contiennent l'emplacement.
     */
    public function canAttach(TreeNode $source, Formation $formation, ?TreeNode $host = null): bool
    {
        $scopes = $source->getSharedWith();
        if ([] === $scopes) {
            return true;
        }
        $allowed = ['formation:'.$formation->getId()];
        if (null !== $formation->getComposante() && '' !== $formation->getComposante()) {
            $allowed[] = 'composante:'.$formation->getComposante();
        }
        for ($n = $host; null !== $n; $n = $n->getParent()) {
            if ($n->isParcours()) {
                $allowed[] = 'parcours:'.$formation->getId().':'.$n->nid;
            }
        }

        return [] !== array_intersect($scopes, $allowed);
    }

    /** Nombre de nœuds d'un type donné, toutes formations confondues. */
    public function countNodesOfType(string $typeKey): int
    {
        $count = 0;
        foreach ($this->formations->findAll() as $formation) {
            foreach ($this->open($formation)->allNodes() as $node) {
                if ($node->typeKey === $typeKey) {
                    ++$count;
                }
            }
        }

        return $count;
    }

    // ─── interne ───

    /** @param array<string, mixed> $snap */
    private function applySnapshotScalars(Formation $formation, array $snap): void
    {
        $formation
            ->setName((string) ($snap['name'] ?? $formation->getName()))
            ->setDiplome($snap['diplome'] ?? null)
            ->setDomaine($snap['domaine'] ?? null)
            ->setComposante($snap['composante'] ?? null)
            ->setAvecParcours((bool) ($snap['avecParcours'] ?? false))
            ->setEctsTotal($snap['ectsTotal'] ?? null)
            ->setCalendarSpan($snap['calendarSpan'] ?? null)
            ->setCalendarUnit($snap['calendarUnit'] ?? null)
            ->setStructure((array) ($snap['structure'] ?? []));
    }

    /** Applique les scalaires d'un snapshot et retourne le doc hydraté correspondant. */
    private function applySnapshot(Formation $formation, array $snap): MaquetteDoc
    {
        $this->applySnapshotScalars($formation, $snap);

        return $this->hydrateRaw($formation, $snap);
    }

    /**
     * Écrit un doc comme état courant SANS créer de révision (undo()/redo()
     * gèrent eux-mêmes l'historique et le tampon de rétablissement).
     */
    private function finishSnapshotSwitch(Formation $formation, MaquetteDoc $doc): void
    {
        $doc->reindex();
        $formation->setArbre($doc->dumpTree());
        $formation->setDataParcours($doc->parcours);
        $formation->setParametres($doc->parametres);
        $formation->setStats($this->completion->docStats($doc));
        $this->em->flush();

        $id = $formation->getId() ?? spl_object_id($formation);
        $this->before[$id] = $this->snapshotOf($formation);
        $this->cache[$id] = $doc;
    }

    /** @return array<string, \App\Entity\NodeType> */
    private function typeMap(): array
    {
        return $this->typeMap ??= $this->types->findAllIndexed();
    }

    private function hydrate(Formation $formation): MaquetteDoc
    {
        return $this->hydrateRaw($formation, $this->snapshotOf($formation));
    }

    /** @param array<string, mixed> $snap */
    private function hydrateRaw(Formation $formation, array $snap): MaquetteDoc
    {
        $types = $this->typeMap();
        $forms = $this->formMap($formation);
        $doc = new MaquetteDoc($formation, $types, $forms);
        $doc->parametres = (array) ($snap['parametres'] ?? []);
        $doc->parcours = (array) ($snap['dataParcours'] ?? []);

        $doc->roots = array_values(array_filter(array_map(
            fn (array $raw) => $this->buildNode($raw, $types, $forms),
            (array) ($snap['arbre'] ?? []),
        )));
        $doc->reindex();

        return $doc;
    }

    /** État complet et restaurable d'une formation. @return array<string, mixed> */
    private function snapshotOf(Formation $formation): array
    {
        return [
            'name' => $formation->getName(),
            'diplome' => $formation->getDiplome(),
            'domaine' => $formation->getDomaine(),
            'composante' => $formation->getComposante(),
            'avecParcours' => $formation->isAvecParcours(),
            'ectsTotal' => $formation->getEctsTotal(),
            'calendarSpan' => $formation->getCalendarSpan(),
            'calendarUnit' => $formation->getCalendarUnit(),
            'structure' => $formation->getStructure(),
            'parametres' => $formation->getParametres(),
            'dataParcours' => $formation->getDataParcours(),
            'arbre' => $formation->getArbre(),
        ];
    }

    /**
     * Description courte et automatique du changement entre 2 snapshots, pour
     * l'historique — aucun contrôleur n'a besoin de fournir de libellé.
     * `null` = rien n'a changé (pas de révision à créer).
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private function describeChange(array $before, array $after): ?string
    {
        if ($before == $after) {
            return null;
        }
        if ($before['avecParcours'] !== $after['avecParcours']) {
            return $after['avecParcours'] ? 'Bascule avec parcours' : 'Bascule sans parcours';
        }

        if ($before['arbre'] !== $after['arbre']) {
            $oldIds = $this->flattenIds($before['arbre']);
            $newIds = $this->flattenIds($after['arbre']);
            $added = array_diff($newIds, $oldIds);
            $removed = array_diff($oldIds, $newIds);

            if ($removed !== [] && $added === []) {
                return 1 === \count($removed) ? 'Suppression d’un ELP' : \sprintf('Suppression de %d ELP', \count($removed));
            }
            if ($added !== [] && $removed === []) {
                return 1 === \count($added) ? 'Ajout d’un ELP' : \sprintf('Ajout de %d ELP', \count($added));
            }
            if ($added !== [] && $removed !== []) {
                return 'Structure réorganisée';
            }

            return 'ELP modifié(s) ou déplacé(s)';
        }
        if ($before['parametres'] !== $after['parametres']) {
            return 'Paramètres de la formation modifiés';
        }
        if ($before['dataParcours'] !== $after['dataParcours']) {
            return 'Paramètres d’un parcours modifiés';
        }
        if ($before['structure'] !== $after['structure']) {
            return 'Squelette de la formation modifié';
        }

        return 'Informations générales modifiées';
    }

    /**
     * @param list<array<string, mixed>> $nodes
     *
     * @return list<string>
     */
    private function flattenIds(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $n) {
            $out[] = (string) ($n['nid'] ?? '');
            if (!empty($n['children'])) {
                $out = array_merge($out, $this->flattenIds($n['children']));
            }
        }

        return $out;
    }

    /**
     * Formulaires recopiés par la version de la formation, par clé de type d'élément.
     *
     * @return array<string, \App\Entity\NodeType>
     */
    private function formMap(Formation $formation): array
    {
        $out = [];
        foreach ($this->versions->configFor($formation)?->elementForms ?? [] as $typeKey => $formKey) {
            if (null !== ($form = $this->types->findOneByKey($formKey))) {
                $out[$typeKey] = $form;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed>                   $raw
     * @param array<string, \App\Entity\NodeType>    $types
     * @param array<string, \App\Entity\NodeType>    $forms
     */
    private function buildNode(array $raw, array $types, array $forms = []): ?TreeNode
    {
        $node = TreeNode::fromArray($raw);
        $type = $types[$node->typeKey] ?? null;
        if ($type === null) {
            return null; // type inconnu : on ignore silencieusement (proto)
        }
        $node->bindType($type);
        $node->bindForm($forms[$node->typeKey] ?? $type);

        foreach ((array) ($raw['children'] ?? []) as $childRaw) {
            if (\is_array($childRaw)) {
                $child = $this->buildNode($childRaw, $types, $forms);
                if ($child !== null) {
                    $child->parent = $node;
                    $node->children[] = $child;
                }
            }
        }

        return $node;
    }

    /** La dernière révision porte-t-elle ce libellé et date-t-elle de moins de 10 minutes ? */
    private function continuesBurst(Formation $formation, string $label): bool
    {
        $top = $this->revisions->findRecentFor($formation, 1)[0] ?? null;

        return null !== $top
            && $top->getLabel() === $label
            && $top->getCreatedAt() > new \DateTimeImmutable('-10 minutes');
    }

    /**
     * Source d'un nœud raccroché (mutualisé depuis une autre formation) et
     * état de synchronisation : la source a-t-elle changé depuis la copie ?
     *
     * @return array{formation: ?Formation, node: ?\App\Maquette\Doc\TreeNode, changed: bool}|null
     */
    public function mutualizationSource(\App\Maquette\Doc\TreeNode $node): ?array
    {
        $from = $node->getMutualizedFrom();
        if (null === $from || !str_contains($from, ':')) {
            return null;
        }
        [$fid, $nid] = explode(':', $from, 2);
        $formation = $this->formations->find((int) $fid);
        $source = null !== $formation ? $this->open($formation)->node($nid) : null;
        $stored = $node->getAttribute('_sourceHash');

        return [
            'formation' => $formation,
            'node' => $source,
            'changed' => null !== $source && \is_string($stored) && $stored !== $source->contentHash(),
        ];
    }
}
