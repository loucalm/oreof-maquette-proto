<?php

declare(strict_types=1);

namespace App\FieldType;

use App\Entity\FieldDef;

/**
 * Image téléversée, avec un lien facultatif ouvert au clic sur l'image.
 * Valeur stockée : ['src' => URL publique de l'image, 'href' => lien ou absent].
 * Le fichier est envoyé à part (ImageUploadController) : le formulaire ne poste que l'URL.
 */
final class ImageFieldType extends AbstractFieldType
{
    public function key(): string
    {
        return 'image';
    }

    public function label(): string
    {
        return 'Image (avec lien)';
    }

    public function position(): int
    {
        return 75;
    }

    public function viewTemplate(): string
    {
        return 'field_type/view/image.html.twig';
    }

    public function isFilled(mixed $value): bool
    {
        return null !== self::clean($value);
    }

    public function violations(mixed $value, FieldDef $def): array
    {
        $href = self::clean($value)['href'] ?? null;
        if (null !== $href && !self::isSafeLink($href)) {
            return [sprintf('%s : le lien doit commencer par http:// ou https://.', $def->getLabel())];
        }

        return [];
    }

    /**
     * Valeur postée → valeur stockée ; null si aucune image.
     *
     * @return array{src: string, href?: string}|null
     */
    public static function clean(mixed $raw): ?array
    {
        if (!\is_array($raw)) {
            return null;
        }
        $src = trim((string) ($raw['src'] ?? ''));
        if ('' === $src) {
            return null;
        }
        $href = trim((string) ($raw['href'] ?? ''));

        return '' === $href ? ['src' => $src] : ['src' => $src, 'href' => $href];
    }

    public static function isSafeLink(string $href): bool
    {
        return 1 === preg_match('#^https?://#i', $href);
    }
}
