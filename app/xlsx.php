<?php
declare(strict_types=1);

/**
 * Read the BGT vendor spreadsheet (.xlsx) with no extra extension:
 * PharData opens the zip, SimpleXML reads the sheets.
 *
 * The spreadsheet has no vendor codes, so V-0001... keys are generated;
 * the vendor NAME is the identity. Category headings (column C) become
 * each vendor's category.
 */

const XLSX_REGIONS = ['WARRI', 'LAGOS', 'PORTHARCOURT', 'PORT HARCOURT'];

/** Turn "B14" into 1 (0-based column index). */
function xlsx_col_index(string $ref): int
{
    preg_match('/^([A-Z]+)/', strtoupper($ref), $m);
    $index = 0;
    foreach (str_split($m[1] ?? 'A') as $letter) {
        $index = $index * 26 + (ord($letter) - 64);
    }
    return $index - 1;
}

/** Read one XML part of the workbook and strip the default namespace. */
function xlsx_part(PharData $zip, string $name): ?SimpleXMLElement
{
    if (!isset($zip[$name])) {
        return null;
    }
    $xml = (string) $zip[$name]->getContent();
    $xml = preg_replace('/\sxmlns="[^"]*"/', '', $xml) ?? $xml;
    $parsed = @simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_COMPACT);
    return $parsed === false ? null : $parsed;
}

/**
 * The vendor rows in the workbook: [code, name, email, category].
 * Every sheet is read and vendors are merged by name.
 */
function xlsx_vendor_rows(string $file): array
{
    try {
        $zip = new PharData($file);
    } catch (Throwable $e) {
        return [];
    }

    /* Shared strings: most text cells point here by index. */
    $shared = [];
    $ss = xlsx_part($zip, 'xl/sharedStrings.xml');
    if ($ss !== null) {
        foreach ($ss->si as $si) {
            $text = '';
            foreach ($si->xpath('.//t') ?: [] as $t) {
                $text .= (string) $t;
            }
            $shared[] = $text;
        }
    }

    /* Sheets in file order (sheet1, sheet2, ...). */
    $sheets = [];
    foreach (new RecursiveIteratorIterator($zip) as $entry) {
        if (preg_match('#^.*/xl/worksheets/sheet\d+\.xml$#', $entry->getPathname())) {
            $sheets[] = $entry->getPathname();
        }
    }
    sort($sheets, SORT_NATURAL);

    $vendors = [];
    $order = [];

    foreach ($sheets as $sheetPath) {
        $name = basename($sheetPath);
        $xml = xlsx_part($zip, 'xl/worksheets/' . $name);
        if ($xml === null || !isset($xml->sheetData)) {
            continue;
        }

        $category = '';

        foreach ($xml->sheetData->row as $row) {
            $cells = [];
            foreach ($row->c as $c) {
                $column = xlsx_col_index((string) $c['r']);
                $type = (string) $c['t'];

                if ($type === 's') {
                    $value = $shared[(int) $c->v] ?? '';
                } elseif ($type === 'inlineStr') {
                    $value = (string) $c->is->t;
                } else {
                    $value = (string) $c->v;
                }

                $cells[$column] = trim(str_replace("\u{00A0}", ' ', $value));
            }

            $at = static fn(int $i): string => $cells[$i] ?? '';

            $name = $at(1);
            $email = $at(4);

            /* A category heading: text in column C, no vendor name. */
            if ($name === '' && $at(2) !== '') {
                $heading = trim(preg_replace('/\s+/', ' ', $at(2)) ?? $at(2));
                if (strtoupper($heading) !== 'CATEGORY'
                    && !str_contains(strtoupper($heading), 'VENDORS LIST')
                    && preg_match('/[A-Za-z]/', $heading)) {
                    $category = $heading;
                }
                continue;
            }

            $key = trim(preg_replace('/[^A-Z0-9]+/', ' ', strtoupper($name)) ?? '');
            if ($key === '' || strlen($key) <= 3 || $key === 'VENDORS LIST'
                || in_array($key, XLSX_REGIONS, true) || str_starts_with($key, 'F16')) {
                continue;
            }

            $hasContact = trim($at(2) . $at(3) . $at(4) . $at(5)) !== '';
            if (!$hasContact && $category === '') {
                continue;
            }

            /* Skip rows whose column C is prose, not a vendor. */
            if ($name === '' || ($at(2) !== '' && $at(3) === '' && $at(4) === '')) {
                continue;
            }

            if (!isset($vendors[$key])) {
                $vendors[$key] = ['name' => $name, 'email' => '', 'category' => $category];
                $order[] = $key;
            }
            if (str_contains($email, '@') && $vendors[$key]['email'] === '') {
                $vendors[$key]['email'] = $email;
            }
            if ($category !== '' && $vendors[$key]['category'] === '') {
                $vendors[$key]['category'] = $category;
            }
        }
    }

    $rows = [];
    foreach ($order as $i => $key) {
        $v = $vendors[$key];
        $rows[] = [
            'code'     => sprintf('V-%04d', $i + 1),
            'name'     => $v['name'],
            'email'    => $v['email'],
            'category' => $v['category'],
        ];
    }

    return $rows;
}
