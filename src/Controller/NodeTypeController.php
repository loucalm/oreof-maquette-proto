<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\FieldDef;
use App\Entity\NodeType;
use App\FieldType\FieldTypeRegistry;
use App\Diplome\Spec\CanvasEntry;
use App\Diplome\Spec\CanvasSpec;
use App\Formulaire\CanvasResolver;
use App\Formulaire\Copy\FieldGrafter;
use App\Formulaire\Copy\FieldProposer;
use App\Formulaire\Copy\MissingOriginFields;
use App\Formulaire\FormResolver;
use App\Formulaire\Preview\PreviewStarter;
use App\Formulaire\FormUsage;
use App\Formulaire\ResolvedField;
use App\Formulaire\VariantFactory;
use App\Enum\FormScope;
use App\Enum\NodeFamily;
use App\Enum\NodeKind;
use App\Maquette\Maquette;
use App\Repository\FieldDefRepository;
use App\Repository\NodeTypeRepository;
use App\Repository\ReferentielRepository;
use App\Twig\RoleExtension;
use App\Validation\TabValidator;
use App\Validation\ValidationRule;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * Admin des types de nœuds — c'est ici que « rien n'est figé » : le responsable
 * crée les types et leur formulaire associé (via FieldDef, catalogue partagé).
 * La hiérarchie est propre à chaque formation (Formation::structure), pas au type.
 */
final class NodeTypeController extends AbstractController
{
    /** Onglets d'un formulaire d'ELP lus en dur par le panneau d'un nœud : ni renommés ni supprimés. */
    private const ELP_RESERVED_TABS = ['props', 'volume_horaire', 'mccc'];

    /**
     * Clés internes, jamais choisies à la main par un admin : « Bloc de choix »
     * n'existe qu'en convertissant un ELP déjà en place (cf.
     * MaquetteExtension::typesAllowedFor()), les types « compétence » sont
     * gérés depuis l'éditeur BCC (BccController) — ni l'un ni l'autre n'a sa
     * place dans la liste éditable des ELP.
     */
    private const INTERNAL_KEYS = ['bloc_choix'];

    public function __construct(
        private readonly FieldTypeRegistry $fieldTypes,
        private readonly TabValidator $validator,
        private readonly FormResolver $forms,
        private readonly FormUsage $usage,
        private readonly MissingOriginFields $missingOrigin,
        private readonly FieldProposer $proposer,
        private readonly NodeTypeRepository $types,
        private readonly VariantFactory $variants,
    ) {
    }

    #[Route('/node-types', name: 'node_type_index', methods: ['GET'])]
    public function index(NodeTypeRepository $repo): Response
    {
        $all = $repo->findAllOrdered();
        $isElp = static fn (NodeType $t) => NodeFamily::Parameter !== $t->getFamily()
            && NodeFamily::Competence !== $t->getFamily()
            && !\in_array($t->getKey(), self::INTERNAL_KEYS, true);

        return $this->render('node_type/index.html.twig', [
            'library' => $this->library(array_values(array_filter($all, static fn (NodeType $t) => NodeFamily::Parameter === $t->getFamily()))),
            'elpTypes' => array_values(array_filter($all, $isElp)),
        ]);
    }

    /**
     * Un formulaire de fiche utilisé par des formations ne se modifie qu'avec la confirmation
     * d'impact (`confirmImpact`), comme une version de type de diplôme utilisée : la
     * modification s'applique aussitôt à toutes les formations concernées.
     */
    private function impactGuard(NodeType $nodeType, Request $request): ?Response
    {
        if (NodeFamily::Parameter !== $nodeType->getFamily() || $request->request->getBoolean('confirmImpact') || [] === $this->usage->formationsConcerned($nodeType)) {
            return null;
        }
        if ($request->isXmlHttpRequest()) {
            return new Response(null, Response::HTTP_CONFLICT);
        }
        $this->addFlash('warning', 'Ce formulaire est utilisé par des formations : cochez la confirmation d’impact pour le modifier.');

        return $this->redirectToRoute('node_type_edit', ['id' => $nodeType->getId()]);
    }

    /** Formulaire de fiche : ses réglages de champ (libellé, aide, obligatoire, onglet, ordre) lui sont propres. */
    private static function isFicheForm(NodeType $nodeType): bool
    {
        return NodeFamily::Parameter === $nodeType->getFamily();
    }

    /** Formulaire d'une fiche affichée sur une formation (formation, parcours) : l'aperçu s'ouvre sur une vraie formation. */
    private static function isPreviewable(NodeType $nodeType): bool
    {
        return self::isFicheForm($nodeType) && \in_array($nodeType->getScope()?->value, CanvasSpec::FORMATION_FICHES, true);
    }

    /** Champ verrouillé (cf. FieldDef::isLocked()) : visible/déplaçable dans le constructeur, jamais éditable ni retirable depuis là. */
    private function assertFieldEditable(FieldDef $field, NodeType $nodeType): ?Response
    {
        if (!$field->isLocked()) {
            return null;
        }
        $this->addFlash('warning', sprintf(
            '« %s » est un champ verrouillé : il écrit directement sur une propriété dédiée, sa définition ne peut pas être modifiée ici.',
            $field->getLabel(),
        ));

        return $this->redirectToRoute('node_type_edit', ['id' => $nodeType->getId()]);
    }

