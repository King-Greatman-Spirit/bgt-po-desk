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

file_put_contents($dir . '/README.md', <<<'MD'
# Sample pack

All data here is fake, but the documents are real PDFs.

| File | What it proves |
|---|---|
| `vendors.csv` | the vendor master import format |
| `manifest.csv` | the PO → vendor manifest format |
| `PO-2026-0410..0412.pdf` | normal, text-based POs |
| `PO-2026-0413.pdf` | a **scanned** PO: an image with no text layer. Only OCR can read it. |

## Try it

1. Sign in, open **Vendors** and import `vendors.csv`.
2. Open **New batch**, attach `manifest.csv` and all four PDFs, press *Read files and preview*.
3. The three text PDFs match directly. `PO-2026-0413` matches only if OCR is available
   (Settings shows whether Tesseract + pdftoppm were found).

The vendor codes also match the demo master created by `seed.php`, so the pack works
without importing anything.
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
