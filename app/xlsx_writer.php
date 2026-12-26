<?php
declare(strict_types=1);

/**
 * Tiny .xlsx writer (no ZipArchive, no Composer).
 * PharData builds the zip container; each sheet is a plain XML table.
 * Only inline strings and numbers are written — no formulas, so exported
 * data from supplier emails can never execute as a spreadsheet formula.
 */

function xlsx_col_letter(int $index): string
{
    $letters = '';
    $index++;
    while ($index > 0) {
        $mod = ($index - 1) % 26;
        $letters = chr(65 + $mod) . $letters;
        $index = intdiv($index - 1, 26);
    }
    return $letters;
}

function xlsx_xml(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
}

function xlsx_sheet_xml(array $rows): string
{
    $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';

    foreach ($rows as $r => $row) {
        if (!is_array($row)) {
            $row = [$row];
        }
        $rowNo = $r + 1;
        $xml .= '<row r="' . $rowNo . '">';
        foreach (array_values($row) as $c => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $ref = xlsx_col_letter($c) . $rowNo;
            if (is_int($value) || is_float($value)) {
                $xml .= '<c r="' . $ref . '"><v>' . $value . '</v></c>';
            } else {
                $xml .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">'
                    . xlsx_xml((string) $value) . '</t></is></c>';
            }
        }
        $xml .= '</row>';
    }

    return $xml . '</sheetData></worksheet>';
}

function xlsx_sheet_name(string $name, int $fallback): string
{
    $name = trim(preg_replace('/[\[\]:*?\/\\\\]+/', ' ', $name) ?? '');
    if ($name === '') {
        $name = 'Sheet ' . $fallback;
    }
    return mb_substr($name, 0, 31);
}

/**
 * Write a workbook. $sheets is ['Sheet name' => [row, row, ...]] where a
 * cell may be a string, int, float or null.
 */
function xlsx_write(string $path, array $sheets): bool
{
    if (!$sheets) {
        $sheets = ['Sheet1' => [[]]];
    }

    $isZipPath = str_ends_with(strtolower($path), '.zip');
    $work = $isZipPath ? $path : $path . '.zip';
    if (is_file($work)) {
        @unlink($work);
    }

    try {
        $zip = new PharData($work);
    } catch (Throwable $e) {
        return false;
    }

    $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>';

    $workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
        . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
    $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
    $used = [];

    $i = 0;
    foreach ($sheets as $name => $rows) {
        $i++;
        $sheetName = xlsx_sheet_name((string) $name, $i);
        $base = $sheetName;
        $suffix = 2;
        while (isset($used[strtolower($sheetName)])) {
            $sheetName = xlsx_sheet_name(mb_substr($base, 0, 27) . ' ' . $suffix, $i);
            $suffix++;
        }
        $used[strtolower($sheetName)] = true;

        $contentTypes .= '<Override PartName="/xl/worksheets/sheet' . $i . '.xml" '
            . 'ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        $workbook .= '<sheet name="' . xlsx_xml($sheetName) . '" sheetId="' . $i . '" r:id="rId' . $i . '"/>';
        $rels .= '<Relationship Id="rId' . $i . '" '
            . 'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" '
            . 'Target="worksheets/sheet' . $i . '.xml"/>';
        $zip->addFromString('xl/worksheets/sheet' . $i . '.xml', xlsx_sheet_xml($rows));
    }

    $contentTypes .= '</Types>';
    $workbook .= '</sheets></workbook>';
    $rels .= '</Relationships>';

    $rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>';

    $zip->addFromString('[Content_Types].xml', $contentTypes);
    $zip->addFromString('_rels/.rels', $rootRels);
    $zip->addFromString('xl/workbook.xml', $workbook);
    $zip->addFromString('xl/_rels/workbook.xml.rels', $rels);
    unset($zip);

    if (!$isZipPath) {
        @unlink($path);
        if (!@rename($work, $path)) {
            return false;
        }
    }

    return is_file($path);
}
