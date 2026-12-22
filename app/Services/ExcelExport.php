<?php

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use ZipArchive;

final class ExcelExport
{
    private const SHEET_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const PACKAGE_REL_NS = 'http://schemas.openxmlformats.org/package/2006/relationships';
    private const DOCUMENT_REL_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /**
     * @param array<string, array{0: int, 1?: string}> $columns Width and optional date, datetime or money format.
     * @param iterable<array> $rows Values in the same order as the columns.
     */
    public static function download(string $filename, string $sheetName, string $title, array $columns, iterable $rows, int $recordCount, ?string $instructions = null): void
    {
        $workbookPath = tempnam(sys_get_temp_dir(), 'taskflow-xlsx-');
        if ($workbookPath === false) {
            throw new RuntimeException('Không thể tạo tệp Excel.');
        }

        try {
            $files = [
                '[Content_Types].xml' => <<<'XML'
                    <Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
                        <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
                        <Default Extension="xml" ContentType="application/xml"/>
                        <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
                        <Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>
                        <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
                    </Types>
                    XML,
                '_rels/.rels' => self::relationships(['officeDocument' => 'xl/workbook.xml']),
                'xl/_rels/workbook.xml.rels' => self::relationships(['worksheet' => 'worksheets/sheet1.xml', 'styles' => 'styles.xml']),
                'xl/workbook.xml' => '<workbook xmlns="' . self::SHEET_NS . '" xmlns:r="' . self::DOCUMENT_REL_NS . '">'
                    . '<sheets><sheet name="' . self::escape($sheetName) . '" sheetId="1" r:id="rId1"/></sheets></workbook>',
                'xl/styles.xml' => self::styles(),
                'xl/worksheets/sheet1.xml' => self::sheet($title, $columns, $rows, $recordCount, $instructions),
            ];

            $zip = new ZipArchive();
            if ($zip->open($workbookPath, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Không thể mở tệp Excel để ghi dữ liệu.');
            }

            try {
                foreach ($files as $name => $xml) {
                    if (!$zip->addFromString($name, '<?xml version="1.0" encoding="UTF-8"?>' . $xml)) {
                        throw new RuntimeException('Không thể ghi dữ liệu vào tệp Excel.');
                    }
                }
            } finally {
                $saved = $zip->close();
            }

            if (!$saved) {
                throw new RuntimeException('Không thể lưu tệp Excel.');
            }

            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            header('Cache-Control: private, no-store');
            readfile($workbookPath);
        } finally {
            unlink($workbookPath);
        }
    }

    private static function relationships(array $targets): string
    {
        $xml = '<Relationships xmlns="' . self::PACKAGE_REL_NS . '">';
        $id = 1;
        foreach ($targets as $type => $target) {
            $xml .= '<Relationship Id="rId' . $id++ . '" Type="' . self::DOCUMENT_REL_NS . '/' . $type . '" Target="' . $target . '"/>';
        }
        return $xml . '</Relationships>';
    }

    private static function sheet(string $title, array $columns, iterable $rows, int $recordCount, ?string $instructions): string
    {
        $letters = range('A', 'Z');
        $lastColumn = $letters[count($columns) - 1];
        $xml = '<worksheet xmlns="' . self::SHEET_NS . '"><sheetViews><sheetView showGridLines="0" workbookViewId="0">'
            . '<pane ySplit="3" topLeftCell="A4" activePane="bottomLeft" state="frozen"/>'
            . '<selection pane="bottomLeft" activeCell="A4" sqref="A4"/></sheetView></sheetViews><cols>';

        $index = 1;
        foreach ($columns as $column) {
            $style = ($column[1] ?? '') === 'input-text' ? ' style="12"' : '';
            $xml .= '<col min="' . $index . '" max="' . $index . '" width="' . $column[0] . '" customWidth="1"' . $style . '/>';
            $index++;
        }

        $summary = $instructions ?? ('TaskFlow  •  ' . number_format($recordCount, 0, ',', '.') . ' bản ghi  •  Xuất lúc ' . date('d/m/Y H:i'));
        $xml .= '</cols><sheetData><row r="1" ht="32" customHeight="1">' . self::textCell('A1', 1, $title) . '</row>'
            . '<row r="2" ht="23" customHeight="1">' . self::textCell('A2', 2, $summary) . '</row>'
            . '<row r="3" ht="28" customHeight="1">';
        foreach (array_keys($columns) as $index => $label) {
            $xml .= self::textCell($letters[$index] . '3', 3, $label);
        }
        $xml .= '</row>';

        $formats = array_values($columns);
        $rowNumber = 3;
        foreach ($rows as $row) {
            $rowNumber++;
            $stripe = $rowNumber % 2;
            $xml .= '<row r="' . $rowNumber . '">';
            foreach ($row as $index => $value) {
                $xml .= self::dataCell($letters[$index] . $rowNumber, $value, $formats[$index][1] ?? 'text', $stripe);
            }
            $xml .= '</row>';
        }

        $filter = $instructions === null ? '<autoFilter ref="A3:' . $lastColumn . $rowNumber . '"/>' : '';
        return $xml . '</sheetData>' . $filter
            . '<mergeCells count="2"><mergeCell ref="A1:' . $lastColumn . '1"/><mergeCell ref="A2:' . $lastColumn . '2"/></mergeCells></worksheet>';
    }

    private static function dataCell(string $reference, mixed $value, string $format, int $stripe): string
    {
        if ($value !== null && ($format === 'date' || $format === 'datetime')) {
            // Excel stores dates as days since its epoch. Use UTC here to preserve the database's wall-clock time.
            $pattern = $format === 'date' ? 'Y-m-d' : 'Y-m-d H:i:s';
            $date = DateTimeImmutable::createFromFormat('!' . $pattern, $value, new DateTimeZone('UTC'));
            if ($date && $date->format($pattern) === $value && $value >= '1900-01-01') {
                $style = ($format === 'date' ? 6 : 8) + $stripe;
                $days = $date->getTimestamp() / 86400 + 25569;
                if ($value < '1900-03-01') {
                    $days--; // Excel's calendar includes the fictitious 29 February 1900.
                }
                return '<c r="' . $reference . '" s="' . $style . '"><v>' . $days . '</v></c>';
            }
        }

        if ($format === 'money' && is_numeric($value)) {
            return '<c r="' . $reference . '" s="' . (10 + $stripe) . '"><v>' . (float)$value . '</v></c>';
        }

        return self::textCell($reference, 4 + $stripe, (string)$value);
    }

    private static function textCell(string $reference, int $style, string $text): string
    {
        return '<c r="' . $reference . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">'
            . self::escape($text) . '</t></is></c>';
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8');
    }

    private static function styles(): string
    {
        return <<<'XML'
            <styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
                <numFmts count="3">
                    <numFmt numFmtId="164" formatCode="dd/mm/yyyy"/>
                    <numFmt numFmtId="165" formatCode="dd/mm/yyyy hh:mm:ss"/>
                    <numFmt numFmtId="166" formatCode="#,##0"/>
                </numFmts>
                <fonts count="4">
                    <font><sz val="11"/><color rgb="FF172B4D"/><name val="Calibri"/></font>
                    <font><b/><sz val="19"/><color rgb="FF172B4D"/><name val="Calibri"/></font>
                    <font><sz val="11"/><color rgb="FF475569"/><name val="Calibri"/></font>
                    <font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>
                </fonts>
                <fills count="4">
                    <fill><patternFill patternType="none"/></fill>
                    <fill><patternFill patternType="gray125"/></fill>
                    <fill><patternFill patternType="solid"><fgColor rgb="FF0052CC"/></patternFill></fill>
                    <fill><patternFill patternType="solid"><fgColor rgb="FFF0F5FD"/></patternFill></fill>
                </fills>
                <borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>
                <cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>
                <cellXfs count="13">
                    <xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>
                    <xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment vertical="center"/></xf>
                    <xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment vertical="center"/></xf>
                    <xf numFmtId="0" fontId="3" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>
                    <xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>
                    <xf numFmtId="0" fontId="0" fillId="3" borderId="0" xfId="0" applyFill="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>
                    <xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>
                    <xf numFmtId="164" fontId="0" fillId="3" borderId="0" xfId="0" applyNumberFormat="1" applyFill="1"/>
                    <xf numFmtId="165" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>
                    <xf numFmtId="165" fontId="0" fillId="3" borderId="0" xfId="0" applyNumberFormat="1" applyFill="1"/>
                    <xf numFmtId="166" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>
                    <xf numFmtId="166" fontId="0" fillId="3" borderId="0" xfId="0" applyNumberFormat="1" applyFill="1"/>
                    <xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>
                </cellXfs>
                <cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>
            </styleSheet>
            XML;
    }
}
