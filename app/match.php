<?php
declare(strict_types=1);

/**
 * The business core. One delivery function, used by every path:
 * first run, retry, resend. No second copy of the logic anywhere.
 */

/* ------------------------------------------------------------
 * Reading a PO
 * ---------------------------------------------------------- */

function extract_fields(string $text): array
{
    $poPattern = (string) setting('po_pattern', '');
    $vendorPattern = (string) setting('vendor_pattern', '');

    $poNos = [];
    $codes = [];

    if ($poPattern !== '' && @preg_match_all($poPattern, $text, $m)) {
        foreach ($m[1] as $raw) {
            $poNos[] = normalise_code($raw);
        }
    }

    /* The label can end the line ("P.O. #"), with the number below it.
       Only a number-like value is accepted, so prose is never picked up. */
    if (@preg_match_all(
        '/\b(?:PO|P\.O\.|PURCHASE\s*ORDER)\s*(?:NO\.?|NUMBER|#)\s*[:\-]?\s*\R+\s*(\d{2,12}|[A-Z]{1,4}[-\/]\d{2,12})\b/i',
        $text,
        $m
    )) {
        foreach ($m[1] as $raw) {
            $poNos[] = normalise_code($raw);
        }
    }

    if ($vendorPattern !== '' && @preg_match_all($vendorPattern, $text, $m)) {
        foreach ($m[1] as $raw) {
            $codes[] = normalise_code($raw);
        }
    }

    return [
        'po_nos'       => array_values(array_unique(array_filter($poNos))),
        'vendor_codes' => array_values(array_unique(array_filter($codes))),
    ];
}

/**
 * Split a filename into candidate codes: "PO-2026-0417 BGT-V0012.pdf"
 * yields PO-2026-0417, BGT-V0012, PO, 2026, 0417...
 */
function tokens_from_filename(string $name): array
{
    $base = pathinfo($name, PATHINFO_FILENAME);
    $tokens = preg_split('/[^A-Za-z0-9]+/', $base) ?: [];

    $out = [];
    $clean = [];
    foreach ($tokens as $token) {
        $token = normalise_code($token);
        if ($token !== '') {
            $clean[] = $token;
        }
        if (strlen($token) >= 3) {
            $out[] = $token;
        }
    }

    /* Joined neighbours too: BGT + V0012 → BGT-V0012 */
    for ($i = 1; $i < count($clean); $i++) {
        $pair = $clean[$i - 1] . '-' . $clean[$i];
        if (strlen($pair) >= 5) {
            $out[] = $pair;
        }
        if ($i > 1) {
            $triple = $clean[$i - 2] . '-' . $clean[$i - 1] . '-' . $clean[$i];
            if (strlen($triple) >= 7) {
                $out[] = $triple;
            }
        }
    }

    /* Also keep the whole name with separators normalised to dashes. */
    $whole = normalise_code(preg_replace('/[^A-Za-z0-9]+/', '-', $base) ?? $base);
    if ($whole !== '') {
        array_unshift($out, $whole);
    }

    return array_values(array_unique($out));
}

/**
 * First candidate that exists in the vendor master, preferring the ones
 * given earlier in the list. Returns [vendor|null, code|null].
 */
function resolve_vendor(array $codes): array
{
    foreach ($codes as $code) {
        $vendor = find_vendor($code);
        if ($vendor !== null) {
            return [$vendor, $code];
        }
    }

    return [null, $codes[0] ?? null];
}

/**
 * Vendor names that might be on a PO: what follows VENDOR:/SUPPLIER:,
 * plus any line that looks like a registered company name.
 */
function extract_vendor_names(string $text): array
{
    $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
    $names = [];

    foreach ($lines as $i => $line) {
        if (!preg_match('/\b(?:VENDOR|SUPPLIER|SELLER)\b\s*(?:NAME)?\s*[:\-]?\s*(.*)$/i', $line, $m)) {
            continue;
        }

        $inline = trim($m[1]);
        if ($inline !== '') {
            $names[] = $inline;
        }

        for ($j = $i + 1, $n = 0; $j < count($lines) && $n < 6; $j++, $n++) {
            $next = trim($lines[$j]);
            if ($next === '') {
                continue;
            }
            if (preg_match('/^(ATTN|ATTENTION|ADDRESS|TEL|PHONE|EMAIL|DELIVERED|REQUESTED|PROJECT|DATE)\b/i', $next)) {
                continue;
            }
            $names[] = $next;
            if (preg_match('/\b(LTD|LIMITED|PLC|NIG|SERVICES|ENTERPRISE|VENTURES?|COMPANY|INC)\b/i', $next)) {
                break;
            }
        }
    }

    /* Company-looking lines anywhere in the document. */
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line !== '' && strlen($line) <= 90
            && preg_match('/\b(LTD|LIMITED|PLC|ENTERPRISE|VENTURES?)\b/i', $line)) {
            $names[] = $line;
        }
    }

    $names = array_map('trim', $names);
    return array_values(array_unique(array_filter($names, static fn($n) => strlen($n) >= 4)));
}

