<?php

declare(strict_types=1);

namespace App\Controller;

use App\Diplome\Spec\CanvasEntry;
use App\Diplome\Spec\CanvasSpec;
use App\Diplome\Spec\VersionConfig;
use App\Diplome\WizardDraft;
use App\Entity\NodeType;
use App\Entity\TypeDiplome;
use App\Entity\TypeDiplomeVersion;
use App\Formulaire\CanvasResolver;
use App\Diplome\Wizard\CanvasStep;
use App\Form\Diplome\CanvasType;
use App\Formulaire\Preview\PreviewContext;
use App\Formulaire\Preview\PreviewStarter;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;
use App\Repository\TypeDiplomeVersionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

/**
 * Actions du canevas (onglet « Formulaires » d'une version, étape de l'assistant) : aperçu du
 * canevas soumis sur la vraie page d'une formation.
 */
final class CanvasController extends AbstractController
{
    public function __construct(
        private readonly CanvasResolver $canvas,
        private readonly EntityManagerInterface $em,
        private readonly CanvasStep $step,
        private readonly PreviewContext $preview,
        private readonly PreviewStarter $previews,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /** Aperçu du canevas soumis (non enregistré) sur la vraie page d'une formation de la version. */
    #[Route('/diplomes/{id}/versions/{versionId}/formulaires/apercu', name: 'diplome_canvas_preview', requirements: ['id' => '\d+', 'versionId' => '\d+'], methods: ['POST'])]
    public function preview(TypeDiplome $type, int $versionId, Request $request, TypeDiplomeVersionRepository $versions): Response
    {
        $version = $versions->find($versionId);
        if (null === $version || $version->getTypeDiplome()->getId() !== $type->getId()) {
            throw $this->createNotFoundException();
        }
        $returnUrl = $this->generateUrl('diplome_edit', ['id' => $type->getId(), 'versionId' => $versionId, 'step' => 'formulaires']);

        return $this->previewDraft(WizardDraft::forEdit($version), $request, $returnUrl, $version, $type);
    }

    #[Route('/diplomes/nouveau/formulaires/apercu', name: 'diplome_wizard_canvas_preview', methods: ['POST'], priority: 10)]
    public function previewInWizard(Request $request, SessionInterface $session): Response
    {
        $draft = $session->get(WizardDraft::SESSION_KEY);
        if (!$draft instanceof WizardDraft || !$draft->informationsValid) {
            return $this->redirectToRoute('diplome_wizard_step', ['step' => 'informations']);
        }

        return $this->previewDraft(clone $draft, $request, $this->generateUrl('diplome_wizard_step', ['step' => 'formulaires']), null, null);
    }

    #[Route('/diplomes/apercu/quitter', name: 'diplome_canvas_preview_stop', methods: ['POST'])]
    #[IsCsrfTokenValid(DiplomeController::CSRF_ID, tokenKey: DiplomeController::CSRF_FIELD)]
    public function stopPreview(): RedirectResponse
    {
        $returnUrl = $this->preview->returnUrl() ?? $this->generateUrl('diplome_index');
        $this->preview->stop();

        return $this->redirect($returnUrl);
    }

    private function previewDraft(WizardDraft $draft, Request $request, string $returnUrl, ?TypeDiplomeVersion $version, ?TypeDiplome $type): Response
    {
        $form = $this->createForm(CanvasType::class, $this->step->initialData($draft))->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            $this->addFlash('error', $this->translator->trans('diplome.wizard.formulaires.preview_invalid', [], 'diplome'));

            return $this->redirect($returnUrl);
        }
        $this->step->apply($draft, $form->getData());
        $fiche = CanvasSpec::PARCOURS === $request->request->get('fiche') ? CanvasSpec::PARCOURS : CanvasSpec::FORMATION;

        $url = $this->previews->start($draft->config()->canvas ?? new CanvasSpec(), $fiche, $returnUrl, $version, $type);
        if (null === $url) {
            $this->addFlash('error', $this->translator->trans('diplome.wizard.formulaires.preview_no_host', [], 'diplome'));

            return $this->redirect($returnUrl);
        }

        return $this->redirect($url);
    }

}
