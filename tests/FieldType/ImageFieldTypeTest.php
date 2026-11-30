<?php

declare(strict_types=1);

namespace App\Tests\FieldType;

use App\Entity\FieldDef;
use App\FieldType\FieldTypeRegistry;
use App\FieldType\ImageFieldType;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** Champ « image » : téléversement, valeur {src, href}, rendu cliquable. */
final class ImageFieldTypeTest extends WebTestCase
{
    public function testTypeIsRegisteredAndFilledOnlyWithAnImage(): void
    {
        $type = static::getContainer()->get(FieldTypeRegistry::class)->get('image');

        self::assertInstanceOf(ImageFieldType::class, $type);
        self::assertFalse($type->isFilled(['src' => '', 'href' => 'https://x.fr']));
        self::assertTrue($type->isFilled(['src' => '/uploads/images/a.png', 'href' => '']));
        self::assertSame(['src' => '/a.png'], ImageFieldType::clean(['src' => ' /a.png ', 'href' => ' ']));
        self::assertNull(ImageFieldType::clean('texte'));
    }

    public function testLinkMustBeHttp(): void
    {
        $def = new FieldDef('logo', 'Logo');
        $type = new ImageFieldType();

        self::assertSame([], $type->violations(['src' => '/a.png', 'href' => 'https://univ.fr'], $def));
        self::assertCount(1, $type->violations(['src' => '/a.png', 'href' => 'javascript:alert(1)'], $def));
    }

    public function testUploadStoresImageAndReturnsItsUrl(): void
    {
        $client = static::createClient();
        $tmp = tempnam(sys_get_temp_dir(), 'img');
        // PNG 1×1 valide
        file_put_contents($tmp, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));

        $client->request('POST', '/upload/image', files: ['file' => new UploadedFile($tmp, 'logo.png', 'image/png', null, true)]);

        self::assertResponseStatusCodeSame(201);
        $src = json_decode((string) $client->getResponse()->getContent(), true)['src'];
        self::assertMatchesRegularExpression('#^/uploads/images/[0-9a-f]{24}\.png$#', $src);
        $path = static::getContainer()->getParameter('kernel.project_dir').'/public'.$src;
        self::assertFileExists($path);
        unlink($path);
    }

    public function testUploadRejectsNonImage(): void
    {
        $client = static::createClient();
        $tmp = tempnam(sys_get_temp_dir(), 'txt');
        file_put_contents($tmp, 'pas une image');

        $client->request('POST', '/upload/image', files: ['file' => new UploadedFile($tmp, 'x.png', 'image/png', null, true)]);

        self::assertResponseStatusCodeSame(422);
    }

    public function testWidgetAndViewRendering(): void
    {
        $twig = static::getContainer()->get('twig');
        $def = ['type' => 'image', 'label' => 'Logo'];
        $value = ['src' => '/uploads/images/a.png', 'href' => 'https://univ.fr'];

        $widget = $twig->createTemplate("{{ field_widget(def, 'logo', value, 'p[logo]', null, [], 'param') }}")->render(['def' => $def, 'value' => $value]);
        self::assertStringContainsString('name="p[logo][src]" value="/uploads/images/a.png"', $widget);
        self::assertStringContainsString('name="p[logo][href]" value="https://univ.fr"', $widget);

        $view = $twig->createTemplate('{{ field_view(def, value) }}')->render(['def' => $def, 'value' => $value]);
        self::assertStringContainsString('<a href="https://univ.fr" target="_blank"', $view);

        $unsafe = $twig->createTemplate('{{ field_view(def, value) }}')->render(['def' => $def, 'value' => ['src' => '/a.png', 'href' => 'javascript:alert(1)']]);
        self::assertStringNotContainsString('<a ', $unsafe);
    }
}
