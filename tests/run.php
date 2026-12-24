<?php
declare(strict_types=1);

/**
 * Test suite.
 *
 *   php tests/run.php            (or: composer test)
 *
 * Runs against a throwaway database and outbox, so the demo data is
 * never touched. Exit code 0 = all passed, 1 = at least one failure.
 */

$tmpDb = sys_get_temp_dir() . '/bgt-test-' . bin2hex(random_bytes(4)) . '.sqlite';
$tmpOutbox = sys_get_temp_dir() . '/bgt-test-outbox-' . bin2hex(random_bytes(4));

putenv('BGT_DB_PATH=' . $tmpDb);
putenv('BGT_OUTBOX=' . $tmpOutbox);

require __DIR__ . '/../app/bootstrap.php';

$passed = 0;
$failed = 0;

function section(string $title): void
{
    echo "\n" . $title . "\n" . str_repeat('-', strlen($title)) . "\n";
}

function check(string $label, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "  ok    $label\n";
    } else {
        $failed++;
        echo "  FAIL  $label" . ($detail !== '' ? "  [$detail]" : '') . "\n";
    }
}

$pdo = getDB();

/* ------------------------------------------------------------ */

section('Text helpers');
check('normalise_code uppercases and trims', normalise_code(' bgt-v0001 ') === 'BGT-V0001');
check('normalise_code strips punctuation', normalise_code('PO-1:') === 'PO-1');

section('Filename tokens');
$tokens = tokens_from_filename('PO-2026-0417 BGT-V0012.pdf');
check('whole name normalised', in_array('PO-2026-0417-BGT-V0012', $tokens, true), implode(',', $tokens));
check('vendor code token found', in_array('BGT-V0012', $tokens, true));

section('Vendor names');
$pdo->exec("INSERT INTO vendors (code, name, email) VALUES ('V-9001', 'Atlas Demo Supplies Ltd', 'accounts@atlas.example')");
check('normalise_name strips punctuation', normalise_name('Atlas Demo Supplies, Ltd.') === 'ATLAS DEMO SUPPLIES LTD');
check('find_vendor_by_name exact', (find_vendor_by_name('Atlas Demo Supplies LTD')['code'] ?? '') === 'V-9001');
check('find_vendor_by_name tolerates LIMITED', (find_vendor_by_name('Atlas Demo Supplies Limited')['code'] ?? '') === 'V-9001');
check('find_vendor_by_name rejects short junk', find_vendor_by_name('LTD') === null);

section('Email cells');
check('first_valid_email picks from a list', first_valid_email('a@x.com, b@y.com') === 'a@x.com');
check('first_valid_email repairs a spaced address', first_valid_email('williamplumbing global@yahoo.com') === 'global@yahoo.com');
check('first_valid_email rejects junk', first_valid_email('not-an-email') === '');

$csv = tempnam(sys_get_temp_dir(), 'bgt-csv-');
file_put_contents($csv, "code,name,email,category\nV-7001,Alpha Ltd,a@alpha.example,Marine Equipment\nV-7002,Beta Ltd,\"beta1@b.example, beta2@b.example\"\nV-7003,Gamma Ltd,gammamail\n");
[$added, $updated, $skipped, $noEmail] = import_vendors_csv($csv);
unlink($csv);
check('import keeps every vendor', $added === 3 && $skipped === 0, "added=$added skipped=$skipped");
check('import takes the first valid email', (find_vendor('V-7002')['email'] ?? '') === 'beta1@b.example');
check('import keeps vendor with unusable email', $noEmail === 1 && find_vendor('V-7003') !== null && (find_vendor('V-7003')['email'] ?? 'x') === '');
check('import reads the category', (find_vendor('V-7001')['category'] ?? '') === 'Marine Equipment');
check('categories merge without repeats', merge_categories('A; B', 'B', 'C') === 'A;B;C');

$csv = tempnam(sys_get_temp_dir(), 'bgt-csv-');
file_put_contents($csv, "code,name,email,category\nV-9999,Alpha Ltd,,Another Category\n");
[$added, $updated] = import_vendors_csv($csv);
unlink($csv);
check(
    're-import updates by name instead of duplicating',
    $added === 0 && $updated === 1
        && (int) $pdo->query("SELECT COUNT(*) FROM vendors WHERE name = 'Alpha Ltd'")->fetchColumn() === 1,
    "added=$added updated=$updated"
);
check(
    're-import keeps both categories',
    (find_vendor('V-7001')['category'] ?? '') === 'Marine Equipment;Another Category',
    (string) (find_vendor('V-7001')['category'] ?? '')
);

