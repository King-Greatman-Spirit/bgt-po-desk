<?php
declare(strict_types=1);

/**
 * Build the sample pack in samples/.
 *
 *   php tools/make_samples.php
 *
 * All data is fake. The pack contains:
 *   - vendors.csv           five vendors
 *   - manifest.csv          PO number → vendor code for every sample
 *   - PO-2026-0410..0412.pdf text-based POs (read directly)
 *   - PO-2026-0413.pdf      a SCANNED PO: an image with no text layer,
 *                           which only OCR can read
 *   - README.md             what it is and how to try it
 *
 * The vendor codes match the demo vendor master created by seed.php.
 */

require __DIR__ . '/../app/bootstrap.php';

$dir = dirname(__DIR__) . '/samples';
if (!is_dir($dir)) {
    mkdir($dir, 0775, true);
}

$vendors = [
    ['BGT-V0001', 'Zenith Oilfield Supplies', 'accounts@zenith-oilfield.example'],
    ['BGT-V0002', 'Delta Marine Services', 'accounts@delta-marine.example'],
    ['BGT-V0003', 'Nova Industrial Parts', 'accounts@nova-industrial.example'],
    ['BGT-V0004', 'Greenfield Logistics', 'accounts@greenfield-logistics.example'],
    ['BGT-V0005', 'Atlantic Valve Company', 'accounts@atlantic-valve.example'],
    ['SUP-204', 'Northwind Spares & Fittings', 'accounts@northwind-spares.example'],
];

$orders = [
    ['PO-2026-0410', 'BGT-V0001', false],
    ['PO-2026-0411', 'BGT-V0002', false],
    ['PO-2026-0412', 'BGT-V0003', false],
    ['PO-2026-0413', 'BGT-V0004', true],   // scanned
];

/* ---------------- CSV files ---------------- */

$csv = "code,name,email\n";
foreach ($vendors as $v) {
    $csv .= implode(',', $v) . "\n";
}
file_put_contents($dir . '/vendors.csv', $csv);

$manifest = "po_no,vendor_code\n";
foreach ($orders as [$poNo, $code]) {
    $manifest .= "$poNo,$code\n";
}
file_put_contents($dir . '/manifest.csv', $manifest);

/* ---------------- Documents ---------------- */

$nameFor = [];
foreach ($vendors as [$code, $name]) {
    $nameFor[$code] = $name;
}

foreach ($orders as [$poNo, $code, $scanned]) {
    $lines = po_lines($poNo, $code, $nameFor[$code]);

    if ($scanned) {
        $ok = pdf_make_scan($dir . '/' . $poNo . '.pdf', $lines);
        echo ($ok ? 'scan   ' : 'FAILED ') . "$poNo.pdf" . ($ok ? ' (image only — OCR required)' : '') . "\n";
    } else {
        pdf_make_demo($dir . '/' . $poNo . '.pdf', array_map(
            static fn(array $l): string => str_pad($l['text'], max(1, (int) ($l['size'] / 6))),
            $lines
        ));
        echo "text   $poNo.pdf\n";
    }
}

/* ---------------- A "real" PO from another buyer, redacted ---------------- */

$redacted = [
    'NORTHWIND TRADING GROUP',
    'Procurement Division · Apapa, Lagos, Nigeria',
    '',
    'PURCHASE ORDER',
    '',
    'PO No.: PO/2026/8842                  Date: 05/12/2026',
    'Supplier No.: SUP-204                 Currency: NGN',
    'Supplier Name: [REDACTED]',
    'Address: [REDACTED]',
    '',
    'Delivery: Central Warehouse, Apapa, Lagos',
    'Payment terms: 45 days from invoice',
    '',
    'ITEM  DESCRIPTION                          QTY  UOM   UNIT PRICE        AMOUNT',
    '1     High-pressure valve assembly           6   ea   [REDACTED]   [REDACTED]',
    '2     Seal kit, 2 inch                      12   ea   [REDACTED]   [REDACTED]',
    '3     Installation service                   1   lot  [REDACTED]   [REDACTED]',
    '',
    '                                SUBTOTAL: [REDACTED]',
    '                                VAT 7.5%: [REDACTED]',
    '                                TOTAL:    [REDACTED]',
    '',
    'Prices and supplier identity are redacted for demonstration.',
];
pdf_make_demo($dir . '/REDACTED-PO-8842.pdf', $redacted);
echo "text   REDACTED-PO-8842.pdf (redacted prices, vendor SUP-204)\n";

