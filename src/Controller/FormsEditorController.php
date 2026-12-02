<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\TypeDiplome;
use App\Entity\TypeDiplomeVersion;
use App\Formulaire\Editor\CanvasEditor;
use App\Formulaire\Editor\NewFormCreator;
use App\Repository\NodeTypeRepository;
use App\Repository\TypeDiplomeVersionRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

/**
 * Organisation d'une fiche depuis la colonne de l'éditeur de formulaires, dans le modèle de base
 * (administration) ou dans un type de diplôme : « + Nouveau » (formulaire vide, copie d'un
 * formulaire, écran intégré masqué) et actions sur une entrée (monter, descendre, masquer,
 * afficher, retirer). Chaque action est enregistrée aussitôt.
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
        return $this->add($this->version($type, $versionId), $fiche, $request);
    }

    #[Route('/administration/formulaires/{fiche}/entrees/{entry}/{action}', name: 'forms_editor_entry', requirements: ['fiche' => self::FICHES, 'action' => self::ACTIONS], methods: ['POST'])]
    #[IsCsrfTokenValid(DiplomeController::CSRF_ID, tokenKey: DiplomeController::CSRF_FIELD)]
    public function entryBase(string $fiche, string $entry, string $action): RedirectResponse
    {
        return $this->entry(null, $fiche, $entry, $action);
    }

    #[Route('/diplomes/{id}/versions/{versionId}/formulaires/{fiche}/entrees/{entry}/{action}', name: 'diplome_forms_entry', requirements: ['id' => '\d+', 'versionId' => '\d+', 'fiche' => self::FICHES, 'action' => self::ACTIONS], methods: ['POST'])]
    #[IsCsrfTokenValid(DiplomeController::CSRF_ID, tokenKey: DiplomeController::CSRF_FIELD)]
    public function entryVersion(TypeDiplome $type, int $versionId, string $fiche, string $entry, string $action): RedirectResponse
    {
        return $this->entry($this->version($type, $versionId), $fiche, $entry, $action);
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