    #[Route('/node-types/new', name: 'node_type_new', methods: ['GET', 'POST'])]
    #[Route('/node-types/{id}/edit', name: 'node_type_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, EntityManagerInterface $em, ReferentielRepository $referentiels, FieldDefRepository $fields, NodeTypeRepository $types, RoleExtension $roles, ?NodeType $nodeType = null): Response
    {
        $isNew = $nodeType === null;
        if ($request->isMethod('POST')) {
            if (!$isNew && null !== ($blocked = $this->impactGuard($nodeType, $request))) {
                return $blocked;
            }
            $label = trim((string) $request->request->get('label')) ?: 'Type';
            // la clé n'est saisie que par le super-admin ; sinon générée (création) ou conservée (édition)
            $key = $roles->isSuperAdmin() ? trim((string) $request->request->get('key')) : '';
            if ('' === $key) {
                $key = $isNew ? $this->uniqueKey($label, $types) : $nodeType->getKey();
            }
            // la clé d'un formulaire désigné par un canevas, ou dont dérive une variante, ne change pas
            if (!$isNew && $key !== $nodeType->getKey() && ($this->usage->isUsed($nodeType) || $this->usage->hasVariants($nodeType))) {
                $this->addFlash('warning', sprintf('La clé de « %s » ne peut pas changer : des canevas de diplôme ou des variantes la désignent.', $nodeType->getLabel()));
                $key = $nodeType->getKey();
            }
            $owner = $types->findOneByKey($key);
            if (null !== $owner && $owner !== $nodeType) {
                $this->addFlash('warning', sprintf('La clé « %s » est déjà prise par « %s ».', $key, $owner->getLabel()));

                return $isNew ? $this->redirectToRoute('node_type_new') : $this->redirectToRoute('node_type_edit', ['id' => $nodeType->getId()]);
            }

            if ($isNew) {
                $nodeType = new NodeType($key, $label);
                $nodeType->setFamily(NodeFamily::from((string) $request->request->get('family', 'structural')));
                $em->persist($nodeType);
            } else {
                $nodeType->setKey($key)->setLabel($label);
            }

            $nodeType
                ->setIcon(trim((string) $request->request->get('icon')) ?: null)
                ->setPosition($request->request->getInt('position'));

            // le reste des propriétés ne concerne pas les sections « Parameter » (Organisation, Présentation…)
            if (NodeFamily::Parameter !== $nodeType->getFamily()) {
                $nodeType
                    ->setKind(NodeKind::from((string) $request->request->get('kind', 'structurel')))
                    ->setEctsTarget($request->request->get('ectsTarget') !== '' ? $request->request->getInt('ectsTarget') : null)
                    ->setNumbered($request->request->getBoolean('numbered'))
                    ->setNumberStyle((string) $request->request->get('numberStyle', 'decimal'))
                    // case « numérotation héritée » = polarité inverse de globalNumbering (héritée = contextuel = pas global)
                    ->setGlobalNumbering(!$request->request->getBoolean('heritee'))
                    ->setChoiceTransformable($request->request->getBoolean('choiceTransformable'));

                $this->applyElementLevel($nodeType, $request, $types);
                $this->setCapability($nodeType, 'mutualisable', $request->request->getBoolean('mutualisable'), true);
            }

            $em->flush();
            $this->addFlash('success', 'Type enregistré.');

            return $this->redirectToRoute('node_type_edit', ['id' => $nodeType->getId()]);
        }

        return $this->render('node_type/edit.html.twig', [
            'nodeType' => $nodeType,
            'isNew' => $isNew,
            'kinds' => NodeKind::cases(),
            'fieldTypes' => $this->fieldTypes->choices(),
            'fieldTypesConfig' => $this->fieldTypes->editorConfig(),
            'referentiels' => $referentiels->allOrdered(),
            'form' => $isNew ? [] : $this->formBuilderData($nodeType, $fields),
            'rules' => $isNew ? [] : $this->rulesByTab($nodeType),
            'tabsFixed' => !$isNew && $this->tabsFixed($nodeType),
            // copie : son socle (recopié du modèle de base) est figé, comme un verrou imposé par le départ
            'ancestorLocked' => $isNew ? [] : ($nodeType->isCopy() ? $nodeType->getLockedCapabilities() : $this->ancestorLocked($nodeType)),
            'missingOriginFields' => $isNew ? [] : $this->missingOrigin->missing($nodeType),
            'removal' => $isNew || 0 === $request->query->getInt('retrait') ? null : $this->removal($nodeType, $request->query->getInt('retrait'), $fields),
            'proposal' => $isNew || '' === ($proposed = (string) $request->query->get('propose')) ? null : $this->proposal($nodeType, $proposed),
            'reservedTabs' => $isNew || self::isFicheForm($nodeType) ? [] : self::ELP_RESERVED_TABS,
            'catalog' => $fields->allOrdered(),
            'usage' => $isNew || !self::isFicheForm($nodeType) ? [] : $this->usage->versionsUsing($nodeType),
            'concerned' => $isNew || !self::isFicheForm($nodeType) ? [] : $this->usage->formationsConcerned($nodeType),
            'newParentFields' => !$isNew && $nodeType->isVariant() ? $this->forms->newParentFields($nodeType) : [],
            'previewable' => !$isNew && self::isPreviewable($nodeType),
            'retour' => $this->rememberedReturn($request, $nodeType),
            'embedded' => self::isEmbedded($request),
        ]);
    }

    #[Route('/node-types/{id}/delete', name: 'node_type_delete', methods: ['POST'])]
    public function delete(NodeType $nodeType, EntityManagerInterface $em, Maquette $maquette): Response
    {
        if ($nodeType->isSystem()) {
            $this->addFlash('warning', sprintf('« %s » est un type du socle : il ne peut pas être supprimé.', $nodeType->getLabel()));

            return $this->redirectToRoute('node_type_index');
        }

        if ($this->usage->isUsed($nodeType) || $this->usage->hasVariants($nodeType)) {
            $this->addFlash('warning', sprintf('Impossible de supprimer « %s » : un canevas de diplôme l’utilise, ou une variante en dérive.', $nodeType->getLabel()));

            return $this->redirectToRoute('node_type_index');
        }

        $used = $maquette->countNodesOfType($nodeType->getKey());
        if ($used > 0) {
            $this->addFlash('warning', sprintf(
                'Impossible de supprimer « %s » : %d ELP l’utilisent encore.',
                $nodeType->getLabel(),
                $used,
            ));

            return $this->redirectToRoute('node_type_index');
        }

        $em->remove($nodeType);
        $em->flush();
        $this->addFlash('info', 'Type supprimé.');

        return $this->redirectToRoute('node_type_index');
    }

    /**
     * Associe un champ au formulaire de ce type : réutilise le FieldDef existant
     * si la clé existe déjà dans le catalogue (ignore alors le reste du
     * formulaire), sinon en crée un nouveau.
     */
    /**
     * Socle d'une copie (formulaire d'un type de diplôme) : fixé par le modèle de base, un champ du socle
     * ne peut y être ni retiré, ni masqué, ni rendu facultatif.
     */
    private function socleRefusal(NodeType $nodeType, FieldDef $field): ?Response
    {
        if (!$nodeType->isCopy() || !$nodeType->isCapabilityLocked($field->getKey())) {
            return null;
        }
        $this->addFlash('warning', sprintf('« %s » fait partie du socle : il ne peut pas être retiré, masqué ni rendu facultatif.', $field->getLabel()));

        return $this->redirectToRoute('node_type_edit', ['id' => $nodeType->getId()]);
    }