function normalise_name(string $name): string
{
    $name = strtoupper($name);
    $name = preg_replace('/[^A-Z0-9]+/', ' ', $name) ?? $name;
    return trim($name);
}

/**
 * The comparison key for a company name: normalised, with legal suffixes
 * removed so "Ltd", "Limited" and "NIG" do not prevent a match.
 */
function name_key(string $name): string
{
    $key = normalise_name($name);
    $key = preg_replace('/\b(LIMITED|LTD|PLC|INC|LLC|NIG)\b/', ' ', $key) ?? $key;
    return trim(preg_replace('/\s+/', ' ', $key) ?? $key);
}

/**
 * Find a vendor by name. Exact key wins; otherwise the best containment
 * match (highest overlap) above a minimum score, so a long OCR line that
 * contains several names picks the one it is mostly made of.
 */
function find_vendor_by_name(string $name): ?array
{
    $needle = name_key($name);
    if (strlen($needle) < 6) {
        return null;
    }

    $best = null;
    $bestScore = 0.0;

    foreach (getDB()->query('SELECT * FROM vendors') as $vendor) {
        $hay = name_key((string) $vendor['name']);
        if ($hay === '') {
            continue;
        }
        if ($hay === $needle) {
            return $vendor;
        }
        if (str_contains($hay, $needle) || str_contains($needle, $hay)) {
            $score = min(strlen($hay), strlen($needle)) / max(strlen($hay), strlen($needle));
            if ($score > $bestScore) {
                $best = $vendor;
                $bestScore = $score;
            }
        }
    }

    return $bestScore >= 0.3 ? $best : null;
}

/**
 * Resolve a vendor from any mix of codes and names.
 * Returns [vendor|null, identifier|null, how] with how = code|name|null.
 */
function resolve_vendor_any(array $codes, array $names): array
{
    foreach ($codes as $code) {
        $vendor = find_vendor($code);
        if ($vendor !== null) {
            return [$vendor, $code, 'code'];
        }
    }

    foreach ($names as $name) {
        $vendor = find_vendor_by_name($name);
        if ($vendor !== null) {
            return [$vendor, $name, 'name'];
        }
    }

    return [null, $codes[0] ?? ($names[0] ?? null), null];
}

/**
 * Pull the readable details out of a PO's text, so the UI can show a
 * table instead of a wall of text. Everything is best effort: a field
 * that is not found is simply left out.
 */
