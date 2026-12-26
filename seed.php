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

$defaultSqlite = BGT_STORAGE . '/bgt.sqlite';
$dbPath = getenv('BGT_DB_PATH') ?: $defaultSqlite;
$isDefaultTarget = !db_is_mysql() && $dbPath === $defaultSqlite;

if (db_is_mysql()) {
    db_reset_database(false);
} else {
    closeDB();
    foreach ([$dbPath, $dbPath . '-wal', $dbPath . '-shm'] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
}
/* Only the default database owns the shared folders. A demo run pointed
   elsewhere (BGT_DB_PATH or MySQL) must not touch the real outbox or stored POs. */
if ($isDefaultTarget) {
    foreach (['pos', 'outbox', 'tmp', 'inbox', 'quotes'] as $dir) {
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

echo "Database reset (" . db_description() . ").\n";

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
if (!is_dir($dir)) {
    mkdir($dir, 0775, true);
}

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

/* ---------------- Demo RFQ with replies and quotes ---------------- */

$demoCodes = ['BGT-V0016', 'BGT-V0001', 'BGT-V0002', 'BGT-V0003'];
$demoVendors = [];
foreach ($demoCodes as $code) {
    $vendor = find_vendor($code);
    if ($vendor) {
        $demoVendors[$code] = $vendor;
    }
}

if (count($demoVendors) === 4) {
    $pdo->prepare("UPDATE vendors SET category = 'Hydraulic Equipment' WHERE code IN ('BGT-V0016', 'BGT-V0001', 'BGT-V0002', 'BGT-V0003')")->execute();

    $rfqTitle = 'RFQ Demo — Hydraulic Hose Supply';
    $rfqBody = '<p>Supply of hydraulic hoses, fittings and crimping service for the Port Harcourt base.</p>'
        . '<p>Please quote unit prices, delivery lead time, payment terms and quote validity.</p>';
    $dueDate = date('Y-m-d', strtotime('+7 days'));
    $pdo->prepare('INSERT INTO rfqs (title, category, body, due_date, created_by) VALUES (?, ?, ?, ?, 1)')
        ->execute([$rfqTitle, 'Hydraulic Equipment', $rfqBody, $dueDate]);
    $rfqId = (int) $pdo->lastInsertId();

    $sentTs = strtotime('-2 days');
    $sentAt = date('Y-m-d H:i:s', $sentTs);
    $subject = 'Request for Quote: ' . $rfqTitle;
    $sentMessageIds = [
        'BGT-V0016' => '<demo-prime-sent@bgt.example>',
        'BGT-V0001' => '<demo-zenith-sent@bgt.example>',
        'BGT-V0002' => '<demo-delta-sent@bgt.example>',
        'BGT-V0003' => '<demo-nova-sent@bgt.example>',
    ];

    $insertRecipient = $pdo->prepare(
        'INSERT INTO rfq_vendors
            (rfq_id, vendor_id, email, status, attempts, sent_at, sent_subject, sent_body_html,
             sent_to, sent_vendor_name, sent_from_name, sent_message_id)
         VALUES (?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?)'
    );
    foreach ($demoVendors as $code => $vendor) {
        $insertRecipient->execute([
            $rfqId,
            (int) $vendor['id'],
            (string) $vendor['email'],
            'sent',
            $sentAt,
            $subject,
            rfq_email_html(['id' => $rfqId, 'title' => $rfqTitle, 'body' => $rfqBody, 'due_date' => $dueDate], ['name' => $vendor['name']]),
            (string) $vendor['email'],
            (string) $vendor['name'],
            'BGT Procurement',
            $sentMessageIds[$code],
        ]);
    }

    log_rfq_activity($rfqId, 'rfq_created', 'Demo RFQ created with 4 invited vendors', 1);
    log_rfq_activity($rfqId, 'rfq_sent', 'Invitations sent to 4 vendors (demo outbox)', 1);

    $primeBody = "Dear Procurement Team,\n\nThank you for your enquiry. Our quotation for the hydraulic hose supply is below.\n\n"
        . "Quote Ref: Q-PH-2026-118\n\n"
        . "Description | Qty | Unit | Unit Price | Amount\n"
        . "Hydraulic hose 1/2 inch R2 | 100 | m | 12,500.00 | 1,250,000.00\n"
        . "Hydraulic hose 3/4 inch R2 | 80 | m | 15,000.00 | 1,200,000.00\n"
        . "Hydraulic fittings 1/2 inch | 200 | pcs | 2,500.00 | 500,000.00\n"
        . "Hydraulic crimping service | 1 | lot | 150,000.00 | 150,000.00\n\n"
        . "Subtotal: NGN 3,100,000.00\nVAT (7.5%): NGN 232,500.00\nTotal including VAT: NGN 3,332,500.00\n\n"
        . "Delivery: 10 working days\nPayment terms: 30 days from invoice\nValidity: 30 days\n\n"
        . "Kind regards,\nPrime Hydraulics Sales";

    $zenithBody = "Dear Procurement Team,\n\nPlease find our quotation below.\n\n"
        . "Quote Ref: ZOS/Q/2026/441\n\n"
        . "Description | Qty | Unit | Unit Price | Amount\n"
        . "Hydraulic hose 1/2 inch R2 | 100 | m | 13,200.00 | 1,320,000.00\n"
        . "Hydraulic hose 3/4 inch R2 | 80 | m | 15,800.00 | 1,264,000.00\n"
        . "Hydraulic fittings 1/2 inch | 200 | pcs | 2,650.00 | 530,000.00\n"
        . "Hydraulic crimping service | 1 | lot | 120,000.00 | 120,000.00\n\n"
        . "Subtotal: NGN 3,234,000.00\nVAT (7.5%): NGN 242,550.00\nTotal including VAT: NGN 3,476,550.00\n\n"
        . "Delivery: 7 working days\nPayment terms: 15 days from invoice\nValidity: 21 days\n\n"
        . "Regards,\nZenith Oilfield Supplies";

    $deltaBody = "Dear Procurement Team,\n\nThank you for the opportunity to quote. Our offer is as follows.\n\n"
        . "Quote Ref: DMS-2026-0891\n\n"
        . "Description | Qty | Unit | Unit Price | Amount\n"
        . "Hydraulic hose 1/2 inch R2 | 100 | m | 11,900.00 | 1,190,000.00\n"
        . "Hydraulic hose 3/4 inch R2 | 80 | m | 14,500.00 | 1,160,000.00\n"
        . "Hydraulic fittings 1/2 inch | 200 | pcs | 2,400.00 | 480,000.00\n"
        . "Hydraulic crimping service | 1 | lot | 175,000.00 | 175,000.00\n\n"
        . "Subtotal: NGN 3,005,000.00\nVAT (7.5%): NGN 225,375.00\nTotal including VAT: NGN 3,230,375.00\n\n"
        . "Delivery: 14 working days\nPayment terms: 45 days from invoice\nValidity: 14 days\n\n"
        . "Best regards,\nDelta Marine Services";

    $seededReplies = [
        'BGT-V0016' => [
            'message_id' => 'demo-prime-2026@supplier.example',
            'from_name' => 'Prime Hydraulics Sales',
            'hours' => 6,
            'body' => $primeBody,
            'confirm' => true,
            'rating' => 4,
            'financial_notes' => 'Bank reference confirmed; supplied similar volumes last quarter.',
            'notes' => 'Prices include delivery to Port Harcourt base. VAT shown separately.',
        ],
        'BGT-V0001' => [
            'message_id' => 'demo-zenith-2026@supplier.example',
            'from_name' => 'Zenith Oilfield Supplies',
            'hours' => 20,
            'body' => $zenithBody,
            'confirm' => true,
            'rating' => 5,
            'financial_notes' => 'Strong balance sheet and existing credit line with BGT.',
            'notes' => 'Faster delivery but shorter payment terms and validity.',
        ],
    ];

    $insertReply = $pdo->prepare(
        'INSERT INTO rfq_replies
            (rfq_id, vendor_id, rfq_vendor_id, message_id, in_reply_to, from_email, from_name, subject,
             body_text, received_at, captured_at, source, matched_by, match_note, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)'
    );

    foreach ($seededReplies as $code => $data) {
        $vendor = $demoVendors[$code];
        $stmt = $pdo->prepare('SELECT id FROM rfq_vendors WHERE rfq_id = ? AND vendor_id = ?');
        $stmt->execute([$rfqId, (int) $vendor['id']]);
        $rfqVendorId = (int) $stmt->fetchColumn();
        $receivedAt = date('Y-m-d H:i:s', $sentTs + $data['hours'] * 3600);

        $insertReply->execute([
            $rfqId,
            (int) $vendor['id'],
            $rfqVendorId,
            $data['message_id'],
            trim($sentMessageIds[$code], '<>'),
            (string) $vendor['email'],
            $data['from_name'],
            'Re: ' . $subject . ' (RFQ #' . $rfqId . ')',
            $data['body'],
            $receivedAt,
            date('Y-m-d H:i:s'),
            'demo',
            'in-reply-to',
            'Matched by email thread header',
        ]);
        $replyId = (int) $pdo->lastInsertId();
        $ingested = quote_ingest_reply($replyId, 1);
        if (!empty($ingested['quote_id'])) {
            quote_save($rfqId, (int) $vendor['id'], [
                'financial_rating' => (string) $data['rating'],
                'financial_notes' => $data['financial_notes'],
                'notes' => $data['notes'],
            ], 1, (bool) $data['confirm']);
        }
    }

    /* Delta's reply waits in the demo drop folder so "Check mailbox" can
       capture it live and draft the third quote for review. */
    $delta = $demoVendors['BGT-V0002'];
    $deltaDate = date('r', $sentTs + 30 * 3600);
    $deltaSubject = str_replace(['—', '–'], '-', $subject);
    $deltaEml = 'From: "Delta Marine Services" <' . $delta['email'] . ">\r\n"
        . 'To: "BGT Procurement" <' . setting('mail_from', 'purchase.orders@bgt.example') . ">\r\n"
        . 'Subject: Re: ' . $deltaSubject . ' (RFQ #' . $rfqId . ")\r\n"
        . 'Date: ' . $deltaDate . "\r\n"
        . "Message-ID: <demo-delta-2026@supplier.example>\r\n"
        . "In-Reply-To: <demo-delta-sent@bgt.example>\r\n"
        . "MIME-Version: 1.0\r\n"
        . "Content-Type: text/plain; charset=utf-8\r\n"
        . "Content-Transfer-Encoding: 8bit\r\n\r\n"
        . str_replace("\n", "\r\n", $deltaBody) . "\r\n";
    $inbox = inbox_dir();
    if (!is_dir($inbox)) {
        @mkdir($inbox, 0775, true);
    }
    @file_put_contents($inbox . '/demo-reply-delta-marine.eml', $deltaEml);

    echo "Demo RFQ #$rfqId created: 4 vendors, 2 confirmed quotes, 1 reply waiting in the demo inbox, 1 non-responder.\n";
}

echo "\nNext: php -S 127.0.0.1:8099 -t public   (or serve public/ through Laragon)\n";
