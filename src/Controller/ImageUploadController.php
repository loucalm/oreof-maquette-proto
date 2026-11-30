<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapUploadedFile;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Téléversement d'une image pour un champ de type « image » : le fichier est rangé
 * sous public/uploads/images et son URL publique est renvoyée au widget, qui la poste
 * ensuite avec le reste du formulaire.
 */
final class ImageUploadController extends AbstractController
{
    public const DIR = '/uploads/images';

    public function __construct(
        #[Autowire('%kernel.project_dir%/public'.self::DIR)]
        private readonly string $targetDir,
    ) {
    }

    #[Route('/upload/image', name: 'image_upload', methods: ['POST'])]
    public function __invoke(
        #[MapUploadedFile([
            new Assert\NotNull(message: 'Aucun fichier reçu.'),
            new Assert\Image(maxSize: '5M', mimeTypes: ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], mimeTypesMessage: 'Formats acceptés : PNG, JPEG, GIF, WebP.'),
        ])]
        UploadedFile $file,
    ): JsonResponse {
        $name = bin2hex(random_bytes(12)).'.'.($file->guessExtension() ?? 'bin');
        $file->move($this->targetDir, $name);

        return $this->json(['src' => self::DIR.'/'.$name], Response::HTTP_CREATED);
    }
}
