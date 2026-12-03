<?php

declare(strict_types=1);

namespace App\Controller;

use App\Diplome\VersionUsage;
use App\Entity\TypeDiplome;
use App\Entity\TypeDiplomeVersion;
use App\Formulaire\Editor\CanvasEditor;
use App\Formulaire\Editor\NewFormCreator;
use App\Repository\NodeTypeRepository;
use App\Repository\TypeDiplomeVersionRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

/**
 * Organisation d'une fiche depuis la colonne de l'éditeur de formulaires, dans le modèle de base
 * (administration) ou dans un type de diplôme : « + Nouveau » (formulaire vide, copie d'un
 * formulaire, écran intégré masqué) et actions sur une entrée (monter, descendre, masquer,
 * afficher, retirer). Chaque action est enregistrée aussitôt ; dans un type de diplôme utilisé par des
 * formations, seulement avec la confirmation d'impact (`confirmImpact`), comme les autres étapes.
 */
final class FormsEditorController extends AbstractController
{
    private const FICHES = 'formation|parcours';
    private const ACTIONS = 'monter|descendre|masquer|afficher|retirer';

    public function __construct(
        private readonly NewFormCreator $creator,
        private readonly CanvasEditor $editor,
        private readonly NodeTypeRepository $types,
        private readonly TypeDiplomeVersionRepository $versions,
        private readonly VersionUsage $usage,
    ) {
    }

    #[Route('/administration/formulaires/{fiche}/nouveau', name: 'forms_editor_new', requirements: ['fiche' => self::FICHES], methods: ['POST'])]
    #[IsCsrfTokenValid(DiplomeController::CSRF_ID, tokenKey: DiplomeController::CSRF_FIELD)]
    public function newBase(string $fiche, Request $request): RedirectResponse
    {
        return $this->add(null, $fiche, $request);
    }

    #[Route('/diplomes/{id}/versions/{versionId}/formulaires/{fiche}/nouveau', name: 'diplome_forms_new', requirements: ['id' => '\d+', 'versionId' => '\d+', 'fiche' => self::FICHES], methods: ['POST'])]
    #[IsCsrfTokenValid(DiplomeController::CSRF_ID, tokenKey: DiplomeController::CSRF_FIELD)]
    public function newVersion(TypeDiplome $type, int $versionId, string $fiche, Request $request): RedirectResponse
    {
        $version = $this->version($type, $versionId);

        return $this->impactRefusal($version, $fiche, $request) ?? $this->add($version, $fiche, $request);
    }

    #[Route('/administration/formulaires/{fiche}/entrees/{entry}/{action}', name: 'forms_editor_entry', requirements: ['fiche' => self::FICHES, 'action' => self::ACTIONS], methods: ['POST'])]
    #[IsCsrfTokenValid(DiplomeController::CSRF_ID, tokenKey: DiplomeController::CSRF_FIELD)]
    public function entryBase(string $fiche, string $entry, string $action): RedirectResponse
    {
        return $this->entry(null, $fiche, $entry, $action);
    }

    #[Route('/diplomes/{id}/versions/{versionId}/formulaires/{fiche}/entrees/{entry}/{action}', name: 'diplome_forms_entry', requirements: ['id' => '\d+', 'versionId' => '\d+', 'fiche' => self::FICHES, 'action' => self::ACTIONS], methods: ['POST'])]
    #[IsCsrfTokenValid(DiplomeController::CSRF_ID, tokenKey: DiplomeController::CSRF_FIELD)]
    public function entryVersion(TypeDiplome $type, int $versionId, string $fiche, string $entry, string $action, Request $request): RedirectResponse
    {
        $version = $this->version($type, $versionId);

        return $this->impactRefusal($version, $fiche, $request) ?? $this->entry($version, $fiche, $entry, $action);
    }

    /** Ordre complet des entrées d'une fiche par glisser-déposer (`chain[]`) ; les flèches passent par `entry`. */
    #[Route('/administration/formulaires/{fiche}/ordre', name: 'forms_editor_order', requirements: ['fiche' => self::FICHES], methods: ['POST'])]
    #[IsCsrfTokenValid(DiplomeController::CSRF_ID, tokenKey: DiplomeController::CSRF_FIELD)]
    public function orderBase(string $fiche, Request $request): Response
    {
        return $this->order(null, $fiche, $request);
    }