    /** Ajoute un champ du modèle de base aux copies cochées (les autres ne changent pas). */
    #[Route('/administration/node-types/{id}/champs/{key}/proposer', name: 'node_type_field_propose', methods: ['POST'])]
    public function fieldPropose(NodeType $nodeType, string $key, Request $request, EntityManagerInterface $em): Response
    {
        $targets = array_map('intval', $request->request->all('targets'));
        $done = $this->proposer->apply($nodeType, $key, $targets);
        $em->flush();
        $this->addFlash('success', [] === $done
            ? 'Le champ reste seulement dans le modèle de base.'
            : sprintf('Champ ajouté à %d type(s) de diplôme : %s.', \count($done), implode(', ', array_map(static fn (NodeType $t) => $t->getOwnerVersion()->getTypeDiplome()->getLabel().' '.$t->getOwnerVersion()->getAnneeUniversitaire(), $done))));

        return $this->redirectToRoute('node_type_edit', ['id' => $nodeType->getId()]);
    }

    /** Champ du formulaire d'origine absent de la copie, ajouté après coup avec le tag « ajouté ». */
    #[Route('/administration/node-types/{id}/champs-du-modele/{key}', name: 'node_type_origin_field_add', methods: ['POST'])]
    public function originFieldAdd(NodeType $nodeType, string $key, Request $request, EntityManagerInterface $em): Response
    {
        if (null !== ($blocked = $this->impactGuard($nodeType, $request))) {
            return $blocked;
        }
        if (!$this->missingOrigin->add($nodeType, $key)) {
            throw $this->createNotFoundException();
        }
        $em->flush();
        $this->addFlash('success', 'Champ du modèle ajouté à ce formulaire.');

        return $this->redirectToRoute('node_type_edit', ['id' => $nodeType->getId()]);
    }

    #[Route('/administration/node-types/{id}/champs', name: 'node_type_field_add', methods: ['POST'])]
    public function fieldAdd(NodeType $nodeType, Request $request, EntityManagerInterface $em, FieldDefRepository $fields): Response
    {
        if (null !== ($blocked = $this->impactGuard($nodeType, $request))) {
            return $blocked;
        }

        $label = trim((string) $request->request->get('label')) ?: 'Champ';
        $key = trim((string) $request->request->get('key'))
            ?: (new AsciiSlugger())->slug($label)->lower()->toString();

        $existing = $fields->findOneByKey($key);
        // un champ ajouté se place à la fin du formulaire (et donc de son onglet)
        $end = $this->lastPosition($nodeType, $fields) + 5;
        if (null !== $existing) {
            $this->addFlash('info', sprintf('Champ existant « %s » réutilisé tel quel.', $existing->getLabel()));
            // formulaire de fiche : l'onglet est propre au formulaire, le champ réutilisé va dans l'onglet demandé
            $tab = trim((string) $request->request->get('tab'));
            if (self::isFicheForm($nodeType) && '' !== $tab && $tab !== $existing->getTab()) {
                $nodeType->setFieldSetting($key, ['tab' => $tab, 'position' => $end]);
            }
        } else {
            $field = (new FieldDef($key, $label))
                ->setTab((string) $request->request->get('tab', 'props'))
                ->setPosition($end);
            $this->applyFieldRequest($field, $request);
            $em->persist($field);
        }

        // dans une copie, le socle est fixé par le modèle de base : un champ ajouté n'est jamais verrouillé
        $this->setCapability($nodeType, $key, true, $nodeType->isCopy() || $request->request->getBoolean('togglable'));
        if ($nodeType->isCopy()) {
            $nodeType->setFieldSetting($key, ['addedAt' => FieldGrafter::today()]);
        }
        $em->flush();
        $this->addFlash('success', 'Champ ajouté au formulaire.');

        // modèle de base : proposer le champ aux types de diplôme dont la copie en descend
        if ([] !== $this->proposer->candidates($nodeType, $key)) {
            return $this->redirectToRoute('node_type_edit', ['id' => $nodeType->getId(), 'propose' => $key]);
        }

        return $this->redirectToRoute('node_type_edit', ['id' => $nodeType->getId()]);
    }

    /** Modifie le FieldDef partagé (impacte tous les types qui l'utilisent) + son état togglable pour CE type. */
    #[Route('/administration/node-types/{id}/champs/{fieldId}', name: 'node_type_field_edit', methods: ['POST'], requirements: ['fieldId' => '\d+'])]
    public function fieldEdit(NodeType $nodeType, int $fieldId, Request $request, EntityManagerInterface $em, FieldDefRepository $fields): Response
    {
        if (null !== ($blocked = $this->impactGuard($nodeType, $request))) {
            return $blocked;
        }

        $field = $fields->find($fieldId);
        if (null === $field || !\array_key_exists($field->getKey(), $this->forms->capabilities($nodeType))) {
            throw $this->createNotFoundException();
        }
        if (null !== ($blocked = $this->assertFieldEditable($field, $nodeType))) {
            return $blocked;
        }

        if (!$request->request->getBoolean('required') && null !== ($blocked = $this->socleRefusal($nodeType, $field))) {
            return $blocked;
        }

        $label = trim((string) $request->request->get('label'));
        if (self::isFicheForm($nodeType)) {
            // libellé, aide, obligatoire et onglet sont propres à ce formulaire ; le type et ses options restent partagés
            $settings = '' !== $label ? ['label' => $label] : [];
            if ('separator' !== $field->getType()) {
                $settings += [
                    'help' => trim((string) $request->request->get('help')) ?: null,
                    'required' => $request->request->getBoolean('required'),
                ];
                if ($request->request->has('tab')) {
                    $settings['tab'] = (string) $request->request->get('tab');
                }
                $this->applyFieldRequest($field, $request, false);
            }
            $nodeType->setFieldSetting($field->getKey(), $settings);
        } else {
            $field->setLabel('' !== $label ? $label : $field->getLabel());
            // un séparateur n'a qu'un libellé — inutile (et dangereux) de repasser par applyFieldRequest,
            // qui réinitialiserait son type faute des autres champs du formulaire complet.
            if ('separator' !== $field->getType()) {
                $field->setTab((string) $request->request->get('tab', $field->getTab()));
                $this->applyFieldRequest($field, $request);
            }
            $this->setCapability($nodeType, $field->getKey(), true, $request->request->getBoolean('togglable'));
        }
        $em->flush();
        $this->addFlash('success', 'Champ modifié.');

        return $this->redirectToRoute('node_type_edit', ['id' => $nodeType->getId()]);
    }