$names = extract_vendor_names("VENDOR:\nAttn: Joy Izomor\nAtlas Demo Supplies LTD\nFCT, Abuja");
check('extract_vendor_names finds the company line', in_array('Atlas Demo Supplies LTD', $names, true), implode(' | ', $names));

[$vendor, $identifier, $how] = resolve_vendor_any(['NOPE-1'], ['Atlas Demo Supplies LTD']);
check('resolve_vendor_any falls back to name', $vendor !== null && $how === 'name', (string) $how);

section('Vendor master');
$pdo->exec("INSERT INTO vendors (code, name, email) VALUES ('BGT-V0001', 'Zenith Oilfield Supplies', 'accounts@zenith.example')");
check('find_vendor by exact code', (find_vendor('BGT-V0001')['name'] ?? '') === 'Zenith Oilfield Supplies');
check('find_vendor is case-insensitive', find_vendor('bgt-v0001') !== null);
[$vendor, $code] = resolve_vendor(['JUNK-1', 'BGT-V0001', 'BGT-V9999']);
check('resolve_vendor skips unknown candidates', $vendor !== null && $code === 'BGT-V0001');
check('resolve_vendor returns nothing when none exist', resolve_vendor(['JUNK-1'])[0] === null);

section('Field extraction');
$found = extract_fields("PO NO: PO-2026-0410\nVENDOR CODE: BGT-V0001");
check('PO number found', in_array('PO-2026-0410', $found['po_nos'], true));
check('vendor code found', in_array('BGT-V0001', $found['vendor_codes'], true));
check('empty text yields no candidates', extract_fields('') === ['po_nos' => [], 'vendor_codes' => []]);

section('PDF reading');
$textRead = pdf_extract(__DIR__ . '/../samples/PO-2026-0410.pdf');
check('text PDF read directly', $textRead['source'] === 'text' && str_contains($textRead['text'], 'PURCHASE ORDER'));

$scanRead = pdf_extract(__DIR__ . '/../samples/PO-2026-0413.pdf');
$ocrAvailable = ocr_bins() !== null;
check(
    'scanned PDF: OCR when available, otherwise stops honestly',
    $ocrAvailable
        ? ($scanRead['source'] === 'ocr' && str_contains($scanRead['text'], 'PO-2026-0413'))
        : $scanRead['source'] === 'none',
    'source=' . $scanRead['source']
);
if ($ocrAvailable) {
    check('OCR text yields the vendor code', in_array('BGT-V0004', extract_fields($scanRead['text'])['vendor_codes'], true));
}

section('Email copy');
setting_set('mail_copy_to', 'records@gmail.example');
check('copy address is kept', copy_to_email() === 'records@gmail.example');
setting_set('mail_driver', 'log');
send_mail('vendor@example.com', 'Vendor', 'Copy test', '<p>Hi</p>');
$copyFile = '';
foreach (glob($tmpOutbox . '/*/*.eml') ?: [] as $file) {
    if (str_contains((string) file_get_contents($file), '[Copy] Copy test')) {
        $copyFile = $file;
    }
}
check('the copy is sent as its own email', $copyFile !== '');
check(
    'the copy is addressed to the copy address',
    $copyFile !== '' && str_contains((string) file_get_contents($copyFile), 'To: BGT records <records@gmail.example>')
);
setting_set('mail_copy_to', '');
check('no copy when the address is empty', copy_to_email() === '');

setting_set('mail_from_name', '');
check('sender name falls back to BGT Procurement', str_contains(build_eml('v@example.com', 'V', 'T', 'x', []), 'From: BGT Procurement <'));

section('Delivery');$stored = 'bgt-test-' . bin2hex(random_bytes(4)) . '.pdf';
copy(__DIR__ . '/../samples/PO-2026-0410.pdf', BGT_STORAGE . '/pos/' . $stored);

$pdo->exec("INSERT INTO batches (label) VALUES ('unit test batch')");
$batchId = (int) $pdo->lastInsertId();
$vendorId = (int) find_vendor('BGT-V0001')['id'];

$pdo->prepare('INSERT INTO pos (batch_id, po_no, vendor_id, file_name, file_path) VALUES (?, ?, ?, ?, ?)')
    ->execute([$batchId, 'PO-TEST-1', $vendorId, 't.pdf', $stored]);
$poId = (int) $pdo->lastInsertId();

