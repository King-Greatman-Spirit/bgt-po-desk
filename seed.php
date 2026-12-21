<?php
declare(strict_types=1);

/**
 * Demo seeder — creates a usable company: users, vendors, a batch of 75 POs.
 *
 *   php seed.php
 *
 * Everything is disposable. Run it again to reset the demo to a clean state.
 */

require __DIR__ . '/app/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit('Run this from the command line.');
}

/* ---------------- Reset ---------------- */

$db = getenv('BGT_DB_PATH') ?: BGT_STORAGE . '/bgt.sqlite';
foreach ([$db, $db . '-wal', $db . '-shm'] as $file) {
    if (is_file($file)) {
        unlink($file);
    }
}
/* Only the default database owns the shared folders. A demo run pointed
   elsewhere (BGT_DB_PATH) must not touch the real outbox or stored POs. */
if ($db === BGT_STORAGE . '/bgt.sqlite') {
    foreach (['pos', 'outbox', 'tmp'] as $dir) {
        $target = BGT_STORAGE . '/' . $dir;
        if (is_dir($target)) {
            foreach (new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($target, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            ) as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
        }
        @mkdir($target, 0775, true);
    }
}

$pdo = getDB();

echo "Database reset.\n";

/* ---------------- Users ---------------- */

$pdo->prepare('INSERT INTO users (name, email, password_hash) VALUES (?, ?, ?)')
    ->execute(['Procurement Admin', 'admin@bgt.local', password_hash('BgtDemo!2026', PASSWORD_DEFAULT)]);

echo "User: admin@bgt.local / BgtDemo!2026\n";

/* ---------------- Vendors ---------------- */

$names = [
    'Zenith Oilfield Supplies', 'Delta Marine Services', 'Nova Industrial Parts', 'Greenfield Logistics',
    'Atlantic Valve Company', 'Kano Steel Works', 'Riverine Engineering', 'Pinnacle Safety Systems',
    'Harmony Electricals', 'Sahara Pump Solutions', 'Coastal Fabrication', 'Midwest Instruments',
    'Eagle Rock Chemicals', 'Bluewater Dredging', 'Summit Cranes', 'Prime Hydraulics',
    'Silverline Coatings', 'Ogun Welding Works', 'Northgate Pipes', 'Sunrise Packaging',
    'Titan Bolt & Fastener', 'Victoria Bearings', 'Lagos Power Cables', 'Everest Insulation',
    'Crown Gaskets', 'Redline Filters', 'Falcon Instruments', 'Sterling Rubber',
    'Oceanic Valves', 'Bedrock Civil Works', 'Highpoint Survey', 'Quantum Calibration',
    'Golden Gate Foods', 'Iroko Timber & Board', 'Sapphire Cleaning', 'Midas Paint Supply',
    'Unity Security Services', 'Crescent Medical Supplies',
];

$insert = $pdo->prepare('INSERT INTO vendors (code, name, email, is_active) VALUES (?, ?, ?, 1)');
$vendors = [];

foreach ($names as $i => $name) {
    $code = sprintf('BGT-V%04d', $i + 1);
    $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name) ?: 'vendor');
    $email = 'accounts@' . trim($slug, '-') . '.example';

    /* One deliberately broken address so the retry story is real. */
    if ($code === 'BGT-V0031') {
        $email = 'broken@@highpoint-survey.example';
    }

    $insert->execute([$code, $name, $email]);
    $vendors[] = ['id' => (int) $pdo->lastInsertId(), 'code' => $code, 'name' => $name, 'email' => $email];
}

echo count($vendors) . " vendors created.\n";

/* ---------------- Batch of 75 POs ---------------- */

$pdo->prepare('INSERT INTO batches (label, note, created_by) VALUES (?, ?, 1)')
    ->execute(['Batch 2026-041', 'Seeded demo batch — 75 purchase orders, 38 vendors']);
$batchId = (int) $pdo->lastInsertId();

$dir = BGT_STORAGE . '/pos/' . $batchId;
mkdir($dir, 0775, true);

$insertPo = $pdo->prepare(
    'INSERT INTO pos (batch_id, po_no, vendor_id, vendor_code_raw, file_name, file_path, status)
     VALUES (?, ?, ?, ?, ?, ?, ?)'
);

$total = 75;
$counter = 0;

for ($n = 0; $n < $total; $n++) {
    $poNo = sprintf('PO-2026-%04d', 410 + $n);
    $fileName = $poNo . '.pdf';

    /* Two files deliberately carry no vendor code — the "needs a human" path. */
    $unmatched = in_array($n, [7, 41], true);
    $vendor = $vendors[$n % count($vendors)];

    $lines = [
        'BGT OILFIELD SERVICES LIMITED',
        'PURCHASE ORDER',
        '',
        'PO NO: ' . $poNo,
        'DATE: ' . date('d/m/Y', strtotime('-2 days')),
        'BUYER REF: PR-' . (5200 + $n),
        '',
    ];

    if (!$unmatched) {
        $lines[] = 'VENDOR CODE: ' . $vendor['code'];
    }
    $lines[] = 'VENDOR NAME: ' . $vendor['name'];
    $lines[] = 'DELIVERY: BGT Base, Trans-Amadi, Port Harcourt';
    $lines[] = 'PAYMENT TERMS: 30 days from invoice';
    $lines[] = '';
    $lines[] = 'LINE  ITEM                                  QTY   UNIT PRICE      AMOUNT';
    $lines[] = '1     ' . str_pad('Industrial supply item', 37) . '  10    125,000.00   1,250,000.00';
    $lines[] = '2     ' . str_pad('Consumables and fittings', 37) . '   4     78,500.00     314,000.00';
    $lines[] = '';
    $lines[] = 'SUBTOTAL: NGN 1,564,000.00';
    $lines[] = 'VAT 7.5%: NGN   117,300.00';
    $lines[] = 'TOTAL:    NGN 1,681,300.00';
    $lines[] = '';
    $lines[] = 'Authorised by: Procurement Department';
    $lines[] = 'This purchase order is confidential and addressed to the named vendor only.';

    pdf_make_demo($dir . '/' . $fileName, $lines);

    $insertPo->execute([
        $batchId,
        $poNo,
        $unmatched ? null : $vendor['id'],
        $unmatched ? null : $vendor['code'],
        $fileName,
        $batchId . '/' . $fileName,
        $unmatched ? 'unmatched' : 'pending',
    ]);

    $counter++;
}

echo "$counter purchase orders written with real PDF files.\n";
echo "Batch #$batchId — Batch 2026-041\n";
echo "\nNext: php -S 127.0.0.1:8099 -t public   (or serve public/ through Laragon)\n";