    /** Insère un séparateur (ligne d'organisation) en fin de cet onglet, pour ce type. */
    #[Route('/administration/node-types/{id}/champs/separateur', name: 'node_type_separator_add', methods: ['POST'])]
    public function separatorAdd(NodeType $nodeType, Request $request, EntityManagerInterface $em, FieldDefRepository $fields): Response
    {
        if (null !== ($blocked = $this->impactGuard($nodeType, $request))) {
            return $blocked;
        }

        $tab = (string) $request->request->get('tab', 'props');
        $label = trim((string) $request->request->get('label')) ?: 'Séparateur';
        $key = 'sep_'.bin2hex(random_bytes(4));

        $tabFields = array_filter($fields->allOrdered(), static fn (FieldDef $f) => $f->getTab() === $tab);
        $maxPosition = array_reduce($tabFields, static fn (int $max, FieldDef $f) => max($max, $f->getPosition()), 0);

        $separator = (new FieldDef($key, $label))
            ->setType('separator')
            ->setTab($tab)
            ->setPosition($maxPosition + 5);
        $em->persist($separator);

        $this->setCapability($nodeType, $key, true, true);
        $em->flush();
        $this->addFlash('success', 'Séparateur ajouté.');

        return $this->redirectToRoute('node_type_edit', ['id' => $nodeType->getId()]);
    }

    /**
     * Réordonne les champs/séparateurs d'un onglet par glisser-déposer — les
     * positions déjà utilisées par cet onglet sont juste réattribuées dans le
     * nouvel ordre, ce qui laisse les autres onglets (et donc leur ordre
     * d'apparition) inchangés.
     */
    #[Route('/administration/node-types/{id}/champs/{tab}/reordonner', name: 'node_type_fields_reorder', methods: ['POST'])]
    public function fieldsReorder(NodeType $nodeType, string $tab, Request $request, EntityManagerInterface $em, FieldDefRepository $fields): Response
    {
        if (null !== ($blocked = $this->impactGuard($nodeType, $request))) {
            return $blocked;
        }

        if (self::isFicheForm($nodeType)) {
            $positions = [];
            $keys = [];
            foreach ($this->forms->fields($nodeType, true) as $f) {
                if ($f->tab === $tab) {
                    $keys[] = $f->getKey();
                    $positions[] = $f->position;
                }
            }
            sort($positions);
            foreach (array_values(array_intersect((array) $request->request->all('chain'), $keys)) as $i => $key) {
                $nodeType->setFieldSetting($key, ['position' => $positions[$i] ?? end($positions)]);
            }
        } else {
            $byKey = [];
            $positions = [];
            foreach ($fields->allOrdered() as $f) {
                if ($f->getTab() === $tab && $nodeType->hasCapability($f->getKey())) {
                    $byKey[$f->getKey()] = $f;
                    $positions[] = $f->getPosition();
                }
            }
            sort($positions);

            $orderedKeys = array_values(array_intersect((array) $request->request->all('chain'), array_keys($byKey)));
            foreach ($orderedKeys as $i => $key) {
                $byKey[$key]->setPosition($positions[$i] ?? end($positions));
            }
        }
        $em->flush();

        if ($request->isXmlHttpRequest()) {
            return new Response(null, Response::HTTP_NO_CONTENT);
        }

        return $this->redirectToRoute('node_type_edit', ['id' => $nodeType->getId()]);
    }

    /**
     * Retire un champ du formulaire de ce type ; un champ hérité est seulement masqué dans la variante.
     * Supprime le FieldDef du catalogue si plus aucun type ne l'utilise.
     *
     * @return bool vrai si le champ a seulement été masqué (champ hérité)
     */
    private function removeFromForm(NodeType $nodeType, FieldDef $field, EntityManagerInterface $em, NodeTypeRepository $types): bool
    {
        $key = $field->getKey();
        $parent = $nodeType->getParent();
        if (null !== $parent && \array_key_exists($key, $this->forms->capabilities($parent))) {
            $nodeType->setCapabilities(array_merge($nodeType->getCapabilities(), [$key => false]));
            $em->flush();

            return true;
        }
        $this->setCapability($nodeType, $key, false, false);
        $em->flush();

        if (!$field->isSystem() && 0 === $types->countUsingCapability($key)) {
            $em->remove($field);
            $em->flush();
        }

        return false;
    }

    /**
     * Cadenas d'un champ : verrouillé = obligatoirement présent dans les formulaires qui dérivent de
     * celui-ci (variantes) et dans la configuration des diplômes (non désactivable).
     */
    #[Route('/administration/node-types/{id}/champs/{fieldId}/verrou', name: 'node_type_field_lock', methods: ['POST'], requirements: ['fieldId' => '\d+'])]
    public function fieldLock(NodeType $nodeType, int $fieldId, Request $request, EntityManagerInterface $em, FieldDefRepository $fields): Response
    {
        $field = $fields->find($fieldId);
        if (null === $field || !\array_key_exists($field->getKey(), $this->forms->capabilities($nodeType))) {
            throw $this->createNotFoundException();
        }
        if (null !== ($blocked = $this->impactGuard($nodeType, $request))) {
            return $blocked;
        }
        $key = $field->getKey();
        if ($nodeType->isCopy()) {
            $this->addFlash('warning', 'Le socle de ce formulaire est fixé par le modèle de base : il ne se modifie pas ici.');

            return $this->redirectToRoute('node_type_edit', ['id' => $nodeType->getId()]);
        }
        if (\in_array($key, $this->ancestorLocked($nodeType), true)) {
            $this->addFlash('warning', sprintf('« %s » est imposé par le formulaire de départ.', $field->getLabel()));

            return $this->redirectToRoute('node_type_edit', ['id' => $nodeType->getId()]);
        }

        $lock = !$nodeType->isCapabilityLocked($key);
        $locked = array_values(array_filter($nodeType->getLockedCapabilities(), static fn ($k) => $k !== $key));
        if ($lock) {
            $locked[] = $key;
        }
        $nodeType->setLockedCapabilities($locked);
        $em->flush();
        $this->addFlash('success', $lock
            ? sprintf('« %s » est désormais obligatoirement présent dans les formulaires.', $field->getLabel())
            : sprintf('« %s » n’est plus imposé.', $field->getLabel()));

        return $this->redirectToRoute('node_type_edit', ['id' => $nodeType->getId()]);
    }

    /** @return list<NodeType> copies descendantes de ce formulaire du modèle de base qui ont ce champ */
    private function copiesUsing(NodeType $nodeType, string $key): array
    {
        if ($nodeType->isCopy()) {
            return [];
        }

        return array_values(array_filter(
            $this->types->findDescendantCopies($nodeType),
            static fn (NodeType $copy) => $copy->getCapabilities()[$key] ?? false,
        ));
    }