$result = deliver($poId);
check('first delivery succeeds in demo mode', $result['ok'] && $result['status'] === 'sent', $result['detail']);
$result = deliver($poId);
check('second delivery is refused', $result['ok'] && $result['detail'] === 'Already delivered');
check('exactly one delivery row', (int) $pdo->query("SELECT COUNT(*) FROM deliveries WHERE po_id = $poId")->fetchColumn() === 1);

$pdo->exec("INSERT INTO vendors (code, name, email) VALUES ('BGT-BAD', 'Bad Email Ltd', 'not-an-email')");
$badVendor = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO pos (batch_id, po_no, vendor_id, file_name, file_path) VALUES (?, ?, ?, ?, ?)')
    ->execute([$batchId, 'PO-TEST-2', $badVendor, 't2.pdf', $stored]);
$badPo = (int) $pdo->lastInsertId();

$result = deliver($badPo);
check('invalid vendor email fails with a reason', !$result['ok'] && $result['status'] === 'failed' && str_contains($result['detail'], 'not valid'), $result['detail']);

$pdo->exec("UPDATE vendors SET email = 'good@example.com' WHERE id = $badVendor");
$result = deliver($badPo);
check('retry after fixing the vendor succeeds', $result['ok'] && $result['status'] === 'sent', $result['detail']);

$pdo->prepare('INSERT INTO pos (batch_id, po_no, file_name, file_path) VALUES (?, ?, ?, ?)')
    ->execute([$batchId, 'PO-TEST-3', 't3.pdf', $stored]);
$result = deliver((int) $pdo->lastInsertId());
check('unmatched PO is blocked, not sent', $result['status'] === 'unmatched');

section('Batch stats');
$stats = batch_stats($batchId);
check('stats count each state', $stats['sent'] === 2 && $stats['unmatched'] === 1 && $stats['total'] === 3, json_encode($stats));

section('RFQ');
$preset = $pdo->prepare('INSERT OR IGNORE INTO rfq_presets (kind, value) VALUES (?, ?)');
$preset->execute(['title', 'Hose quote']);
$preset->execute(['category', 'Marine Equipment']);
$presetCount = (int) $pdo->query("SELECT COUNT(*) FROM rfq_presets WHERE value IN ('Hose quote', 'Marine Equipment')")->fetchColumn();
check('RFQ custom titles and categories can be saved as reusable presets', $presetCount === 2);
$pdo->exec("INSERT INTO rfqs (title, category, body, due_date) VALUES ('Hose quote', 'Marine Equipment', 'Need 10 hoses', '2027-01-15')");
$rfqId = (int) $pdo->lastInsertId();
$recipient = $pdo->prepare('INSERT INTO rfq_vendors (rfq_id, vendor_id, email) SELECT ?, id, email FROM vendors WHERE id = ?');
$recipient->execute([$rfqId, (int) find_vendor('BGT-V0001')['id']]);
$recipient->execute([$rfqId, (int) find_vendor('BGT-BAD')['id']]);
$firstRecipientId = (int) $pdo->lastInsertId() - 1;
$secondRecipientId = $firstRecipientId + 1;

$pdo->exec("INSERT INTO rfqs (title, category, body) VALUES ('Valve quote', 'Marine Equipment', 'Need 4 valves')");
$secondRfqId = (int) $pdo->lastInsertId();
$recipient->execute([$secondRfqId, (int) find_vendor('BGT-V0001')['id']]);
$secondRfqRecipientId = (int) $pdo->lastInsertId();

$selectedTally = rfq_send_selected([$firstRecipientId, $secondRfqRecipientId, $firstRecipientId]);
check(
    'RFQ queue sends only selected rows across multiple RFQs',
    $selectedTally['sent'] === 2 && $selectedTally['failed'] === 0 && $selectedTally['skipped'] === 0,
    json_encode($selectedTally)
);
$skippedTally = rfq_send_selected([$firstRecipientId]);
check('RFQ queue skips rows that are no longer pending', $skippedTally['sent'] === 0 && $skippedTally['skipped'] === 1, json_encode($skippedTally));

$snapshotStmt = $pdo->prepare('SELECT sent_subject, sent_body_html, sent_to FROM rfq_vendors WHERE id = ?');
$snapshotStmt->execute([$firstRecipientId]);
$sentSnapshot = $snapshotStmt->fetch() ?: [];
check(
    'RFQ delivery keeps an exact email snapshot for viewing',
    str_contains((string) ($sentSnapshot['sent_subject'] ?? ''), 'Request for Quote: Hose quote')
        && str_contains((string) ($sentSnapshot['sent_body_html'] ?? ''), 'Need 10 hoses')
        && filter_var((string) ($sentSnapshot['sent_to'] ?? ''), FILTER_VALIDATE_EMAIL) !== false
);

