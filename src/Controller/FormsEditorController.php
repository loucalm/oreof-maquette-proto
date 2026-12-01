<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\TypeDiplome;
use App\Formulaire\Editor\NewFormCreator;
use App\Repository\TypeDiplomeVersionRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

/** « + Formulaire » de l'éditeur de formulaires, dans le modèle de base ou dans un type de diplôme. */
final class FormsEditorController extends AbstractController
{
    public function __construct(private readonly NewFormCreator $creator)
    {
    }

    #[Route('/administration/formulaires/{fiche}/nouveau', name: 'forms_editor_new', requirements: ['fiche' => 'formation|parcours'], methods: ['POST'])]
    #[IsCsrfTokenValid(DiplomeController::CSRF_ID, tokenKey: DiplomeController::CSRF_FIELD)]
    public function newBaseForm(string $fiche): RedirectResponse
    {
        $vue = $this->creator->create($fiche, null);
        $this->addFlash('success', 'Formulaire ajouté au modèle de base : nommez-le, puis ajoutez ses onglets et ses champs.');

        return $this->redirectToRoute('node_type_index', ['vue' => $vue]);
    }

    #[Route('/diplomes/{id}/versions/{versionId}/formulaires/{fiche}/nouveau', name: 'diplome_forms_new', requirements: ['id' => '\d+', 'versionId' => '\d+', 'fiche' => 'formation|parcours'], methods: ['POST'])]
    #[IsCsrfTokenValid(DiplomeController::CSRF_ID, tokenKey: DiplomeController::CSRF_FIELD)]
    public function newVersionForm(TypeDiplome $type, int $versionId, string $fiche, TypeDiplomeVersionRepository $versions): RedirectResponse
    {
        $version = $versions->find($versionId);
        if (null === $version || $version->getTypeDiplome()->getId() !== $type->getId()) {
            throw $this->createNotFoundException();
        }
        $vue = $this->creator->create($fiche, $version);
        $this->addFlash('success', 'Formulaire ajouté à ce type de diplôme : nommez-le, puis ajoutez ses onglets et ses champs.');

        return $this->redirectToRoute('diplome_edit', ['id' => $type->getId(), 'versionId' => $versionId, 'step' => 'formulaires', 'vue' => $vue]);
    }
}