    /** @return array{field: FieldDef, copies: list<NodeType>}|null retrait demandé d'un champ encore utilisé par des types de diplôme */
    private function removal(NodeType $nodeType, int $fieldId, FieldDefRepository $fields): ?array
    {
        $field = $fields->find($fieldId);
        $copies = null === $field ? [] : $this->copiesUsing($nodeType, $field->getKey());

        return [] === $copies ? null : ['field' => $field, 'copies' => $copies];
    }

    /** @return array{key: string, label: string, candidates: list<NodeType>}|null champ à proposer aux types de diplôme */
    private function proposal(NodeType $nodeType, string $key): ?array
    {
        $candidates = $this->proposer->candidates($nodeType, $key);
        foreach ($this->forms->fields($nodeType) as $f) {
            if ($f->getKey() === $key && [] !== $candidates) {
                return ['key' => $key, 'label' => $f->label, 'candidates' => $candidates];
            }
        }

        return null;
    }

    /** @return list<string> champs verrouillés par un formulaire de départ (parent, grand-parent…) */
    private function ancestorLocked(NodeType $nodeType): array
    {
        $out = [];
        for ($t = $nodeType->getParent(); null !== $t; $t = $t->getParent()) {
            array_push($out, ...$t->getLockedCapabilities());
        }

        return array_values(array_unique($out));
    }

    private function isLockedInLineage(NodeType $nodeType, string $key): bool
    {
        return $nodeType->isCapabilityLocked($key) || \in_array($key, $this->ancestorLocked($nodeType), true);
    }

    /** Renomme un onglet du formulaire : ses champs et ses règles de validation suivent. */
    #[Route('/administration/node-types/{id}/onglets/{tab}/renommer', name: 'node_type_tab_rename', methods: ['POST'])]
    public function tabRename(NodeType $nodeType, string $tab, Request $request, EntityManagerInterface $em, FieldDefRepository $fields): Response
    {
        if (null !== ($blocked = $this->impactGuard($nodeType, $request))) {
            return $blocked;
        }
        $back = $this->redirectToRoute('node_type_edit', ['id' => $nodeType->getId()]);
        $name = trim((string) $request->request->get('name'));
        $tabs = $this->formBuilderData($nodeType, $fields);
        if (!isset($tabs[$tab]) || !$this->tabEditable($nodeType, $tab)) {
            $this->addFlash('warning', sprintf('L’onglet « %s » ne peut pas être renommé.', $tab));

            return $back;
        }
        if ('' === $name || str_contains($name, '/') || $name === $tab) {
            return $back;
        }
        if (isset($tabs[$name])) {
            $this->addFlash('warning', sprintf('Un onglet « %s » existe déjà.', $name));

            return $back;
        }

        foreach ($tabs[$tab] as $f) {
            if ($f instanceof ResolvedField) {
                $nodeType->setFieldSetting($f->getKey(), ['tab' => $name]);
            } else {
                // formulaire d'ELP : l'onglet est porté par le champ partagé
                $f->setTab($name);
            }
        }
        foreach ($nodeType->getValidationRules() as $rule) {
            if ($rule->tab === $tab) {
                $nodeType->removeValidationRule($rule->id);
                $nodeType->addValidationRule(ValidationRule::fromArray(['tab' => $name] + $rule->toArray()));
            }
        }
        $em->flush();
        $this->addFlash('success', sprintf('Onglet renommé en « %s ».', $name));

        return $back;
    }

    /**
     * Monte ou descend un onglet d'un cran. L'ordre des onglets suit la position de leurs champs :
     * on redistribue les positions existantes dans le nouvel ordre (onglet par onglet).
     */
    #[Route('/administration/node-types/{id}/onglets/{tab}/deplacer', name: 'node_type_tab_move', methods: ['POST'])]
    public function tabMove(NodeType $nodeType, string $tab, Request $request, EntityManagerInterface $em, FieldDefRepository $fields): Response
    {
        if (null !== ($blocked = $this->impactGuard($nodeType, $request))) {
            return $blocked;
        }
        $back = $this->redirectToRoute('node_type_edit', ['id' => $nodeType->getId()]);
        $tabs = $this->formBuilderData($nodeType, $fields);
        $order = array_keys($tabs);
        $from = array_search($tab, $order, true);
        $to = false === $from ? false : $from + ('up' === $request->request->get('dir') ? -1 : 1);
        if ($this->tabsFixed($nodeType) || false === $to || !isset($order[$to])) {
            return $back;
        }
        [$order[$from], $order[$to]] = [$order[$to], $order[$from]];

        $positions = [];
        foreach ($tabs as $tabFields) {
            foreach ($tabFields as $f) {
                $positions[] = $f instanceof ResolvedField ? $f->position : $f->getPosition();
            }
        }
        sort($positions);
        $i = 0;
        $prev = \PHP_INT_MIN;
        foreach ($order as $name) {
            foreach ($tabs[$name] as $f) {
                // strictement croissant : deux positions égales laisseraient l'ordre indécis
                $prev = max($positions[$i++], $prev + 1);
                if ($f instanceof ResolvedField) {
                    $nodeType->setFieldSetting($f->getKey(), ['position' => $prev]);
                } else {
                    $f->setPosition($prev);
                }
            }
        }
        $em->flush();

        return $back;
    }

    /** Supprime un onglet : ses champs sont retirés du formulaire (les champs verrouillés restent), ses règles supprimées. */
    #[Route('/administration/node-types/{id}/onglets/{tab}/supprimer', name: 'node_type_tab_remove', methods: ['POST'])]
    public function tabRemove(NodeType $nodeType, string $tab, Request $request, EntityManagerInterface $em, FieldDefRepository $fields, NodeTypeRepository $types): Response
    {
        if (null !== ($blocked = $this->impactGuard($nodeType, $request))) {
            return $blocked;
        }
        $tabs = $this->formBuilderData($nodeType, $fields);
        if (!isset($tabs[$tab]) || !$this->tabEditable($nodeType, $tab)) {
            $this->addFlash('warning', sprintf('L’onglet « %s » ne peut pas être supprimé.', $tab));

            return $this->redirectToRoute('node_type_edit', ['id' => $nodeType->getId()]);
        }

        $kept = 0;
        foreach ($tabs[$tab] as $f) {
            $def = $f instanceof ResolvedField ? $f->def : $f;
            if ($def->isLocked() || \in_array($def->getKey(), $this->ancestorLocked($nodeType), true)) {
                ++$kept;
                continue;
            }
            $this->removeFromForm($nodeType, $def, $em, $types);
        }
        foreach ($nodeType->getValidationRules() as $rule) {
            if ($rule->tab === $tab) {
                $nodeType->removeValidationRule($rule->id);
            }
        }
        $em->flush();
        $this->addFlash($kept > 0 ? 'warning' : 'info', $kept > 0
            ? sprintf('Onglet « %s » vidé ; %d champ(s) verrouillé(s) conservé(s).', $tab, $kept)
            : sprintf('Onglet « %s » supprimé.', $tab));

        return $this->redirectToRoute('node_type_edit', ['id' => $nodeType->getId()]);
    }