$tally = rfq_send_all($rfqId);
check('RFQ send-all handles the remaining waiting vendor', $tally['sent'] === 1 && $tally['failed'] === 0, json_encode($tally));
$rfqStats = rfq_stats($rfqId);
check('RFQ stats count what was sent', $rfqStats['sent'] === 2 && $rfqStats['pending'] === 0, json_encode($rfqStats));
$rfqMails = 0;
foreach (glob($tmpOutbox . '/*/*.eml') ?: [] as $file) {
    if (str_contains((string) file_get_contents($file), 'Request for Quote: Hose quote')) {
        $rfqMails++;
    }
}
check('RFQ email carries the subject', $rfqMails >= 2, "found=$rfqMails");
$sampleRfq = ['id' => $rfqId, 'title' => 'Hose quote', 'body' => '<p><strong>Need</strong> 10 hoses</p>', 'due_date' => '2027-01-15'];
check(
    'RFQ email greets the vendor and keeps safe formatting',
    str_contains(rfq_email_html($sampleRfq, ['v_name' => 'Zenith Oilfield Supplies']), 'Dear Zenith Oilfield Supplies,')
        && str_contains(rfq_email_html($sampleRfq, ['name' => 'Zenith Oilfield Supplies']), '<strong>Need</strong> 10 hoses')
);
$cleaned = rfq_clean_body('<p onclick="bad()"><strong>Bold</strong><script>alert(1)</script></p>');
check('RFQ rich text keeps safe formatting only', $cleaned === '<p><strong>Bold</strong>alert(1)</p>', $cleaned);

section('Deleting');$badVendorId = (int) find_vendor('BGT-BAD')['id'];
[$dPos, $dDel, $dFiles] = delete_vendor($badVendorId);
check(
    'deleting a vendor deletes its POs and delivery records',
    find_vendor('BGT-BAD') === null
        && (int) $pdo->query("SELECT COUNT(*) FROM pos WHERE vendor_id = $badVendorId")->fetchColumn() === 0
        && $dPos === 1 && $dDel >= 1,
    "pos=$dPos deliveries=$dDel files=$dFiles"
);

[$bPos, $bDel] = delete_batch($batchId);
check(
    'deleting a batch deletes its POs',
    (int) $pdo->query("SELECT COUNT(*) FROM pos WHERE batch_id = $batchId")->fetchColumn() === 0
        && (int) $pdo->query("SELECT COUNT(*) FROM batches WHERE id = $batchId")->fetchColumn() === 0,
    "pos=$bPos deliveries=$bDel"
);

$pdo->exec("INSERT INTO batches (label) VALUES ('delete one test')");
$oneBatch = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO pos (batch_id, po_no, file_name, file_path) VALUES (?, ?, ?, ?)')
    ->execute([$oneBatch, 'PO-ONE', 'one.pdf', 'one.pdf']);
$onePo = (int) $pdo->lastInsertId();
check('deleting one PO removes just it', delete_po($onePo)
    && (int) $pdo->query("SELECT COUNT(*) FROM pos WHERE id = $onePo")->fetchColumn() === 0
    && (int) $pdo->query("SELECT COUNT(*) FROM batches WHERE id = $oneBatch")->fetchColumn() === 1);
delete_batch($oneBatch);

/* ------------------------------------------------------------ */

if (is_file(BGT_STORAGE . '/pos/' . $stored)) {
    unlink(BGT_STORAGE . '/pos/' . $stored);
}

$pdo = null;
closeDB();
foreach ([$tmpDb, $tmpDb . '-wal', $tmpDb . '-shm'] as $file) {
    if (is_file($file)) {
        unlink($file);
    }
}
foreach (glob($tmpOutbox . '/*/*') ?: [] as $file) {
    unlink($file);
}
foreach (glob($tmpOutbox . '/*') ?: [] as $dir) {
    rmdir($dir);
}
if (is_dir($tmpOutbox)) {
    rmdir($tmpOutbox);
}

echo "\n" . str_repeat('=', 46) . "\n";
echo "$passed passed, $failed failed\n";

exit($failed > 0 ? 1 : 0);