function parse_po_details(string $text): array
{
    $fields = [];
    $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];

    $put = static function (string $label, ?string $value) use (&$fields): void {
        $value = trim((string) $value);
        if ($value !== '') {
            $fields[$label] = $value;
        }
    };

    $found = extract_fields($text);
    $put('PO number', $found['po_nos'][0] ?? null);
    $put('Vendor code', $found['vendor_codes'][0] ?? null);

    $patterns = [
        'Date'          => '/\b(?:DATE|DATED)\s*[:\-]?\s*([0-9]{1,4}[\/.\-][0-9]{1,2}[\/.\-][0-9]{1,4})/i',
        'PR number'     => '/\bPR\s*(?:NO\.?|NUMBER|#)\s*[:\-]?\s*([A-Z0-9\-\/]{3,24})/i',
        'Requisition #' => '/\bREQUISITION\s*#?\s*[:\-]?\s*([A-Z0-9\-\/]{3,24})/i',
        'Delivery date' => '/\bDELIVERY\s*DATE\s*[:\-]?\s*([0-9]{1,4}[\/.\-][0-9]{1,2}[\/.\-][0-9]{1,4})/i',
        'Validity'      => '/\bVALIDITY(?:\s*PERIOD)?\s*[:\-]?\s*([0-9]{1,4}[\/.\-][0-9]{1,2}[\/.\-][0-9]{1,4})/i',
        'Project'       => '/\bPROJECT\s*[:\-]\s*(.+)/i',
        'Vendor name'   => '/\b(?:VENDOR|SUPPLIER)\s*NAME\s*[:\-]\s*(.+)/i',
        'Currency'      => '/\bCURRENCY\s*[:\-]?\s*([A-Z]{3})\b/i',
        'Buyer ref'     => '/\b(?:BUYER|REQUISITION)\s*(?:REF|NO\.?)\s*[:\-]?\s*([A-Z0-9\-\/]{3,24})/i',
        'Payment terms' => '/\bPAYMENT\s*TERMS\s*[:\-]\s*(.+)/i',
        'Delivery'      => '/\bDELIVERY\s*[:\-]\s*(.+)/i',
        'Subtotal'      => '/\bSUBTOTAL\s*[:\-]?\s*(?:[A-Z]{3}\s*)?([\d,]+\.\d{2})/i',
        'VAT / tax'     => '/\b(?:VAT|TAX)\s*(?:[\d.]+%)?\s*[:\-]?\s*(?:[A-Z]{3}\s*)?([\d,]+\.\d{2})/i',
        'Total'         => '/\bTOTAL\s*[:\-]?\s*(?:[A-Z]{3}\s*)?([\d,]+\.\d{2})/i',
    ];

    foreach ($patterns as $label => $pattern) {
        if (preg_match($pattern, $text, $m)) {
            $put($label, $m[1]);
        }
    }

    if (preg_match('/\bGRAND\s*TOTAL\s*[:\-]?\s*(?:[A-Z]{3}\s*)?([\d,]+\.\d{2})/i', $text, $m)) {
        $put('Grand total', $m[1]);
    }

    if (preg_match('/TOTAL\s*AMOUNT\s*\(?\s*in\s*words\s*\)?\s*[:\-]?\s*\R+\s*(.+)/i', $text, $m)) {
        $put('Amount in words', $m[1]);
    }

    /* The vendor block is usually "VENDOR:" and the company name below. */
    if (!isset($fields['Vendor name'])) {
        foreach (extract_vendor_names($text) as $name) {
            if (preg_match('/\b(LTD|LIMITED|PLC|ENTERPRISE|VENTURES?)\b/i', $name)) {
                $put('Vendor name', $name);
                break;
            }
        }
    }

    if (!isset($fields['Currency']) && preg_match('/\b(NGN|USD|EUR|GBP|ZAR|KES)\b/', $text, $m)) {
        $put('Currency', $m[1]);
    }

    $items = [];
    foreach ($lines as $line) {
        if (preg_match(
            '/^\s*(\d{1,3})\s+(.{3,40}?)\s{2,}(\d{1,6})\s*(?:ea|pcs|pc|lot|set|kg|m|box)?\s+([\d,]+\.\d{2})\s+([\d,]+\.\d{2})\s*$/i',
            $line,
            $m
        )) {
            $items[] = [
                'no'          => $m[1],
                'description' => trim($m[2]),
                'qty'         => $m[3],
                'unit_price'  => $m[4],
                'amount'      => $m[5],
            ];
        } elseif (preg_match(
            '/^\s*(\d{1,3})\s+(.{3,200}?)\s{2,}(\d{1,6})\s+[a-z\/]{1,12}\s+(?:[A-Z]{3}\s*)?([\d,]+\.\d{2})\s+(?:[A-Z]{3}\s*)?([\d,]+\.\d{2})\s*$/i',
            $line,
            $m
        )) {
            $items[] = [
                'no'          => $m[1],
                'description' => trim($m[2]),
                'qty'         => $m[3],
                'unit_price'  => $m[4],
                'amount'      => $m[5],
            ];
        }
    }

    return ['fields' => $fields, 'items' => $items];
}

function normalise_code(string $value): string
{
    return strtoupper(trim($value, " \t\n\r\0\x0B:;.,#"));
}

/**
 * Spreadsheet email cells often hold several addresses ("a@x.com, b@y.com")
 * or stray spaces. Return the first address that is actually valid.
 */