    /**
     * Onglets figés dans le code : ceux de la fiche matière (liste fixe, cf. FicheMatiereForms::TABS)
     * et, pour un formulaire d'ELP, les onglets lus par le panneau (props, volume horaire, MCCC).
     */
    private function lastPosition(NodeType $nodeType, FieldDefRepository $fields): int
    {
        $max = 0;
        foreach ($this->formBuilderData($nodeType, $fields) as $tabFields) {
            foreach ($tabFields as $f) {
                $max = max($max, $f instanceof ResolvedField ? $f->position : $f->getPosition());
            }
        }

        return $max;
    }

    private function tabsFixed(NodeType $nodeType): bool
    {
        return FormScope::FicheMatiere === $nodeType->getScope();
    }

    private function tabEditable(NodeType $nodeType, string $tab): bool
    {
        return !$this->tabsFixed($nodeType) && (self::isFicheForm($nodeType) || !\in_array($tab, self::ELP_RESERVED_TABS, true));
    }

    /** Retire le champ du formulaire de ce type ; supprime le FieldDef du catalogue si plus aucun autre type ne l'utilise. */
    #[Route('/administration/node-types/{id}/champs/{fieldId}/supprimer', name: 'node_type_field_remove', methods: ['POST'], requirements: ['fieldId' => '\d+'])]
    public function fieldRemove(NodeType $nodeType, int $fieldId, Request $request, EntityManagerInterface $em, FieldDefRepository $fields, NodeTypeRepository $types): Response
    {
        if (null !== ($blocked = $this->impactGuard($nodeType, $request))) {
            return $blocked;
        }

        $field = $fields->find($fieldId);
        if (null === $field) {
            throw $this->createNotFoundException();
        }
        if (null !== ($blocked = $this->assertFieldEditable($field, $nodeType))) {
            return $blocked;
        }

        if (null !== ($blocked = $this->socleRefusal($nodeType, $field))) {
            return $blocked;
        }
        // modèle de base : les types de diplôme qui ont recopié ce champ le gardent ; on prévient avant de retirer
        if (!$request->request->getBoolean('confirmRemove') && [] !== $this->copiesUsing($nodeType, $field->getKey())) {
            return $this->redirectToRoute('node_type_edit', ['id' => $nodeType->getId(), 'retrait' => $field->getId()]);
        }
        if (\in_array($field->getKey(), $this->ancestorLocked($nodeType), true)) {
            $this->addFlash('warning', sprintf('« %s » est imposé par le formulaire de départ : il ne peut pas être retiré.', $field->getLabel()));

            return $this->redirectToRoute('node_type_edit', ['id' => $nodeType->getId()]);
        }
        $hidden = $this->removeFromForm($nodeType, $field, $em, $types);
        if ($hidden) {
            $this->addFlash('info', 'Champ masqué dans cette variante.');

            return $this->redirectToRoute('node_type_edit', ['id' => $nodeType->getId()]);
        }

        $this->addFlash('info', 'Champ retiré du formulaire.');

        return $this->redirectToRoute('node_type_edit', ['id' => $nodeType->getId()]);
    }

    /**
     * Ajoute une règle de validation à un onglet du type : « obligatoire sous
     * condition » (un champ + une condition sur un autre) ou « au moins un parmi ».
     */
    #[Route('/administration/node-types/{id}/regles', name: 'node_type_rule_add', methods: ['POST'])]
    public function ruleAdd(NodeType $nodeType, Request $request, EntityManagerInterface $em): Response
    {
        if (null !== ($blocked = $this->impactGuard($nodeType, $request))) {
            return $blocked;
        }

        $kind = (string) $request->request->get('kind');
        $fields = ValidationRule::ONE_OF === $kind
            ? array_values(array_filter(array_map('strval', $request->request->all('fields'))))
            : array_values(array_filter([(string) $request->request->get('field')]));
        $whenOp = (string) $request->request->get('whenOp', 'eq');

        $valid = match ($kind) {
            ValidationRule::REQUIRED_IF => 1 === \count($fields)
                && '' !== (string) $request->request->get('whenField')
                && isset(ValidationRule::OPERATORS[$whenOp])
                && ('filled' === $whenOp || '' !== trim((string) $request->request->get('whenValue'))),
            ValidationRule::ONE_OF => \count($fields) >= 2,
            default => false,
        };
        if (!$valid) {
            $this->addFlash('warning', ValidationRule::ONE_OF === $kind
                ? 'Cocher au moins deux champs pour « Au moins un parmi ».'
                : 'Choisir le champ, le champ de la condition et la valeur attendue.');

            return $this->redirectToRoute('node_type_edit', ['id' => $nodeType->getId()]);
        }

        $rule = new ValidationRule(
            id: bin2hex(random_bytes(4)),
            kind: $kind,
            tab: (string) $request->request->get('tab', 'props'),
            fields: $fields,
            whenField: ValidationRule::REQUIRED_IF === $kind ? (string) $request->request->get('whenField') : null,
            whenOp: ValidationRule::REQUIRED_IF === $kind ? $whenOp : null,
            whenValue: ValidationRule::REQUIRED_IF === $kind && 'filled' !== $whenOp ? trim((string) $request->request->get('whenValue')) : null,
            message: trim((string) $request->request->get('message')) ?: null,
        );
        $nodeType->addValidationRule($rule);
        $em->flush();
        $this->addFlash('success', 'Règle ajoutée : '.$this->validator->describe($rule));

        return $this->redirectToRoute('node_type_edit', ['id' => $nodeType->getId()]);
    }

