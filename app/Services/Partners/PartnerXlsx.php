<?php

namespace App\Services\Partners;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** Real .xlsx for the accountant: one sheet per table, right-to-left, bold frozen header, SAR amounts as numbers. */
class PartnerXlsx
{
    /** @param array<string, array<int, array<int, mixed>>> $sheets name => rows (first row = header) */
    public static function build(array $sheets): string
    {
        $book = new Spreadsheet();
        $book->getProperties()->setCreator('ZAD Sync')->setTitle('ZAD Sync');
        $book->removeSheetByIndex(0);
        foreach ($sheets as $name => $rows) {
            $sheet = $book->createSheet();
            $sheet->setTitle(mb_substr(preg_replace('/[\\\\\/\?\*\[\]:]/u', '-', (string) $name), 0, 31));
            $sheet->setRightToLeft(true);
            $r = 1;
            foreach ($rows as $row) {
                $c = 1;
                foreach ((array) $row as $value) {
                    $cell = $sheet->getCell([$c, $r]);
                    if (is_string($value) && preg_match('/^[=+\-@]/', $value)) {
                        $cell->setValueExplicit($value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                    } else {
                        $cell->setValue($value);
                    }
                    if (is_float($value) || (is_int($value) && $r > 1)) {
                        $sheet->getStyle([$c, $r])->getNumberFormat()->setFormatCode(is_float($value) ? '#,##0.00' : '#,##0');
                    }
                    $c++;
                }
                $r++;
            }
            $cols = max(1, max(array_map(fn ($x) => count((array) $x), $rows ?: [[]])));
            $last = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($cols);
            $head = $sheet->getStyle("A1:{$last}1");
            $head->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
            $head->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('0B1B33');
            $sheet->getStyle("A1:{$last}".max(1, $r - 1))->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $sheet->freezePane('A2');
            for ($i = 1; $i <= $cols; $i++) {
                $sheet->getColumnDimensionByColumn($i)->setAutoSize(true);
            }
        }
        $book->setActiveSheetIndex(0);
        $out = fopen('php://temp', 'r+');
        (new Xlsx($book))->save($out);
        rewind($out);

        return (string) stream_get_contents($out);
    }
}
