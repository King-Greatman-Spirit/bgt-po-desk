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
$tmpInbox = sys_get_temp_dir() . '/bgt-test-inbox-' . bin2hex(random_bytes(4));
$tmpQuotes = sys_get_temp_dir() . '/bgt-test-quotes-' . bin2hex(random_bytes(4));

/* Optional MySQL run: BGT_TEST_MYSQL=1 BGT_TEST_MYSQL_DB=bgt_test php tests/run.php
   (the named database is wiped, so never point it at real data). */
$useMysql = getenv('BGT_TEST_MYSQL') === '1';
if ($useMysql) {
    putenv('BGT_DB_DRIVER=mysql');
    putenv('BGT_DB_NAME=' . (getenv('BGT_TEST_MYSQL_DB') ?: 'bgt_test'));
    putenv('BGT_DB_USER=' . (getenv('BGT_TEST_MYSQL_USER') ?: 'root'));
    putenv('BGT_DB_PASS=' . (getenv('BGT_TEST_MYSQL_PASS') ?: ''));
} else {
    putenv('BGT_DB_DRIVER=sqlite');
    putenv('BGT_DB_PATH=' . $tmpDb);
}
putenv('BGT_OUTBOX=' . $tmpOutbox);
putenv('BGT_INBOX=' . $tmpInbox);
putenv('BGT_ATTACHMENTS=' . $tmpQuotes);

require __DIR__ . '/../app/bootstrap.php';

if ($useMysql) {
    db_reset_database(true);
}

function rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    ) as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($dir);
}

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
db_insert_ignore('rfq_presets', ['kind' => 'title', 'value' => 'Hose quote']);
db_insert_ignore('rfq_presets', ['kind' => 'category', 'value' => 'Marine Equipment']);
$presetCount = (int) $pdo->query("SELECT COUNT(*) FROM rfq_presets WHERE value IN ('Hose quote', 'Marine Equipment')")->fetchColumn();
check('RFQ custom titles and categories can be saved as reusable presets', $presetCount === 2);
check('db_insert_ignore skips a duplicate preset', db_insert_ignore('rfq_presets', ['kind' => 'title', 'value' => 'Hose quote']) === false);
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

section('Reply capture & quote analysis');

$alpha = find_vendor('V-7001');
$beta = find_vendor('V-7002');
$pdo->prepare('INSERT INTO rfqs (title, category, body, due_date) VALUES (?, ?, ?, ?)')
    ->execute(['Quote test RFQ', 'Marine Equipment', '<p>Test quote</p>', '2027-02-01']);
$quoteRfqId = (int) $pdo->lastInsertId();
$addRecipient = $pdo->prepare('INSERT INTO rfq_vendors (rfq_id, vendor_id, email) VALUES (?, ?, ?)');
$addRecipient->execute([$quoteRfqId, (int) $alpha['id'], $alpha['email']]);
$alphaRvId = (int) $pdo->lastInsertId();
$addRecipient->execute([$quoteRfqId, (int) $beta['id'], $beta['email']]);
$betaRvId = (int) $pdo->lastInsertId();
$sendTally = rfq_send_all($quoteRfqId);
check('test RFQ invitations sent', $sendTally['sent'] === 2 && $sendTally['failed'] === 0, json_encode($sendTally));

$oldSent = date('Y-m-d H:i:s', strtotime('-2 days'));
$pdo->prepare('UPDATE rfq_vendors SET sent_at = ? WHERE rfq_id = ?')->execute([$oldSent, $quoteRfqId]);
$rvStmt = $pdo->prepare('SELECT id, sent_at, sent_message_id FROM rfq_vendors WHERE id = ?');
$rvStmt->execute([$alphaRvId]);
$alphaRv = $rvStmt->fetch();
$rvStmt->execute([$betaRvId]);
$betaRv = $rvStmt->fetch();
check('outbound RFQ email stores a Message-ID for threading', !empty($alphaRv['sent_message_id']) && str_starts_with((string) $alphaRv['sent_message_id'], '<rfq-'));
$outboxHasMessageId = false;
foreach (glob($tmpOutbox . '/*/*.eml') ?: [] as $file) {
    if (str_contains((string) file_get_contents($file), 'Message-ID: ' . $alphaRv['sent_message_id'])) {
        $outboxHasMessageId = true;
    }
}
check('outbound .eml carries the same Message-ID header', $outboxHasMessageId);

