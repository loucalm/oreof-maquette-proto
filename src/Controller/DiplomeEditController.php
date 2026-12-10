<?php

declare(strict_types=1);

namespace App\Controller;

use App\Formulaire\Copy\VersionFormsCopier;
use App\Diplome\NextVersionCreator;
use App\Diplome\VersionRemover;
use App\Diplome\VersionUsage;
use App\Diplome\Wizard\WizardStepInterface;
use App\Diplome\Wizard\WizardStepRegistry;
use App\Diplome\WizardDraft;
use App\Entity\Formation;
use App\Entity\TypeDiplome;
use App\Entity\TypeDiplomeVersion;
use App\Repository\TypeDiplomeVersionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Édition d'une version de type de diplôme existante (admin, préfixe `diplome_`) :
 * les étapes éditables de l'assistant deviennent des onglets, chacun enregistré
 * seul. Une version utilisée par des formations n'est enregistrée qu'avec la
 * confirmation d'impact ; les bornes et règles s'appliquent aussitôt (le garde de
 * structure relit la version). Création de la version suivante.
 */
final class DiplomeEditController extends AbstractController
{
    private const REQUIREMENTS = ['id' => '\d+', 'versionId' => '\d+'];

    public function __construct(
        private readonly WizardStepRegistry $steps,
        private readonly TypeDiplomeVersionRepository $versions,
        private readonly VersionUsage $usage,
        private readonly VersionRemover $remover,
        private readonly NextVersionCreator $nextVersion,
        private readonly EntityManagerInterface $em,
        private readonly TranslatorInterface $translator,
        private readonly VersionFormsCopier $forms,
    ) {
    }

    #[Route('/diplomes/{id}/versions/{versionId}/{step}', name: 'diplome_edit', requirements: self::REQUIREMENTS + ['step' => '[a-z]+'], methods: ['GET'])]
    public function edit(TypeDiplome $type, int $versionId, string $step): Response
    {
        $version = $this->version($type, $versionId);

        return $this->renderStep($type, $version, $step, null);
    }

    #[Route('/diplomes/{id}/versions/{versionId}/{step}', name: 'diplome_edit_save', requirements: self::REQUIREMENTS + ['step' => '[a-z]+'], methods: ['POST'])]
    public function save(TypeDiplome $type, int $versionId, string $step, Request $request): Response
    {
        $version = $this->version($type, $versionId);
        $current = $this->editableStep($step);
        $draft = WizardDraft::forEdit($version);
        $form = $this->createForm($current->formType(), $current->initialData($draft), $current->editFormOptions($version))->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if ([] !== $this->concerned($current, $type, $version) && !$request->request->getBoolean('confirmImpact')) {
                $this->addFlash('error', $this->translator->trans('diplome.edit.impact_required', [], 'diplome'));

                return $this->renderStep($type, $version, $step, $form, Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $current->apply($draft, $form->getData());
            $current->persist($version, $draft);
            $this->em->flush();
            // un formulaire du modèle de base choisi dans le canevas, ou un niveau de structure ajouté, est recopié pour la version
            $this->forms->copyVersion($version);
            $this->addFlash('success', $this->translator->trans('diplome.edit.saved', ['%year%' => $version->getAnneeUniversitaire()], 'diplome'));

            return $this->redirectToRoute('diplome_edit', ['id' => $type->getId(), 'versionId' => $version->getId(), 'step' => $step]);
        }

        return $this->renderStep($type, $version, $step, $form, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    #[Route('/diplomes/{id}/versions', name: 'diplome_version_new', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsCsrfTokenValid(DiplomeController::CSRF_ID, tokenKey: DiplomeController::CSRF_FIELD)]
    public function newVersion(TypeDiplome $type): RedirectResponse
    {
        try {
            $version = $this->nextVersion->create($type);
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());

            return $this->redirectToRoute('diplome_index');
        }
        $this->addFlash('success', $this->translator->trans('diplome.edit.version_created', ['%year%' => $version->getAnneeUniversitaire()], 'diplome'));

        return $this->redirectToRoute('diplome_edit', ['id' => $type->getId(), 'versionId' => $version->getId(), 'step' => $this->steps->editableKeys()[0]]);
    }

    #[Route('/diplomes/{id}/versions/{versionId}/supprimer', name: 'diplome_version_delete', requirements: self::REQUIREMENTS, methods: ['POST'], priority: 1)]
    #[IsCsrfTokenValid(DiplomeController::CSRF_ID, tokenKey: DiplomeController::CSRF_FIELD)]
    public function deleteVersion(TypeDiplome $type, int $versionId, VersionRemover $remover): RedirectResponse
    {
        $version = $this->version($type, $versionId);
        $year = $version->getAnneeUniversitaire();
        try {
            $remover->remove($version);
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());

            return $this->redirectToRoute('diplome_edit', ['id' => $type->getId(), 'versionId' => $version->getId(), 'step' => $this->steps->editableKeys()[0]]);
        }
        $this->addFlash('success', $this->translator->trans('diplome.edit.version_deleted', ['%year%' => $year], 'diplome'));

        return $this->redirectToRoute('diplome_edit', ['id' => $type->getId(), 'versionId' => $type->latestVersion()->getId(), 'step' => $this->steps->editableKeys()[0]]);
    }

    private function renderStep(TypeDiplome $type, TypeDiplomeVersion $version, string $step, ?FormInterface $form, int $status = Response::HTTP_OK): Response
    {
        $current = $this->editableStep($step);
        $draft = WizardDraft::forEdit($version);
        $form ??= $this->createForm($current->formType(), $current->initialData($draft), $current->editFormOptions($version));

        return $this->render('diplome/wizard/'.$current->template().'.html.twig', $current->viewData($draft) + [
            'wizard_layout' => 'diplome/edit.html.twig',
            'step' => $step,
            'steps' => $this->steps->editableKeys(),
            'draft' => $draft,
            'form' => $form->createView(),
            'type' => $type,
            'version' => $version,
            'versions' => $type->getVersions(),
            'formations' => $this->concerned($current, $type, $version),
            'version_delete_refusal' => $this->remover->refusal($version),
        ], new Response(status: $status));
    }

    /** @return list<Formation> formations touchées par l'enregistrement de cet onglet */
    private function concerned(WizardStepInterface $step, TypeDiplome $type, TypeDiplomeVersion $version): array
    {
        return $step->editsType() ? $this->usage->formationsOfType($type) : $this->usage->formationsUsing($version);
    }

    private function version(TypeDiplome $type, int $versionId): TypeDiplomeVersion
    {
        $version = $this->versions->find($versionId);
        if (null === $version || $version->getTypeDiplome()->getId() !== $type->getId()) {
            throw $this->createNotFoundException();
        }

        return $version;
    }

    private function editableStep(string $key): WizardStepInterface
    {
        $step = $this->steps->get($key);
        if (null === $step || !$step->editable()) {
            throw $this->createNotFoundException();
        }

        return $step;
    }
}