function first_valid_email(string $raw): string
{
    foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $candidate) {
        if (filter_var($candidate, FILTER_VALIDATE_EMAIL)) {
            return $candidate;
        }
    }

    return '';
}

/**
 * Exact name match only (same name_key). Used by the CSV import so a
 * regenerated file updates vendors instead of duplicating them, even when
 * the generated codes shifted.
 */
function find_vendor_by_exact_name(string $name): ?array
{
    $key = name_key($name);
    if ($key === '') {
        return null;
    }

    foreach (getDB()->query('SELECT * FROM vendors') as $vendor) {
        if (name_key((string) $vendor['name']) === $key) {
            return $vendor;
        }
    }

    return null;
}

/**
 * Split a stored category value ("A;B") into a clean list.
 */
function category_list(?string $value): array
{
    $out = [];
    foreach (explode(';', (string) $value) as $part) {
        $part = trim(preg_replace('/\s+/', ' ', $part) ?? $part);
        if ($part !== '' && !in_array($part, $out, true)) {
            $out[] = $part;
        }
    }
    return $out;
}

/**
 * Join category values into one deduplicated "A;B" string. A vendor can
 * be listed under several headings in the spreadsheet; it keeps them all.
 */
function merge_categories(?string ...$values): string
{
    $all = [];
    foreach ($values as $value) {
        foreach (category_list($value) as $category) {
            if (!in_array($category, $all, true)) {
                $all[] = $category;
            }
        }
    }
    return implode(';', $all);
}

/**
 * Import vendors from CSV rows (or the xlsx reader's rows):
 * code, name, email, category. Existing vendors are updated (by exact
 * name, then by code); a vendor is never dropped because its email is
 * messy. Returns [added, updated, skipped, no_email].
 */
function import_vendor_rows(array $rows): array
{
    $pdo = getDB();
    [$added, $updated, $skipped, $noEmail] = [0, 0, 0, 0];

    foreach ($rows as $row) {
        $code = normalise_code((string) ($row['code'] ?? ''));
        $name = trim((string) ($row['name'] ?? ''));
        $rawEmail = trim((string) ($row['email'] ?? ''));
        $email = first_valid_email($rawEmail);
        $category = trim((string) ($row['category'] ?? ''));

        if ($code === '' && $name === '') {
            $skipped++;
            continue;
        }
        if ($rawEmail !== '' && $email === '') {
            $noEmail++;
        }

        $existing = $name !== '' ? find_vendor_by_exact_name($name) : null;
        if ($existing === null && $code !== '') {
            $existing = find_vendor($code);
        }

        if ($existing) {
            $pdo->prepare('UPDATE vendors SET name = ?, email = ?, category = ? WHERE id = ?')
                ->execute([
                    $name ?: $existing['name'],
                    $email !== '' ? $email : $existing['email'],
                    merge_categories($existing['category'], $category),
                    $existing['id'],
                ]);
            $updated++;
        } else {
            $pdo->prepare('INSERT INTO vendors (code, name, email, category) VALUES (?, ?, ?, ?)')
                ->execute([free_vendor_code($code), $name ?: $code, $email, merge_categories($category) ?: null]);
            $added++;
        }
    }

    return [$added, $updated, $skipped, $noEmail];
}

/** A vendor code that is not taken yet: the wanted one, or the next V- number. */function free_vendor_code(string $wanted): string
{
    if ($wanted !== '' && find_vendor($wanted) === null) {
        return $wanted;
    }

    $max = 0;
    foreach (getDB()->query("SELECT code FROM vendors WHERE code LIKE 'V-%'") as $row) {
        $max = max($max, (int) substr((string) $row['code'], 2));
    }

    return sprintf('V-%04d', $max + 1);
}

/**
 * Import vendors from a CSV file with code,name,email[,category] columns.
 * Returns [added, updated, skipped, no_email].
 */
function import_vendors_csv(string $file): array
{
    $fh = @fopen($file, 'r');
    if ($fh === false) {
        return [0, 0, 0, 0];
    }

    $head = fgetcsv($fh) ?: [];
    $head = array_map(static fn($c) => strtolower(trim((string) $c)), $head);
    $ix = array_flip($head);

    $rows = [];
    while (($row = fgetcsv($fh)) !== false) {
        $rows[] = [
            'code'     => (string) ($row[$ix['code'] ?? -1] ?? ''),
            'name'     => (string) ($row[$ix['name'] ?? -1] ?? ''),
            'email'    => (string) ($row[$ix['email'] ?? -1] ?? ''),
            'category' => (string) ($row[$ix['category'] ?? -1] ?? ''),
        ];
    }
    fclose($fh);

    return import_vendor_rows($rows);
}