    #[Route('/administration/node-types/{id}/regles/{ruleId}/supprimer', name: 'node_type_rule_remove', methods: ['POST'])]
    public function ruleRemove(NodeType $nodeType, string $ruleId, Request $request, EntityManagerInterface $em): Response
    {
        if (null !== ($blocked = $this->impactGuard($nodeType, $request))) {
            return $blocked;
        }

        $nodeType->removeValidationRule($ruleId);
        $em->flush();
        $this->addFlash('info', 'Règle retirée.');

        return $this->redirectToRoute('node_type_edit', ['id' => $nodeType->getId()]);
    }

    /** Crée une variante du formulaire (bibliothèque) et ouvre son écran « Adapter ». */
    #[Route('/administration/node-types/{id}/variante', name: 'node_type_variant_new', methods: ['POST'])]
    public function variantNew(NodeType $nodeType, Request $request, EntityManagerInterface $em): Response
    {
        $variant = $this->variants->create($nodeType, (string) $request->request->get('label'));
        $em->flush();
        $this->addFlash('success', sprintf('Variante « %s » créée.', $variant->getLabel()));

        return $this->redirectToRoute('node_type_edit', array_filter(['id' => $variant->getId(), 'retour' => self::returnUrl($request)]));
    }

    /** Affiche ou masque un champ dans ce formulaire ; un champ verrouillé reste affiché. */
    #[Route('/administration/node-types/{id}/champs/{fieldId}/affichage', name: 'node_type_field_visibility', methods: ['POST'], requirements: ['fieldId' => '\d+'])]
    public function fieldVisibility(NodeType $nodeType, int $fieldId, Request $request, EntityManagerInterface $em, FieldDefRepository $fields): Response
    {
        $field = $fields->find($fieldId);
        if (null === $field || !\array_key_exists($field->getKey(), $this->forms->capabilities($nodeType))) {
            throw $this->createNotFoundException();
        }
        if (null !== ($blocked = $this->impactGuard($nodeType, $request))) {
            return $blocked;
        }
        if ($field->isLocked()) {
            $this->addFlash('warning', sprintf('« %s » est un champ verrouillé : il reste affiché.', $field->getLabel()));

            return $this->redirectToRoute('node_type_edit', ['id' => $nodeType->getId()]);
        }
        if (!$request->request->getBoolean('visible') && null !== ($blocked = $this->socleRefusal($nodeType, $field))) {
            return $blocked;
        }
        if (!$request->request->getBoolean('visible') && $this->isLockedInLineage($nodeType, $field->getKey())) {
            $this->addFlash('warning', sprintf('« %s » est obligatoirement présent dans ce formulaire : il ne peut pas être masqué.', $field->getLabel()));

            return $this->redirectToRoute('node_type_edit', ['id' => $nodeType->getId()]);
        }
        $nodeType->setCapabilities(array_merge($nodeType->getCapabilities(), [$field->getKey() => $request->request->getBoolean('visible')]));
        $em->flush();

        return $this->redirectToRoute('node_type_edit', ['id' => $nodeType->getId()]);
    }

    /**
     * Aperçu d'un formulaire de fiche sur la vraie page d'une formation : dans le canevas de la
     * première version qui l'utilise, l'entrée de sa lignée (ou, à défaut, une entrée ajoutée en fin
     * de fiche) le désigne. Le constructeur enregistrant chaque modification, c'est l'état enregistré.
     */
    #[Route('/administration/node-types/{id}/apercu', name: 'node_type_preview', methods: ['POST'])]
    public function preview(NodeType $nodeType, CanvasResolver $canvasResolver, PreviewStarter $previews): Response
    {
        $fiche = (string) $nodeType->getScope()?->value;
        if (!self::isPreviewable($nodeType)) {
            throw $this->createNotFoundException();
        }
        $version = $this->usage->versionsUsing($nodeType)[0] ?? null;
        $canvas = $canvasResolver->forConfig($version?->config());
        $lineage = $this->forms->lineage($nodeType);
        $entries = $canvas->entries($fiche);
        $replaced = false;
        foreach ($entries as $i => $entry) {
            $form = $canvasResolver->form($entry);
            if (!$replaced && null !== $form && (\in_array($form, $lineage, true) || \in_array($nodeType, $this->forms->lineage($form), true))) {
                $entries[$i] = new CanvasEntry($entry->key, $nodeType->getKey(), null, $entry->label, false);
                $replaced = true;
            }
        }
        if (!$replaced) {
            $entries[] = new CanvasEntry('apercu', $nodeType->getKey(), null, null, false);
        }

        $returnUrl = $this->generateUrl('node_type_edit', ['id' => $nodeType->getId()]);
        $url = $previews->start($canvas->withEntries($fiche, $entries), $fiche, $returnUrl, $version, $version?->getTypeDiplome());
        if (null === $url) {
            $this->addFlash('warning', 'Aucune formation ne peut servir d’aperçu.');

            return $this->redirect($returnUrl);
        }

        return $this->redirect($url);
    }

    /** La variante prend acte des champs apparus dans son formulaire de départ. */
    #[Route('/administration/node-types/{id}/nouveautes-vues', name: 'node_type_variant_ack', methods: ['POST'])]
    public function variantAcknowledge(NodeType $nodeType, EntityManagerInterface $em): Response
    {
        $this->forms->acknowledgeParentFields($nodeType);
        $em->flush();

        return $this->redirectToRoute('node_type_edit', ['id' => $nodeType->getId()]);
    }

    /**
     * Formulaires de fiche en arbre (formulaire de départ, puis ses variantes en retrait), avec le
     * nombre de versions de diplôme qui les utilisent.
     *
     * @param list<NodeType> $forms
     *
     * @return list<array{type: NodeType, depth: int, usage: int}>
     */
    private function library(array $forms): array
    {
        $out = [];
        $walk = function (?NodeType $parent, int $depth) use (&$walk, &$out, $forms): void {
            foreach ($forms as $form) {
                if ($form->getParent() === $parent) {
                    $out[] = ['type' => $form, 'depth' => $depth, 'usage' => \count($this->usage->versionsUsing($form))];
                    $walk($form, $depth + 1);
                }
            }
        };
        $walk(null, 0);

        return $out;
    }