$sampleEml = (string) file_get_contents(__DIR__ . '/../samples/demo-reply-prime-hydraulics.eml');
$parsedEml = reply_parse_eml($sampleEml);
check('EML parser reads sender and subject', $parsedEml['from_email'] === 'accounts@prime-hydraulics.example' && str_contains($parsedEml['subject'], 'Hydraulic Hose Supply'));
check('EML parser reads Message-ID and In-Reply-To without brackets', $parsedEml['message_id'] === 'demo-prime-2026@supplier.example' && $parsedEml['in_reply_to'] === 'demo-prime-sent@bgt.example');
$parsedQuote = quote_parse_text($parsedEml['body_text'], $parsedEml['received_at']);
check('quote parser reads totals, tax and currency', $parsedQuote['currency'] === 'NGN' && $parsedQuote['subtotal'] === 3100000.0 && $parsedQuote['tax_amount'] === 232500.0 && $parsedQuote['total'] === 3332500.0, json_encode([$parsedQuote['subtotal'], $parsedQuote['tax_amount'], $parsedQuote['total']]));
check('quote parser reads line items', count($parsedQuote['items']) === 4 && $parsedQuote['items'][0]['description'] === 'Hydraulic hose 1/2 inch R2' && $parsedQuote['items'][0]['qty'] === 100.0 && $parsedQuote['items'][0]['unit_price'] === 12500.0, json_encode($parsedQuote['items'][0] ?? []));
check('quote parser reads delivery, payment and validity', $parsedQuote['delivery_days'] === 10 && $parsedQuote['payment_days'] === 30 && $parsedQuote['validity_days'] === 30, json_encode([$parsedQuote['delivery_days'], $parsedQuote['payment_days'], $parsedQuote['validity_days']]));
check('quote parser reads the supplier quote reference', $parsedQuote['quote_ref'] === 'Q-PH-2026-118', (string) $parsedQuote['quote_ref']);
check('quote parser reports confidence and notes', $parsedQuote['confidence'] >= 80 && count($parsedQuote['notes']) > 0, 'confidence=' . $parsedQuote['confidence']);

$csvData = "Description,Qty,Unit,Unit Price,Amount\nHydraulic hose 1/2 inch R2,100,m,12500,1250000\n";
$boundary = 'bgt-test-boundary';
$multipart = "From: Alpha Ltd <a@alpha.example>\r\nTo: purchase.orders@bgt.example\r\nSubject: Quote with attachment\r\nMessage-ID: <attach-test@alpha.example>\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"{$boundary}\"\r\n\r\n"
    . "--{$boundary}\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nPlease see attached quotation.\r\n\r\n"
    . "--{$boundary}\r\nContent-Type: text/csv; name=\"quote.csv\"\r\nContent-Disposition: attachment; filename=\"quote.csv\"\r\nContent-Transfer-Encoding: base64\r\n\r\n"
    . chunk_split(base64_encode($csvData))
    . "--{$boundary}--\r\n";
$parsedMulti = reply_parse_eml($multipart);
check('multipart EML keeps the body and the attachment', str_contains($parsedMulti['body_text'], 'Please see attached') && count($parsedMulti['attachments']) === 1 && $parsedMulti['attachments'][0]['name'] === 'quote.csv');

$providers = mailbox_providers();
check('mailbox presets cover Gmail and Outlook', $providers['gmail']['host'] === 'imap.gmail.com' && $providers['gmail']['port'] === 993 && $providers['outlook']['host'] === 'outlook.office365.com');