file_put_contents($dir . '/README.md', <<<'MD'
# Sample pack

All data here is fake, but the documents are real PDFs.

## Documents

| File | What it is | How the app reads it |
|---|---|---|
| `PO-2026-0410.pdf` | standard BGT purchase order | text (pdftotext) |
| `PO-2026-0411.pdf` | standard BGT purchase order | text (pdftotext) |
| `PO-2026-0412.pdf` | standard BGT purchase order | text (pdftotext) |
| `PO-2026-0413.pdf` | **scanned** BGT purchase order — image only, no text layer | **OCR only** |
| `REDACTED-PO-8842.pdf` | a different buyer, different layout, prices and supplier name redacted | text; vendor code `SUP-204` |

## Data files

| File | Columns | Used for |
|---|---|---|
| `vendors.csv` | `code, name, email` | vendor master import |
| `manifest.csv` | `po_no, vendor_code` | exact PO → vendor matching |

## Try it

1. Sign in and open **Vendors** → import `vendors.csv`.
2. Open **New batch**, attach `manifest.csv` and the four BGT PDFs, press *Read files and preview*.
3. The three text PDFs match directly. `PO-2026-0413` matches only through OCR
   (Settings shows whether Tesseract and pdftoppm were found).
4. Then upload `REDACTED-PO-8842.pdf` alone. It has a different layout and a vendor
   code in a different format (`SUP-204`) — it should still match, and its detail page
   should show the fields it could read while the redacted prices stay unreadable.

The BGT vendor codes also exist in the demo master created by `seed.php`.
MD);

echo "\nDone. Samples in $dir\n";
exit(0);

/* ------------------------------------------------------------ */

function po_lines(string $poNo, string $code, string $name): array
{
    $line = static fn(string $text, int $size = 11, string $style = '') => ['text' => $text, 'size' => $size, 'style' => $style];

    return [
        $line('BGT OILFIELD SERVICES LIMITED', 17, 'bold'),
        $line('Procurement Department · Port Harcourt, Nigeria', 10, 'soft'),
        $line(''),
        $line('PURCHASE ORDER', 15, 'bold'),
        $line(''),
        $line("PO NO: $poNo                                    DATE: " . date('d/m/Y')),
        $line('BUYER REF: PR-' . random_int(5000, 5999) . '                            CURRENCY: NGN'),
        $line(''),
        $line("VENDOR CODE: $code", 12, 'bold'),
        $line("VENDOR NAME: $name", 12),
        $line('ADDRESS: 14 Trans-Amadi Industrial Layout, Port Harcourt', 10),
        $line('ATTN: Accounts Department', 10),
        $line(''),
        $line('DELIVERY: BGT Base, Trans-Amadi, Port Harcourt'),
        $line('PAYMENT TERMS: 30 days from invoice'),
        $line('REQUIRED BY: ' . date('d/m/Y', strtotime('+18 days'))),
        $line(''),
        $line('ITEM  DESCRIPTION                          QTY   UOM   UNIT PRICE        AMOUNT', 10, 'bold'),
        $line('1     Industrial supply item                 10    ea    125,000.00    1,250,000.00'),
        $line('2     Consumables and fittings                4    ea     78,500.00      314,000.00'),
        $line('3     Freight and handling                    1    lot     14,000.00       14,000.00'),
        $line(''),
        $line('                                              SUBTOTAL:   1,578,000.00'),
        $line('                                              VAT 7.5%:     118,350.00'),
        $line('                                              TOTAL:      1,696,350.00', 12, 'bold'),
        $line(''),
        $line('Notes: deliver to the address above and quote the PO number on all documents.', 10, 'soft'),
        $line('This purchase order is confidential and addressed to the named vendor only.', 10, 'soft'),
        $line(''),
        $line('Authorised by: Procurement Department', 11, 'bold'),
    ];
}