    #[Route('/diplomes/{id}/versions/{versionId}/formulaires/{fiche}/ordre', name: 'diplome_forms_order', requirements: ['id' => '\d+', 'versionId' => '\d+', 'fiche' => self::FICHES], methods: ['POST'])]
    #[IsCsrfTokenValid(DiplomeController::CSRF_ID, tokenKey: DiplomeController::CSRF_FIELD)]
    public function orderVersion(TypeDiplome $type, int $versionId, string $fiche, Request $request): Response
    {
        $version = $this->version($type, $versionId);

        return $this->impactRefusal($version, $fiche, $request) ?? $this->order($version, $fiche, $request);
    }

    /** Version utilisée par des formations : une modification de sa fiche n'est faite qu'avec la confirmation d'impact. */
    private function impactRefusal(TypeDiplomeVersion $version, string $fiche, Request $request): ?RedirectResponse
    {
        if ($request->request->getBoolean('confirmImpact') || [] === $this->usage->formationsUsing($version)) {
            return null;
        }
        $this->addFlash('error', 'Cochez la confirmation d’impact, en haut de la page, avant de modifier ce diplôme.');

        return $this->back($version, $fiche, null);
    }

    private function add(?TypeDiplomeVersion $version, string $fiche, Request $request): RedirectResponse
    {
        $kind = (string) $request->request->get('kind', 'vide');
        if ('ecran' === $kind) {
            $key = (string) $request->request->get('builtin');
            if (!$this->editor->setHidden($version, $fiche, $key, false)) {
                throw $this->createNotFoundException();
            }
            $this->addFlash('success', 'Écran intégré de nouveau affiché dans la fiche.');

            return $this->back($version, $fiche, $fiche.':'.$key);
        }

        $source = null;
        if ('copie' === $kind) {
            $source = $this->types->findOneByKey((string) $request->request->get('source'));
            if (null === $source || $source->getScope()?->value !== $fiche) {
                throw $this->createNotFoundException();
            }
        }
        $vue = $this->creator->create($fiche, $version, $source);
        $this->addFlash('success', null === $source
            ? 'Formulaire ajouté : nommez-le, puis ajoutez ses onglets et ses champs.'
            : sprintf('Formulaire recopié de « %s » : adaptez-le librement, le formulaire d’origine ne change pas.', $source->getLabel()));

        return $this->back($version, $fiche, $vue);
    }

    private function order(?TypeDiplomeVersion $version, string $fiche, Request $request): Response
    {
        $this->editor->reorder($version, $fiche, array_map('strval', $request->request->all('chain')));

        return $request->isXmlHttpRequest() ? new Response(null, Response::HTTP_NO_CONTENT) : $this->back($version, $fiche, null);
    }

    private function entry(?TypeDiplomeVersion $version, string $fiche, string $entry, string $action): RedirectResponse
    {
        $done = match ($action) {
            'monter' => $this->editor->move($version, $fiche, $entry, CanvasEditor::UP),
            'descendre' => $this->editor->move($version, $fiche, $entry, CanvasEditor::DOWN),
            'masquer' => $this->editor->setHidden($version, $fiche, $entry, true),
            'afficher' => $this->editor->setHidden($version, $fiche, $entry, false),
            'retirer' => $this->editor->remove($version, $fiche, $entry),
        };
        if (!$done) {
            $this->addFlash('warning', 'Cette entrée ne peut pas être modifiée ainsi.');
        }

        return $this->back($version, $fiche, 'retirer' === $action ? null : $fiche.':'.$entry);
    }

    private function back(?TypeDiplomeVersion $version, string $fiche, ?string $vue): RedirectResponse
    {
        $query = array_filter(['niveau' => $fiche, 'vue' => $vue]);

        return null === $version
            ? $this->redirectToRoute('node_type_index', $query)
            : $this->redirectToRoute('diplome_edit', ['id' => $version->getTypeDiplome()->getId(), 'versionId' => $version->getId(), 'step' => 'formulaires'] + $query);
    }

    private function version(TypeDiplome $type, int $versionId): TypeDiplomeVersion
    {
        $version = $this->versions->find($versionId);
        if (null === $version || $version->getTypeDiplome()->getId() !== $type->getId()) {
            throw $this->createNotFoundException();
        }

        return $version;
    }
}
