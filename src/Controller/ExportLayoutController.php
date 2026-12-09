<?php

declare(strict_types=1);

namespace App\Controller;

use App\Export\Layout\LayoutPreview;
use App\Export\Layout\LayoutXlsxWriter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

/** MAQUETTE — exemple .xlsx d'une disposition d'export Excel, calculée dans l'éditeur (onglet Formulaires). */
final class ExportLayoutController extends AbstractController
{
    #[Route('/maquette/exports-excel/exemple.xlsx', name: 'excel_layout_preview', methods: ['POST'])]
    public function preview(#[MapRequestPayload] LayoutPreview $preview, LayoutXlsxWriter $writer): StreamedResponse
    {
        $response = new StreamedResponse(static fn () => $writer->write($preview, 'php://output'));
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, 'exemple-export.xlsx'));

        return $response;
    }
}