function find_vendor(?string $code): ?array
{
    if ($code === null || $code === '') {
        return null;
    }
    $stmt = getDB()->prepare('SELECT * FROM vendors WHERE UPPER(code) = ? LIMIT 1');
    $stmt->execute([normalise_code($code)]);
    return $stmt->fetch() ?: null;
}

function find_vendor_by_id(int $id): ?array
{
    $stmt = getDB()->prepare('SELECT * FROM vendors WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

/* ------------------------------------------------------------
 * The one delivery function
 * ---------------------------------------------------------- */

function deliver(int $poId, bool $force = false): array
{
    $pdo = getDB();

    $stmt = $pdo->prepare(
        'SELECT p.*, v.code AS v_code, v.name AS v_name, v.email AS v_email, v.is_active AS v_active
           FROM pos p
      LEFT JOIN vendors v ON v.id = p.vendor_id
          WHERE p.id = ?'
    );
    $stmt->execute([$poId]);
    $po = $stmt->fetch();

    if (!$po) {
        return ['ok' => false, 'status' => 'missing', 'detail' => 'PO not found'];
    }
    if ($po['status'] === 'sent' && !$force) {
        return ['ok' => true, 'status' => 'sent', 'detail' => 'Already delivered'];
    }
    if (!$po['vendor_id']) {
        return record_outcome($po, 'unmatched', 'No vendor matched to this PO');
    }
    if (!filter_var((string) $po['v_email'], FILTER_VALIDATE_EMAIL)) {
        return record_outcome($po, 'failed', 'Vendor email is not valid: ' . $po['v_email']);
    }
    if ((int) $po['v_active'] !== 1) {
        return record_outcome($po, 'failed', 'Vendor is inactive: ' . $po['v_code']);
    }
    if (!is_file(BGT_ROOT . '/storage/pos/' . $po['file_path']) && !is_file($po['file_path'])) {
        return record_outcome($po, 'failed', 'Source PDF is missing');
    }

    $path = is_file($po['file_path']) ? $po['file_path'] : BGT_ROOT . '/storage/pos/' . $po['file_path'];

    $pdo->prepare('UPDATE pos SET status = ?, attempts = attempts + 1 WHERE id = ?')
        ->execute(['sending', $poId]);

    $html = po_email_html($po, (string) $po['v_name']);
    $subject = 'Purchase Order ' . ($po['po_no'] ?: ('#' . $poId));

    $result = send_mail(
        (string) $po['v_email'],
        (string) $po['v_name'],
        $subject,
        $html,
        [[
            'name' => ($po['po_no'] ?: 'purchase-order') . '.pdf',
            'path' => $path,
            'mime' => 'application/pdf',
        ]]
    );

    return record_outcome($po, $result['ok'] ? 'sent' : 'failed', $result['detail']);
}

function record_outcome(array $po, string $status, string $detail): array
{
    $pdo = getDB();

    $pdo->prepare(
        'UPDATE pos
            SET status = ?, last_error = ?, sent_at = ?
          WHERE id = ?'
    )->execute([
        $status,
        $status === 'sent' ? null : $detail,
        $status === 'sent' ? date('Y-m-d H:i:s') : null,
        $po['id'],
    ]);

    $pdo->prepare(
        'INSERT INTO deliveries (po_id, vendor_id, email, status, detail) VALUES (?, ?, ?, ?, ?)'
    )->execute([$po['id'], $po['vendor_id'], $po['v_email'] ?? null, $status, $detail]);

    return ['ok' => $status === 'sent', 'status' => $status, 'detail' => $detail];
}

/* ------------------------------------------------------------
 * Batch operations — thin wrappers, never new logic
 * ---------------------------------------------------------- */

function deliver_batch(int $batchId, string $mode = 'pending'): array
{
    $where = $mode === 'failed' ? "status = 'failed'" : "status = 'pending'";

    $stmt = getDB()->prepare("SELECT id FROM pos WHERE batch_id = ? AND $where ORDER BY id");
    $stmt->execute([$batchId]);

    $tally = ['sent' => 0, 'failed' => 0, 'blocked' => 0];

    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $outcome = deliver((int) $id);
        if ($outcome['status'] === 'sent') {
            $tally['sent']++;
        } elseif ($outcome['status'] === 'failed') {
            $tally['failed']++;
        } else {
            $tally['blocked']++;
        }
    }

    return $tally;
}

function batch_stats(int $batchId): array
{
    $stmt = getDB()->prepare('SELECT status, COUNT(*) AS n FROM pos WHERE batch_id = ? GROUP BY status');
    $stmt->execute([$batchId]);

    $stats = ['pending' => 0, 'unmatched' => 0, 'sending' => 0, 'sent' => 0, 'failed' => 0, 'total' => 0];
    foreach ($stmt->fetchAll() as $row) {
        $stats[$row['status']] = (int) $row['n'];
        $stats['total'] += (int) $row['n'];
    }
    return $stats;
}

/* ------------------------------------------------------------
 * Email content
 * ---------------------------------------------------------- */

function po_email_html(array $po, string $vendorName): string
{
    $from = setting('mail_from_name', 'BGT Procurement');
    $poNo = h($po['po_no'] ?: ('#' . $po['id']));

    return "<div style=\"font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#1c2434\">"
        . "<p>Dear " . h($vendorName) . ",</p>"
        . "<p>Please find attached purchase order <strong>" . $poNo . "</strong>.</p>"
        . "<p>This document is addressed to your company only. If you received it in error, "
        . "please delete it and notify us immediately.</p>"
        . "<p>Kind regards,<br>" . h($from) . "</p>"
        . "<hr style=\"border:none;border-top:1px solid #dfe4ee\">"
        . "<p style=\"font-size:11px;color:#69707d\">Reference: " . $poNo
        . " &middot; Automated delivery, do not reply to the sending mailbox.</p>"
        . "</div>";
}

/* ------------------------------------------------------------
 * RFQ: request for quote, one email per vendor
 * ---------------------------------------------------------- */

function rfq_email_html(array $rfq, array $vendor): string
{
    $from = trim((string) setting('mail_from_name', '')) ?: 'BGT Procurement';
    $vendorName = (string) ($vendor['name'] ?? $vendor['v_name'] ?? 'Vendor');
    $due = $rfq['due_date']
        ? '<p><strong>Quotes due by:</strong> ' . h((string) $rfq['due_date']) . '</p>'
        : '';

    return "<div style=\"font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#1c2434\">"
        . '<p>Dear ' . h($vendorName) . ',</p>'
        . '<p>We would like to request a quotation for the following:</p>'
        . '<p><strong>' . h((string) $rfq['title']) . '</strong></p>'
        . ($rfq['body'] ? '<div>' . rfq_clean_body((string) $rfq['body']) . '</div>' : '')
        . $due
        . '<p>Please reply with your best price, delivery time and how long the quote is valid.</p>'
        . '<p>Kind regards,<br>' . h($from) . '</p>'
        . '<p style="font-size:11px;color:#69707d">Reference: RFQ #' . (int) $rfq['id']
        . ' &middot; Automated delivery, do not reply to the sending mailbox.</p>'
        . '</div>';
}

/** Allow only simple formatting from the RFQ rich-text editor. */
function rfq_clean_body(string $body): string
{
    $body = strip_tags($body, '<p><br><strong><b><em><i><u><ul><ol><li>');
    return preg_replace('/<([a-z0-9]+)\b[^>]*>/i', '<$1>', $body) ?? '';
}

/** Send the RFQ to one recipient row. Returns [ok, detail]. */
function rfq_send(int $recipientId): array
{
    $pdo = getDB();

    $stmt = $pdo->prepare(
        'SELECT rv.*, r.title, r.body, r.due_date, r.category,
                v.name AS v_name, v.is_active AS v_active
           FROM rfq_vendors rv
           JOIN rfqs r ON r.id = rv.rfq_id
           JOIN vendors v ON v.id = rv.vendor_id
          WHERE rv.id = ?'
    );
    $stmt->execute([$recipientId]);
    $row = $stmt->fetch();

    if (!$row) {
        return ['ok' => false, 'detail' => 'Recipient not found'];
    }
    if ($row['status'] === 'sent') {
        return ['ok' => true, 'detail' => 'Already sent'];
    }
    if (!filter_var((string) $row['email'], FILTER_VALIDATE_EMAIL)) {
        return rfq_record($row, 'failed', 'Vendor email is not valid: ' . $row['email']);
    }
    if ((int) $row['v_active'] !== 1) {
        return rfq_record($row, 'failed', 'Vendor is inactive');
    }

    $domain = substr(strrchr((string) setting('mail_from', 'bgt.local'), '@') ?: '@bgt.local', 1) ?: 'bgt.local';
    $messageId = '<rfq-' . (int) $row['id'] . '-' . bin2hex(random_bytes(8)) . '@' . $domain . '>';

    $result = send_mail(
        (string) $row['email'],
        (string) $row['v_name'],
        $subject = 'Request for Quote: ' . $row['title'],
        $bodyHtml = rfq_email_html($row, ['name' => $row['v_name']]),
        [],
        $messageId
    );

    return rfq_record(
        $row,
        $result['ok'] ? 'sent' : 'failed',
        $result['detail'],
        $subject,
        $bodyHtml,
        $messageId
    );
}

function rfq_record(
    array $row,
    string $status,
    string $detail,
    ?string $subject = null,
    ?string $bodyHtml = null,
    ?string $messageId = null
): array
{
    $pdo = getDB();
    if ($status === 'sent') {
        $pdo->prepare(
            'UPDATE rfq_vendors
                SET status = ?, last_error = ?, attempts = attempts + 1, sent_at = ?,
                    sent_subject = ?, sent_body_html = ?, sent_to = ?,
                    sent_vendor_name = ?, sent_from_name = ?, sent_message_id = ?
              WHERE id = ?'
        )->execute([
            $status,
            $detail,
            date('Y-m-d H:i:s'),
            $subject ?? '',
            $bodyHtml ?? '',
            (string) ($row['email'] ?? ''),
            (string) ($row['v_name'] ?? $row['sent_vendor_name'] ?? 'Vendor'),
            trim((string) setting('mail_from_name', '')) ?: 'BGT Procurement',
            $messageId ?? '',
            $row['id'],
        ]);
    } else {
        $pdo->prepare(
            'UPDATE rfq_vendors
                SET status = ?, last_error = ?, attempts = attempts + 1, sent_at = ?
              WHERE id = ?'
        )->execute([$status, $detail, $row['sent_at'], $row['id']]);
    }

    return ['ok' => $status === 'sent', 'detail' => $detail];
}

/** Send only the selected waiting vendor deliveries, across any RFQs. */
function rfq_send_selected(array $recipientIds): array
{
    $ids = array_values(array_unique(array_filter(
        array_map('intval', $recipientIds),
        static fn(int $id): bool => $id > 0
    )));
    if (!$ids) {
        return ['sent' => 0, 'failed' => 0, 'skipped' => 0];
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = getDB()->prepare(
        "SELECT id FROM rfq_vendors WHERE status = 'pending' AND id IN ({$placeholders}) ORDER BY id"
    );
    $stmt->execute($ids);
    $pendingIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

    $tally = ['sent' => 0, 'failed' => 0, 'skipped' => count($ids) - count($pendingIds)];
    foreach ($pendingIds as $id) {
        $result = rfq_send($id);
        $tally[$result['ok'] ? 'sent' : 'failed']++;
    }
    return $tally;
}

/** Send every waiting recipient of one RFQ. Returns [sent, failed]. */
function rfq_send_all(int $rfqId): array
{
    $stmt = getDB()->prepare("SELECT id FROM rfq_vendors WHERE rfq_id = ? AND status = 'pending'");
    $stmt->execute([$rfqId]);
    return rfq_send_selected(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
}

function rfq_stats(int $rfqId): array
{
    $stmt = getDB()->prepare(
        "SELECT COUNT(*) AS total,
                SUM(status = 'sent') AS sent,
                SUM(status = 'failed') AS failed,
                SUM(status = 'pending') AS pending
           FROM rfq_vendors WHERE rfq_id = ?"
    );
    $stmt->execute([$rfqId]);
    $row = $stmt->fetch() ?: [];

    return [
        'total'   => (int) ($row['total'] ?? 0),
        'sent'    => (int) ($row['sent'] ?? 0),
        'failed'  => (int) ($row['failed'] ?? 0),
        'pending' => (int) ($row['pending'] ?? 0),
    ];
}