setting_set('mailbox_driver', 'dropfolder');
if (!is_dir($tmpInbox)) {
    mkdir($tmpInbox, 0775, true);
}
$alphaBody = "Dear Procurement Team,\n\nPlease find our quotation below.\n\nQuote Ref: ALPHA-2026-01\n\nDescription | Qty | Unit | Unit Price | Amount\nHydraulic hose 1/2 inch R2 | 100 | m | 12,500.00 | 1,250,000.00\nHydraulic hose 3/4 inch R2 | 80 | m | 15,000.00 | 1,200,000.00\nHydraulic fittings 1/2 inch | 200 | pcs | 2,500.00 | 500,000.00\nHydraulic crimping service | 1 | lot | 150,000.00 | 150,000.00\n\nSubtotal: NGN 3,100,000.00\nVAT (7.5%): NGN 232,500.00\nTotal including VAT: NGN 3,332,500.00\n\nDelivery: 10 working days\nPayment terms: 30 days from invoice\nValidity: 30 days\n";
$alphaReceivedTs = strtotime((string) $alphaRv['sent_at']) + 6 * 3600;
$alphaEml = "From: \"Alpha Ltd Sales\" <{$alpha['email']}>\r\nTo: \"BGT Procurement\" <purchase.orders@bgt.example>\r\nSubject: Re: Request for Quote: Quote test RFQ (RFQ #{$quoteRfqId})\r\nDate: " . date('r', $alphaReceivedTs) . "\r\nMessage-ID: <alpha-reply-test@alpha.example>\r\nIn-Reply-To: {$alphaRv['sent_message_id']}\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n" . str_replace("\n", "\r\n", $alphaBody);
file_put_contents($tmpInbox . '/alpha-reply.eml', $alphaEml);
$check1 = mailbox_check(1);
check('drop-folder mailbox check captures and matches a reply', $check1['ok'] && $check1['scanned'] === 1 && $check1['new'] === 1 && $check1['matched'] === 1, json_encode($check1));
check('processed .eml moves out of the inbox', !is_file($tmpInbox . '/alpha-reply.eml') && count(glob($tmpInbox . '/processed/*alpha-reply.eml') ?: []) === 1);

$alphaReply = reply_find_by_message_id('alpha-reply-test@alpha.example');
check('reply is matched to the right RFQ and vendor', $alphaReply !== null && (int) $alphaReply['rfq_id'] === $quoteRfqId && (int) $alphaReply['vendor_id'] === (int) $alpha['id'] && $alphaReply['matched_by'] === 'in-reply-to', json_encode($alphaReply));
$alphaQuote = quote_find_for_vendor($quoteRfqId, (int) $alpha['id']);
check('matched reply drafts a quote for human review', $alphaQuote !== null && $alphaQuote['status'] === 'draft' && (float) $alphaQuote['total'] === 3332500.0 && count(quote_items((int) $alphaQuote['id'])) === 4, json_encode($alphaQuote));
check('draft quote is not yet counted as confirmed', rfq_reply_stats($quoteRfqId)['confirmed'] === 0 && rfq_reply_stats($quoteRfqId)['quotes'] === 1 && rfq_reply_stats($quoteRfqId)['replied'] === 1);

file_put_contents($tmpInbox . '/alpha-reply-again.eml', $alphaEml);
$checkDup = mailbox_check(1);
check('duplicate Message-ID is skipped on the next mailbox check', $checkDup['scanned'] === 1 && $checkDup['new'] === 0 && $checkDup['duplicates'] === 1, json_encode($checkDup));

$confirmAlpha = quote_save($quoteRfqId, (int) $alpha['id'], [
    'financial_rating' => '4',
    'financial_notes' => 'Bank reference confirmed.',
    'notes' => 'Includes delivery.',
], 1, true);
$alphaQuote = quote_find_for_vendor($quoteRfqId, (int) $alpha['id']);
check('human confirmation confirms the quote and keeps the rating', !empty($confirmAlpha['ok']) && $alphaQuote['status'] === 'confirmed' && (int) $alphaQuote['financial_rating'] === 4, json_encode($confirmAlpha));