    /**
     * URL de retour au canevas d'un diplôme : reçue en `?retour=` à l'arrivée (« Adapter », « Modifier »), puis gardée en
     * session pour ce formulaire, car ses enregistrements redirigent sans elle. Sans elle, l'admin perdait le chemin vers
     * l'assistant (et croyait son diplôme en cours perdu). Elle n'est reprise que si l'on vient des pages de ce même
     * formulaire (enregistrement, ajout de champ…) : ouvert depuis l'administration, il n'a pas de retour au canevas.
     */
    private function rememberedReturn(Request $request, ?NodeType $nodeType): ?string
    {
        $url = self::returnUrl($request);
        if (null === $nodeType?->getId() || !$request->hasSession()) {
            return $url;
        }
        $key = 'node_type_retour_'.$nodeType->getId();
        $session = $request->getSession();
        if (null !== $url) {
            $session->set($key, $url);

            return $url;
        }
        $referer = (string) parse_url((string) $request->headers->get('referer'), \PHP_URL_PATH);
        // éditeur intégré à l'étape « Formulaires » d'un diplôme : la page hôte est le retour
        if (self::isEmbedded($request) && str_starts_with($referer, '/diplomes/')) {
            return $referer;
        }
        if (!str_contains($referer, '/node-types/'.$nodeType->getId().'/')) {
            $session->remove($key);

            return null;
        }
        $remembered = $session->get($key);

        return \is_string($remembered) ? $remembered : null;
    }

    /** Vrai si l'éditeur est chargé dans le cadre Turbo d'une autre page (étape « Formulaires » d'un diplôme). */
    private static function isEmbedded(Request $request): bool
    {
        return 'admin-content' === $request->headers->get('Turbo-Frame') && str_starts_with((string) parse_url((string) $request->headers->get('referer'), \PHP_URL_PATH), '/diplomes/');
    }

    /** URL de retour (canevas d'un diplôme), acceptée seulement si elle reste dans /diplomes/. */
    private static function returnUrl(Request $request): ?string
    {
        $url = (string) ($request->query->get('retour') ?? $request->request->get('retour'));

        return str_starts_with($url, '/diplomes/') ? $url : null;
    }

    /**
     * Règles du type groupées par onglet, avec leur phrase lisible.
     *
     * @return array<string, list<array{id: string, text: string, message: ?string}>>
     */
    private function rulesByTab(NodeType $nodeType): array
    {
        $out = [];
        foreach ($nodeType->getValidationRules() as $rule) {
            $out[$rule->tab][] = ['id' => $rule->id, 'text' => $this->validator->describe($rule), 'message' => $rule->message];
        }

        return $out;
    }

    /** Le réglage « niveau élément » : un seul type structurel, jamais une variante. Sans le marqueur du champ, rien ne change. */
    private function applyElementLevel(NodeType $nodeType, Request $request, NodeTypeRepository $types): void
    {
        if (!$request->request->getBoolean('elementLevelForm')) {
            return;
        }
        $wanted = $request->request->getBoolean('elementLevel');
        if (!$wanted || $nodeType->isElementLevel()) {
            $nodeType->setElementLevel($wanted && NodeFamily::Structural === $nodeType->getFamily() && !$nodeType->isVariant());

            return;
        }
        if ($nodeType->isVariant() || NodeFamily::Structural !== $nodeType->getFamily()) {
            $this->addFlash('warning', 'Une variante ne peut pas être le niveau élément.');

            return;
        }
        $owner = $types->findElementLevel();
        if (null !== $owner && $owner !== $nodeType) {
            $this->addFlash('warning', sprintf('Le niveau élément est déjà porté par %s.', $owner->getLabel()));

            return;
        }
        $nodeType->setElementLevel(true);
    }

    /** Clé dérivée du libellé (« Unité d'enseignement » → unite_d_enseignement), suffixée _2, _3… si déjà prise. */
    private function uniqueKey(string $label, NodeTypeRepository $types): string
    {
        $base = (new AsciiSlugger())->slug($label, '_')->lower()->toString() ?: 'type';
        $key = $base;
        for ($i = 2; null !== $types->findOneByKey($key); ++$i) {
            $key = $base.'_'.$i;
        }

        return $key;
    }

    /** @param bool $presentation false pour un formulaire de fiche : obligatoire et aide sont réglés par formulaire */
    private function applyFieldRequest(FieldDef $field, Request $request, bool $presentation = true): void
    {
        $options = [];
        foreach (preg_split('/\r?\n/', (string) $request->request->get('options')) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            [$v, $l] = array_pad(explode('|', $line, 2), 2, null);
            $v = trim((string) $v);
            if ($v !== '') {
                $options[$v] = trim((string) ($l ?? $v)) ?: $v;
            }
        }

        $min = $request->request->get('min');
        $max = $request->request->get('max');

        $field
            ->setType($this->fieldTypes->has($type = (string) $request->request->get('type', 'text')) ? $type : 'text')
            ->setOptions($options)
            ->setReferentielKey($request->request->get('referentielKey'))
            ->setAllowExtra($request->request->getBoolean('allowExtra'))
            ->setQuickAdd($request->request->getBoolean('quickAdd'))
            ->setMin('' !== $min && null !== $min ? (float) $min : null)
            ->setMax('' !== $max && null !== $max ? (float) $max : null);
        if ($presentation) {
            $field
                ->setRequired($request->request->getBoolean('required'))
                ->setHelp($request->request->get('help'));
        }
    }

    private function setCapability(NodeType $nodeType, string $key, bool $on, bool $togglable): void
    {
        $capabilities = $nodeType->getCapabilities();
        if ($on) {
            $capabilities[$key] = true;
        } else {
            unset($capabilities[$key]);
        }
        $nodeType->setCapabilities($capabilities);

        $locked = $nodeType->getLockedCapabilities();
        if ($on && !$togglable) {
            $locked[] = $key;
        } else {
            $locked = array_values(array_filter($locked, static fn ($k) => $k !== $key));
        }
        $nodeType->setLockedCapabilities($locked);
    }

    /**
     * Formulaire associé, groupé onglet > liste ordonnée (champs et séparateurs
     * mêlés, dans l'ordre où ils seront affichés/glissés), pour les seules
     * capacités actives de ce type qui correspondent à un FieldDef du
     * catalogue (les drapeaux hors-catalogue comme « mutualisable » n'y
     * apparaissent pas, ils sont gérés dans le bloc « Propriété de l'ELP »).
     *
     * @return array<string, list<FieldDef|ResolvedField>>
     */
    private function formBuilderData(NodeType $nodeType, FieldDefRepository $fields): array
    {
        $out = [];
        if (self::isFicheForm($nodeType)) {
            foreach ($this->forms->fields($nodeType, $nodeType->isVariant()) as $f) {
                $out[$f->tab][] = $f;
            }

            return $out;
        }
        foreach ($fields->activeOrderedFor($nodeType) as $f) {
            $out[$f->getTab()][] = $f;
        }

        return $out;
    }
}
