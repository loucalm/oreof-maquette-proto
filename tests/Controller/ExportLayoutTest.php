<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Tests\Support\ResetsDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Maquette des exports Excel : l'écran de l'éditeur de formulaires et le classeur d'exemple. */
final class ExportLayoutTest extends WebTestCase
{
    use ResetsDatabase;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->resetDatabase();
    }

    public function testFormsEditorOffersTheExcelExportsView(): void
    {
        $crawler = $this->client->request('GET', '/node-types?vue=exports');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('a.dnav-current[data-vue="exports"]'));
        $editor = $crawler->filter('[data-view="exports"] [data-controller="excel-layout"]');
        self::assertCount(1, $editor);
        self::assertSame('/maquette/exports-excel/exemple.xlsx', $editor->attr('data-excel-layout-download-url-value'));
    }

    public function testExampleWorkbookIsWrittenAsLaidOut(): void
    {
        $payload = ['sheets' => [[
            'title' => 'modele',
            'cells' => [
                ['a' => 'A1', 'v' => 'ACCREDITATION 2024-2028', 'b' => true, 'size' => 13],
                ['a' => 'A3', 'v' => 'ECTS', 'b' => true, 'fill' => 'F4B083', 'border' => true, 'wrap' => true, 'align' => 'center'],
                ['a' => 'A4', 'v' => 4, 'border' => true],
                ['a' => 'A5', 'v' => 3, 'border' => true],
                ['a' => 'A6', 'v' => 7, 'f' => '=SUM(A4:A5)', 'b' => true],
                ['a' => 'B6', 'v' => '=HYPERLINK("x")', 'f' => '=HYPERLINK("x")'],
                ['a' => 'nope', 'v' => 'ignorée'],
            ],
            'merges' => ['A1:D1'],
            'widths' => ['A' => 12],
        ], ['title' => 'ref. compétences', 'cells' => [['a' => 'A1', 'v' => 'BC 1']]]]];

        $this->client->request('POST', '/maquette/exports-excel/exemple.xlsx', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($payload, \JSON_THROW_ON_ERROR));

        self::assertResponseIsSuccessful();
        $file = tempnam(sys_get_temp_dir(), 'xl');
        file_put_contents($file, $this->client->getInternalResponse()->getContent());
        $book = IOFactory::load($file);
        unlink($file);

        self::assertSame(['modele', 'ref. compétences'], $book->getSheetNames());
        $ws = $book->getSheet(0);
        self::assertSame('ACCREDITATION 2024-2028', $ws->getCell('A1')->getValue());
        self::assertTrue($ws->getStyle('A1')->getFont()->getBold());
        self::assertSame(['A1:D1' => 'A1:D1'], $ws->getMergeCells());
        self::assertSame('F4B083', $ws->getStyle('A3')->getFill()->getStartColor()->getRGB());
        self::assertSame('=SUM(A4:A5)', $ws->getCell('A6')->getValue());
        // seule une somme est acceptée comme formule ; le reste reste du texte
        self::assertSame('=HYPERLINK("x")', $ws->getCell('B6')->getValue());
        self::assertSame('s', $ws->getCell('B6')->getDataType());
        self::assertEqualsWithDelta(12.0, $ws->getColumnDimension('A')->getWidth(), 0.01);
    }

    public function testEmptyWorkbookIsRefused(): void
    {
        $this->client->request('POST', '/maquette/exports-excel/exemple.xlsx', server: ['CONTENT_TYPE' => 'application/json'], content: '{"sheets": []}');

        self::assertResponseStatusCodeSame(422);
    }
}