$attachResult = reply_ingest_message(array_merge($parsedMulti, [
    'in_reply_to' => $alphaRv['sent_message_id'],
    'received_at' => date('Y-m-d H:i:s', $alphaReceivedTs + 3600),
]), 'upload', null, 1);
$attachReplyId = (int) ($attachResult['reply_id'] ?? 0);
$attachRows = $attachReplyId ? reply_attachments($attachReplyId) : [];
check('attachment is stored and its CSV text extracted', count($attachRows) === 1 && $attachRows[0]['file_name'] === 'quote.csv' && str_contains((string) $attachRows[0]['extracted_text'], 'Hydraulic hose 1/2 inch R2') && $attachRows[0]['text_source'] === 'csv', json_encode($attachRows[0] ?? []));
$keptQuote = quote_find_for_vendor($quoteRfqId, (int) $alpha['id']);
check('a later reply never overwrites a confirmed quote', $keptQuote !== null && $keptQuote['status'] === 'confirmed' && (float) $keptQuote['total'] === 3332500.0);

$reopen = quote_reopen((int) $alphaQuote['id'], 1);
check('confirmed quote can be reopened for review', !empty($reopen['ok']) && quote_find((int) $alphaQuote['id'])['status'] === 'draft');
quote_save($quoteRfqId, (int) $alpha['id'], ['financial_rating' => '4'], 1, true);

$betaBody = "Dear Procurement Team,\n\nOur quotation is below.\n\nQuote Ref: BETA-2026-07\n\nDescription | Qty | Unit | Unit Price | Amount\nHydraulic hose 1/2 inch R2 | 100 | m | 11,500.00 | 1,150,000.00\nHydraulic hose 3/4 inch R2 | 80 | m | 13,500.00 | 1,080,000.00\nHydraulic fittings 1/2 inch | 200 | pcs | 2,350.00 | 470,000.00\nHydraulic crimping service | 1 | lot | 300,000.00 | 300,000.00\n\nSubtotal: NGN 3,000,000.00\nVAT (7.5%): NGN 225,000.00\nTotal including VAT: NGN 3,225,000.00\n\nDelivery: 20 working days\nPayment terms: Advance payment\nValidity: 14 days\n";
$betaReceivedTs = strtotime((string) $betaRv['sent_at']) + 12 * 3600;
$betaResult = reply_ingest_message([
    'message_id' => 'beta-reply-test@beta.example',
    'in_reply_to' => $betaRv['sent_message_id'],
    'from_email' => $beta['email'],
    'from_name' => 'Beta Ltd Sales',
    'subject' => 'Re: Request for Quote: Quote test RFQ (RFQ #' . $quoteRfqId . ')',
    'body_text' => $betaBody,
    'received_at' => date('Y-m-d H:i:s', $betaReceivedTs),
    'attachments' => [],
], 'manual', null, 1);
check('second reply is matched by thread header', !empty($betaResult['ok']) && !empty($betaResult['matched']) && (int) ($betaResult['rfq_id'] ?? 0) === $quoteRfqId, json_encode($betaResult));
$betaQuote = quote_find_for_vendor($quoteRfqId, (int) $beta['id']);
check('second reply drafts its own quote', $betaQuote !== null && $betaQuote['status'] === 'draft' && (float) $betaQuote['total'] === 3225000.0, json_encode($betaQuote));
quote_save($quoteRfqId, (int) $beta['id'], ['financial_rating' => '5', 'financial_notes' => 'Strong balance sheet.'], 1, true);

