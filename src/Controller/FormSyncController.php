<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\TypeDiplome;
use App\Entity\TypeDiplomeVersion;
use App\Diplome\VersionUsage;
use App\Formulaire\Sync\ParentChanger;
use Doctrine\ORM\EntityManagerInterface;
use App\Formulaire\Sync\VersionSync;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Écran « Synchroniser avec le parent » : ce que le parent a changé, et ce que la version en reprend. */
final class FormSyncController extends AbstractController
{
    private const ROUTE = '/diplomes/{id}/versions/{versionId}/formulaires/synchro';
    private const REQUIREMENTS = ['id' => '\d+', 'versionId' => '\d+'];

    public function __construct(
        private readonly VersionSync $sync,
        private readonly VersionUsage $usage,
        private readonly TranslatorInterface $translator,
        private readonly ParentChanger $parents,
    ) {
    }

    #[Route(self::ROUTE, name: 'diplome_forms_sync', requirements: self::REQUIREMENTS, methods: ['GET'])]
    public function show(TypeDiplome $type, int $versionId): Response
    {
        $version = $this->version($type, $versionId);
        $formations = $this->usage->formationsUsing($version);

        return $this->render('form_sync/version.html.twig', $this->sync->items($version) + [
            'type' => $type,
            'version' => $version,
            'children' => $this->sync->children($version),
            'formations' => $formations,
            'gaps' => $this->sync->gaps($version),
            'parentCandidates' => $this->parents->candidates($version),
        ]);
    }

    #[Route(self::ROUTE, name: 'diplome_forms_sync_apply', requirements: self::REQUIREMENTS, methods: ['POST'])]
    #[IsCsrfTokenValid(DiplomeController::CSRF_ID, tokenKey: DiplomeController::CSRF_FIELD)]
    public function apply(TypeDiplome $type, int $versionId, Request $request): Response
    {
        $version = $this->version($type, $versionId);
        $back = $this->redirectToRoute('diplome_forms_sync', ['id' => $type->getId(), 'versionId' => $version->getId()]);
        // version utilisée par des formations : les changements les touchent aussitôt, accord explicite demandé
        if ([] !== $this->usage->formationsUsing($version) && !$request->request->getBoolean('confirmImpact')) {
            $this->addFlash('warning', $this->translator->trans('flash.impact_required', [], 'sync'));

            return $back;
        }
        $done = $this->sync->apply(
            $version,
            array_values(array_map('strval', $request->request->all('selected'))),
            array_map('strval', $request->request->all('resolutions')),
        );
        $this->addFlash('success', $this->translator->trans('flash.applied', ['%count%' => $done], 'sync'));

        return $back;
    }

    /** Reprend les écarts choisis (champs absents ou rendus facultatifs, entrées de fiches manquantes). */
    #[Route('/diplomes/{id}/versions/{versionId}/formulaires/ecarts', name: 'diplome_forms_gaps_apply', requirements: self::REQUIREMENTS, methods: ['POST'])]
    #[IsCsrfTokenValid(DiplomeController::CSRF_ID, tokenKey: DiplomeController::CSRF_FIELD)]
    public function applyGaps(TypeDiplome $type, int $versionId, Request $request): Response
    {
        $version = $this->version($type, $versionId);
        $back = $this->redirectToRoute('diplome_forms_sync', ['id' => $type->getId(), 'versionId' => $version->getId()]);
        if ([] !== $this->usage->formationsUsing($version) && !$request->request->getBoolean('confirmImpact')) {
            $this->addFlash('warning', $this->translator->trans('flash.impact_required', [], 'sync'));

            return $back;
        }
        $done = $this->sync->fixGaps($version, array_values(array_map('strval', $request->request->all('gaps'))));
        $this->addFlash('success', $this->translator->trans('flash.gaps_fixed', ['%count%' => $done], 'sync'));

        return $back;
    }

    /** Rattache la version à un autre parent (« » : le modèle de base), sans changer ses formulaires. */
    #[Route('/diplomes/{id}/versions/{versionId}/formulaires/parent', name: 'diplome_forms_parent', requirements: self::REQUIREMENTS, methods: ['POST'])]
    #[IsCsrfTokenValid(DiplomeController::CSRF_ID, tokenKey: DiplomeController::CSRF_FIELD)]
    public function changeParent(TypeDiplome $type, int $versionId, Request $request, EntityManagerInterface $em): Response
    {
        $version = $this->version($type, $versionId);
        $id = (string) $request->request->get('parent', '');
        $parent = '' === $id ? null : $em->find(TypeDiplomeVersion::class, (int) $id);
        if ('' !== $id && null === $parent) {
            throw new NotFoundHttpException();
        }
        try {
            $this->parents->change($version, $parent);
            $this->addFlash('success', $this->translator->trans('parent_change.done', ['%parent%' => null === $parent ? $this->translator->trans('base_model', [], 'sync') : $parent->getTypeDiplome()->getLabel().' — '.$parent->getAnneeUniversitaire()], 'sync'));
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('diplome_forms_sync', ['id' => $type->getId(), 'versionId' => $version->getId()]);
    }

    private function version(TypeDiplome $type, int $versionId): TypeDiplomeVersion
    {
        foreach ($type->getVersions() as $version) {
            if ($version->getId() === $versionId) {
                return $version;
            }
        }
        throw new NotFoundHttpException();
    }
}
