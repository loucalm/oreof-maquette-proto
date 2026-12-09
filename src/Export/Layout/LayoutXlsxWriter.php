<?php

declare(strict_types=1);

namespace App\Export\Layout;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * MAQUETTE — écrit tel quel un classeur calculé par l'éditeur de disposition (cf. LayoutPreview) :
 * valeurs, formules SUM, gras, taille, fond, alignement, bordures, fusions, largeurs.
 */
final class LayoutXlsxWriter
{
    private const CELL = '/^[A-Z]{1,3}\d{1,5}$/';
    private const FORMULA = '/^=SUM\([A-Z]{1,3}\d{1,5}:[A-Z]{1,3}\d{1,5}\)$/';

    public function write(LayoutPreview $preview, string $target): void
    {
        $book = new Spreadsheet();
        $book->getProperties()->setCreator('ORéOF')->setTitle('Exemple d\'export');
        $book->removeSheetByIndex(0);

        foreach ($preview->sheets as $i => $sheet) {
            $ws = $book->createSheet();
            $ws->setTitle($this->title((string) ($sheet['title'] ?? ''), $i, array_map(static fn ($s) => $s->getTitle(), $book->getAllSheets())));
            foreach ($sheet['cells'] ?? [] as $cell) {
                $a = \is_array($cell) ? (string) ($cell['a'] ?? '') : '';
                if (!preg_match(self::CELL, $a)) {
                    continue;
                }
                $formula = \is_string($cell['f'] ?? null) && preg_match(self::FORMULA, $cell['f']) ? $cell['f'] : null;
                $value = $cell['v'] ?? null;
                if (null !== $formula) {
                    $ws->setCellValue($a, $formula);
                } elseif (\is_int($value) || \is_float($value) || \is_string($value)) {
                    $ws->setCellValueExplicit($a, $value, \is_string($value) ? DataType::TYPE_STRING : DataType::TYPE_NUMERIC);
                }
                $style = $ws->getStyle($a);
                $style->getFont()->setBold((bool) ($cell['b'] ?? false));
                if (\is_int($cell['size'] ?? null)) {
                    $style->getFont()->setSize(min(30, max(6, $cell['size'])));
                }
                if (\is_string($cell['fill'] ?? null) && preg_match('/^[0-9A-Fa-f]{6}$/', $cell['fill'])) {
                    $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(strtoupper($cell['fill']));
                }
                if (\in_array($cell['align'] ?? null, ['left', 'center', 'right'], true)) {
                    $style->getAlignment()->setHorizontal($cell['align']);
                }
                $style->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)->setWrapText((bool) ($cell['wrap'] ?? false));
            }
            foreach ($sheet['merges'] ?? [] as $range) {
                $ws->mergeCells($range);
            }
            // bordures après les fusions : sur toute la plage fusionnée
            foreach ($sheet['cells'] ?? [] as $cell) {
                if (($cell['border'] ?? false) && preg_match(self::CELL, (string) ($cell['a'] ?? ''))) {
                    $range = $ws->getCell($cell['a'])->getMergeRange() ?: $cell['a'];
                    $ws->getStyle($range)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
                }
            }
            foreach ($sheet['widths'] ?? [] as $col => $w) {
                if (preg_match('/^[A-Z]{1,3}$/', (string) $col) && is_numeric($w)) {
                    $ws->getColumnDimension((string) $col)->setWidth(min(255, max(1, (float) $w)));
                }
            }
            $ws->setSelectedCell('A1');
        }
        $book->setActiveSheetIndex(0);
        (new Xlsx($book))->save($target);
        $book->disconnectWorksheets();
    }

    /** @param list<string> $taken */
    private function title(string $title, int $index, array $taken): string
    {
        $title = mb_substr(trim(str_replace(['[', ']', ':', '*', '?', '/', '\\'], ' ', $title)), 0, 31);
        if ('' === $title || \in_array($title, $taken, true)) {
            $title = mb_substr($title, 0, 26).' ('.($index + 1).')';
        }

        return trim($title);
    }
}