$analysis = rfq_analysis($quoteRfqId);
$summary = $analysis['summary'];
check('analysis counts replies and confirmed quotes', $summary['total'] === 2 && $summary['sent'] === 2 && $summary['replied'] === 2 && $summary['confirmed'] === 2 && $summary['awaiting_reply'] === 0, json_encode($summary));
$alphaRow = $analysis['vendors_by_id'][(int) $alpha['id']] ?? null;
$betaRow = $analysis['vendors_by_id'][(int) $beta['id']] ?? null;
check('lowest price and best evaluated score are shown separately', $summary['lowest_vendor_id'] === (int) $beta['id'] && $summary['best_vendor_id'] === (int) $alpha['id'], json_encode([$summary['lowest_vendor_id'], $summary['best_vendor_id']]));
check('evaluated ranking puts the best score first', $alphaRow !== null && $betaRow !== null && $alphaRow['rank'] === 1 && $betaRow['rank'] === 2 && $alphaRow['weighted'] > $betaRow['weighted'], json_encode([$alphaRow['weighted'] ?? null, $betaRow['weighted'] ?? null]));
check('price score is relative to the lowest total', $betaRow !== null && $betaRow['scores']['price'] === 100.0 && $alphaRow !== null && $alphaRow['scores']['price'] < 100.0, json_encode([$alphaRow['scores']['price'] ?? null, $betaRow['scores']['price'] ?? null]));
check('delivery, response, payment and financial scores are applied', $alphaRow !== null && $alphaRow['scores']['delivery'] === 100.0 && $alphaRow['scores']['response'] === 100.0 && $alphaRow['scores']['payment'] === 100.0 && $alphaRow['scores']['financial'] === 80.0 && $betaRow !== null && $betaRow['scores']['financial'] === 100.0 && $betaRow['scores']['payment'] === 0.0, json_encode([$alphaRow['scores'] ?? null, $betaRow['scores'] ?? null]));
check('lowest-price flag sits on the cheapest quote', $betaRow !== null && in_array('Lowest price', $betaRow['flags'], true) && $alphaRow !== null && !in_array('Lowest price', $alphaRow['flags'], true));
check('line-item matrix groups matching descriptions', count($analysis['item_matrix']['items']) === 4 && count($analysis['item_matrix']['cells'][(int) $alpha['id']] ?? []) === 4);

$pdo->prepare('UPDATE rfq_quotes SET currency = ? WHERE rfq_id = ? AND vendor_id = ?')->execute(['USD', $quoteRfqId, (int) $beta['id']]);
$mixed = rfq_analysis($quoteRfqId);
check('mixed currencies are flagged and lowest price is withheld', !empty($mixed['summary']['mixed_currency']) && $mixed['summary']['lowest_vendor_id'] === null && in_array('USD', $mixed['summary']['currencies'], true), json_encode($mixed['summary']));
$pdo->prepare('UPDATE rfq_quotes SET currency = ? WHERE rfq_id = ? AND vendor_id = ?')->execute(['NGN', $quoteRfqId, (int) $beta['id']]);

$badSign = decision_recommend($quoteRfqId, [
    'recommended_vendor_id' => (int) $alpha['id'],
    'recommended_by_name' => 'Ada Buyer',
    'recommended_by_title' => 'Procurement Officer',
    'recommendation_signature' => 'Someone Else',
], 1);
check('recommendation rejects a mismatched typed signature', empty($badSign['ok']), json_encode($badSign));

$recommend = decision_recommend($quoteRfqId, [
    'recommended_vendor_id' => (int) $alpha['id'],
    'recommendation_note' => 'Best evaluated score; delivery fits schedule.',
    'recommended_by_name' => 'Ada Buyer',
    'recommended_by_title' => 'Procurement Officer',
    'recommendation_signature' => '  ada   buyer ',
], 1);
$decision = decision_get($quoteRfqId);
check('recommendation is saved with typed signature', !empty($recommend['ok']) && $decision !== null && $decision['status'] === 'recommended' && (int) $decision['recommended_vendor_id'] === (int) $alpha['id'], json_encode($recommend));

$samePerson = decision_approve($quoteRfqId, [
    'approval_decision' => 'approved',
    'approver_name' => 'Ada Buyer',
    'approver_title' => 'Head of Procurement',
    'approval_signature' => 'Ada Buyer',
], 2);
check('approver must be a different person from the recommender', empty($samePerson['ok']) && str_contains((string) $samePerson['detail'], 'different person'), json_encode($samePerson));

$badApprove = decision_approve($quoteRfqId, [
    'approval_decision' => 'approved',
    'approver_name' => 'Tunde Head',
    'approver_title' => 'Head of Procurement',
    'approval_signature' => 'Tunde H',
], 2);
check('approval rejects a mismatched typed signature', empty($badApprove['ok']), json_encode($badApprove));

$posBefore = (int) $pdo->query('SELECT COUNT(*) FROM pos')->fetchColumn();
$approve = decision_approve($quoteRfqId, [
    'approval_decision' => 'approved',
    'approver_name' => 'Tunde Head',
    'approver_title' => 'Head of Procurement',
    'approval_note' => 'Approved subject to normal PO process.',
    'approval_signature' => 'tunde head',
], 2);
$decision = decision_get($quoteRfqId);
$posAfter = (int) $pdo->query('SELECT COUNT(*) FROM pos')->fetchColumn();
check('approval is recorded with a different signer', !empty($approve['ok']) && $decision !== null && $decision['status'] === 'approved' && $decision['approval_decision'] === 'approved' && $decision['approver_name'] === 'Tunde Head', json_encode($approve));
check('approval never creates a purchase order automatically', $posBefore === $posAfter);

$revise = decision_recommend($quoteRfqId, [
    'recommended_vendor_id' => (int) $beta['id'],
    'recommended_by_name' => 'Ada Buyer',
    'recommended_by_title' => 'Procurement Officer',
    'recommendation_signature' => 'Ada Buyer',
], 1);
$decision = decision_get($quoteRfqId);
check('revising the recommendation clears the earlier approval', !empty($revise['ok']) && $decision !== null && $decision['status'] === 'recommended' && $decision['approval_decision'] === null && (int) $decision['recommended_vendor_id'] === (int) $beta['id'], json_encode($decision));

$decline = decision_approve($quoteRfqId, [
    'approval_decision' => 'declined',
    'approver_name' => 'Tunde Head',
    'approver_title' => 'Head of Procurement',
    'approval_note' => 'Need to confirm stock availability first.',
    'approval_signature' => 'Tunde Head',
], 2);
$decision = decision_get($quoteRfqId);
check('approver can decline a recommendation', !empty($decline['ok']) && $decision !== null && $decision['status'] === 'declined' && $decision['approval_decision'] === 'declined', json_encode($decline));

$activity = rfq_activity($quoteRfqId, 50);
$actions = array_column($activity, 'action');
check('activity log records capture, confirmation and sign-off', in_array('reply_captured', $actions, true) && in_array('quote_confirmed', $actions, true) && in_array('recommendation_saved', $actions, true) && in_array('decision_declined', $actions, true), implode(',', array_unique($actions)));

$tmpXlsx = sys_get_temp_dir() . '/bgt-analysis-' . bin2hex(random_bytes(4)) . '.xlsx';
$exported = analysis_export_write($quoteRfqId, $tmpXlsx);
check('Excel export writes a workbook', $exported && is_file($tmpXlsx) && filesize($tmpXlsx) > 1000, 'size=' . (is_file($tmpXlsx) ? filesize($tmpXlsx) : 0));
$sheets = xlsx_read_rows($tmpXlsx);
$sheetNames = array_column($sheets, 'name');
check('Excel export has the expected sheets', $sheetNames === ['Summary', 'Item Comparison', 'Line Items', 'Replies', 'Activity Log'], implode(',', $sheetNames));
$summaryRows = $sheets[0]['rows'] ?? [];
$summaryFlat = implode("\n", array_map(static fn(array $r): string => implode(' | ', $r), $summaryRows));
check('Excel summary includes vendors, scores and decision', str_contains($summaryFlat, 'Alpha Ltd') && str_contains($summaryFlat, 'Beta Ltd') && str_contains($summaryFlat, 'DECLINED') && str_contains($summaryFlat, 'Tunde Head'), substr($summaryFlat, 0, 200));
$lineRows = $sheets[2]['rows'] ?? [];
check('Excel line items include both vendors', count($lineRows) === 9, 'rows=' . count($lineRows));
check('Excel export filename is descriptive', str_contains(analysis_export_filename($quoteRfqId), 'price-analysis-rfq-' . $quoteRfqId));
$zip = new PharData($tmpXlsx);
$sheetXml = isset($zip['xl/worksheets/sheet1.xml']) ? (string) $zip['xl/worksheets/sheet1.xml']->getContent() : '';
check('Excel export never writes formulas from supplier text', $sheetXml !== '' && !str_contains($sheetXml, '<f>') && str_contains($sheetXml, 'inlineStr'));
@unlink($tmpXlsx);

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
gc_collect_cycles();
foreach ([$tmpDb, $tmpDb . '-wal', $tmpDb . '-shm'] as $file) {
    if (is_file($file)) {
        @unlink($file);
    }
}
rrmdir($tmpInbox);
rrmdir($tmpQuotes);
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
